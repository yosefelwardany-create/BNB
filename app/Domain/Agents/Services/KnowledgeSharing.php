<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Agents\Models\AgentActivity;
use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Adding something one agent learned to other agents' knowledge bases.
 *
 * Only ever on a person's click, and only the exact text they were shown: the
 * entry as it stands in the source property's knowledge base, topic and words,
 * copied character for character. Each target property is checked on its own,
 * like a manual save to it (`properties.update` and the property's own
 * policy), and answers for itself:
 *
 *  - **added** — the entry is written there, saying where it came from, who
 *    shared it and when, and the target agent's activity says so too;
 *  - **already knows this** — the target already holds the same text, under
 *    any topic, so nothing is written;
 *  - **refused** — not found, not the person's to change, or the target
 *    already has its own entry under that topic saying something else. That
 *    one is never overwritten: "Wifi" at one flat is not "Wifi" at another,
 *    and a merge is a person's job.
 *
 * Nothing here sends a message, and nothing here decides what a guest may be
 * told beyond what the person chose in the dialog (by default, what the
 * source entry says).
 */
class KnowledgeSharing
{
    public const ADDED = 'added';

    public const WILL_ADD = 'will_add';

    public const ALREADY_KNOWS = 'already_knows';

    public const REFUSED = 'refused';

    public function __construct(private readonly TeamKnowledge $knowledge) {}

    /**
     * What sharing would do to each target, without writing anything.
     *
     * @param  list<string>  $targetIds
     * @return list<array{property_id: string, property_name: string|null, agent_name: string|null, status: string, ok: bool, reason: string|null}>
     */
    public function preview(User $user, PropertyKnowledgeEntry $source, array $targetIds): array
    {
        [$targets, $entries] = $this->load($source, $targetIds);

        return array_map(function (string $id) use ($user, $source, $targets, $entries): array {
            $target = $targets->get($id);
            $refusal = $this->refusal($user, $source, $target, $entries->get($id, collect()));

            return $this->row($id, $target, $refusal ?? [self::WILL_ADD, null]);
        }, $targetIds);
    }

    /**
     * Write the entry to every target that may take it.
     *
     * @param  list<string>  $targetIds
     * @return list<array{property_id: string, property_name: string|null, agent_name: string|null, status: string, ok: bool, reason: string|null, entry_id?: string}>
     */
    public function share(User $user, PropertyKnowledgeEntry $source, array $targetIds, ?bool $guestSafe = null): array
    {
        [$targets, $entries] = $this->load($source, $targetIds);
        $from = $source->property;
        $sharedAt = CarbonImmutable::now();
        $results = [];

        foreach ($targetIds as $id) {
            $target = $targets->get($id);
            $refusal = $this->refusal($user, $source, $target, $entries->get($id, collect()));

            if ($refusal !== null || $target === null) {
                $results[] = $this->row($id, $target, $refusal ?? [self::REFUSED, 'This property was not found.']);

                continue;
            }

            // Under the same lock a manual save takes, and checked again
            // inside it: somebody may have written that topic meanwhile.
            [$outcome, $entry] = DB::transaction(function () use ($user, $source, $target, $guestSafe, $sharedAt): array {
                Property::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();

                $current = PropertyKnowledgeEntry::query()
                    ->where('property_id', $target->getKey())
                    ->get(['id', 'property_id', 'topic', 'topic_key', 'content']);
                $again = $this->equivalence($source, $current);

                if ($again !== null) {
                    return [$again, null];
                }

                return [[self::ADDED, null], PropertyKnowledgeEntry::query()->create([
                    'organization_id' => $target->organization_id,
                    'property_id' => $target->getKey(),
                    'topic' => $source->topic,
                    'topic_key' => $source->topic_key,
                    'content' => $source->content,
                    'guest_safe' => $guestSafe ?? (bool) $source->guest_safe,
                    // Where the words came from, as the source says; the
                    // columns below say how they got here.
                    'source' => $source->source,
                    'created_by_id' => $user->getKey(),
                    'updated_by_id' => $user->getKey(),
                    'shared_from_property_id' => $source->property_id,
                    'shared_from_entry_id' => $source->getKey(),
                    'shared_by_id' => $user->getKey(),
                    'shared_at' => $sharedAt,
                ])];
            });

            if ($entry !== null) {
                $this->recordOnTarget($user, $source, $from, $target, $entry);
            }

            $results[] = [...$this->row($id, $target, $outcome), ...($entry === null ? [] : ['entry_id' => $entry->getKey()])];
        }

        $added = array_values(array_filter($results, static fn (array $row): bool => $row['status'] === self::ADDED));

        if ($added !== [] && $from !== null) {
            AgentActivity::record([
                'organization_id' => $from->organization_id,
                'property_id' => $from->getKey(),
                'actor_id' => $user->getKey(),
                'kind' => AgentActivity::KIND_ACTED,
                'summary' => Str::limit(sprintf(
                    'Shared “%s” with %d other %s: %s',
                    $source->topic,
                    count($added),
                    count($added) === 1 ? 'agent' : 'agents',
                    implode(', ', array_map(static fn (array $row): string => (string) ($row['agent_name'] ?? $row['property_name']), $added)),
                ), 480),
                'detail' => [
                    'knowledge_entry_id' => $source->getKey(),
                    'shared_to_property_ids' => array_column($added, 'property_id'),
                ],
                'is_autonomous' => false,
            ]);
        }

        return $results;
    }

    /**
     * The targets and their current entries, in two queries however many.
     *
     * @param  list<string>  $targetIds
     * @return array{0: Collection<string, Property>, 1: Collection<string, Collection<int, PropertyKnowledgeEntry>>}
     */
    private function load(PropertyKnowledgeEntry $source, array $targetIds): array
    {
        $source->loadMissing('property');

        // Tenant-scoped: another account's property is simply not found.
        $targets = Property::query()
            ->whereIn('id', $targetIds)
            ->get(['id', 'organization_id', 'name', 'status', 'settings'])
            ->keyBy(fn (Property $property): string => $property->getKey());

        $entries = PropertyKnowledgeEntry::query()
            ->whereIn('property_id', $targets->keys()->all())
            ->get(['id', 'property_id', 'topic', 'topic_key', 'content'])
            ->groupBy('property_id');

        return [$targets, $entries];
    }

    /**
     * Why this target does not get the entry, or null when it may.
     *
     * @param  Collection<int, PropertyKnowledgeEntry>  $entries
     * @return array{0: string, 1: string|null}|null
     */
    private function refusal(User $user, PropertyKnowledgeEntry $source, ?Property $target, Collection $entries): ?array
    {
        if ($target === null) {
            return [self::REFUSED, 'This property was not found.'];
        }

        if ($target->getKey() === $source->property_id) {
            return [self::REFUSED, 'This is the agent it was learned by.'];
        }

        if ($this->isArchived($target)) {
            return [self::REFUSED, 'This property is archived, so its agent answers nobody.'];
        }

        if (! $this->knowledge->mayWrite($target, $user)) {
            return [self::REFUSED, 'You may not change this property’s knowledge base.'];
        }

        return $this->equivalence($source, $entries);
    }

    /**
     * Whether the target already holds this, or holds something else under
     * its topic.
     *
     * @param  Collection<int, PropertyKnowledgeEntry>  $entries
     * @return array{0: string, 1: string|null}|null
     */
    private function equivalence(PropertyKnowledgeEntry $source, Collection $entries): ?array
    {
        $wanted = self::fold($source->content);

        foreach ($entries as $entry) {
            // The learning review's reading of "the same text": case and
            // spacing aside, said there already in so many words.
            if ($wanted !== '' && str_contains(self::fold((string) $entry->content), $wanted)) {
                return [self::ALREADY_KNOWS, $entry->topic_key === $source->topic_key
                    ? 'Already knows this.'
                    : sprintf('Already knows this, under “%s”.', $entry->topic)];
            }
        }

        foreach ($entries as $entry) {
            if ($entry->topic_key === $source->topic_key) {
                return [self::REFUSED, sprintf(
                    'It already has its own “%s” entry, which says something else. Nothing was replaced: open its knowledge base to combine them by hand.',
                    $entry->topic,
                )];
            }
        }

        return null;
    }

    private function recordOnTarget(User $user, PropertyKnowledgeEntry $source, ?Property $from, Property $target, PropertyKnowledgeEntry $entry): void
    {
        $fromName = $from === null ? 'another agent' : $this->agentLabel($from);

        AgentActivity::record([
            'organization_id' => $target->organization_id,
            'property_id' => $target->getKey(),
            'actor_id' => $user->getKey(),
            'kind' => AgentActivity::KIND_ACTED,
            'summary' => Str::limit(sprintf(
                'Added to the knowledge base, shared from %s by %s: %s',
                $fromName,
                $user->name,
                $source->topic,
            ), 480),
            'detail' => [
                'knowledge_entry_id' => $entry->getKey(),
                'shared_from_property_id' => $source->property_id,
                'shared_from_entry_id' => $source->getKey(),
            ],
            'agent_name' => AgentBrief::fromSettings($target->settings)->botName,
            'is_autonomous' => false,
        ]);
    }

    /**
     * @param  array{0: string, 1: string|null}  $outcome
     * @return array{property_id: string, property_name: string|null, agent_name: string|null, status: string, ok: bool, reason: string|null}
     */
    private function row(string $id, ?Property $target, array $outcome): array
    {
        [$status, $reason] = $outcome;

        return [
            'property_id' => $id,
            'property_name' => $target?->name,
            'agent_name' => $target === null ? null : AgentBrief::fromSettings($target->settings)->botName,
            'status' => $status,
            // An agent that already knows it is fine: nothing was wrong.
            'ok' => $status !== self::REFUSED,
            'reason' => $reason,
        ];
    }

    /** "Alex (Alfama Terrace)", or the property's name for an unnamed agent. */
    private function agentLabel(Property $property): string
    {
        $bot = AgentBrief::fromSettings($property->settings)->botName;

        return $bot === null ? (string) $property->name : sprintf('%s (%s)', $bot, $property->name);
    }

    private function isArchived(Property $property): bool
    {
        $status = $property->status;

        return ($status instanceof \BackedEnum ? $status->value : (string) $status) === 'archived';
    }

    private static function fold(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)));
    }
}
