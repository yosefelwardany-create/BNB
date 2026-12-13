<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Agents;

use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Agents\Services\KnowledgeSharing;
use App\Domain\Agents\Services\TeamKnowledge;
use App\Domain\Properties\Models\Property;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A property's own knowledge base, by hand.
 *
 * The agent writes to the same entries from the chat; this is where people
 * read them, correct them and take them out. Readable by anybody who may see
 * the property, like the helper list beside it on the screen.
 */
class PropertyKnowledgeController extends Controller
{
    /** At most this many other listings in one save. */
    private const MAX_LISTINGS = 200;

    public function __construct(
        private readonly TeamKnowledge $knowledge,
        private readonly KnowledgeSharing $sharing,
    ) {}

    public function index(Property $property): JsonResponse
    {
        $this->authorize('view', $property);

        $entries = PropertyKnowledgeEntry::query()
            ->where('property_id', $property->getKey())
            ->with(['updatedBy:id,first_name,last_name,email', 'sharedFromProperty:id,name', 'sharedBy:id,first_name,last_name,email'])
            ->orderBy('topic_key')
            ->get();

        return response()->json(['data' => $entries->map(fn (PropertyKnowledgeEntry $entry): array => $this->present($entry))->all()]);
    }

    /**
     * Save an entry to this property's knowledge base, and, when asked, to
     * other listings too ("Apply to listings" on the learning card).
     *
     * This property is saved exactly as before: a new topic is added, an
     * existing one is replaced. Each other listing (`property_ids[]`, or
     * `all_listings` for every listing the person may change) is then checked
     * on its own, as a share is: another account's listing is not found, one
     * the person may not change is refused, one that already holds the text
     * is left as it is, and one with its own entry under that topic saying
     * something else is never overwritten. `meta.listings` says what happened
     * to each, this property first.
     */
    public function store(Request $request, Property $property): JsonResponse
    {
        $this->authorize('update', $property);

        $data = $request->validate(TeamKnowledge::rules() + [
            'property_ids' => ['sometimes', 'array', 'max:'.self::MAX_LISTINGS],
            'property_ids.*' => ['string', 'max:64'],
            'all_listings' => ['sometimes', 'boolean'],
        ]);

        $guestSafe = array_key_exists('guest_safe', $data) ? (bool) $data['guest_safe'] : null;

        [$entry, $outcome] = $this->knowledge->save(
            $property,
            $request->user(),
            $data['topic'],
            $data['content'],
            PropertyKnowledgeEntry::SOURCE_MANUAL,
            $guestSafe,
        );

        $others = $this->otherListings($request, $property, $data);
        $shared = $others === [] ? [] : $this->sharing->share($request->user(), $entry->fresh(['property']), $others, $guestSafe);

        $listings = [
            [
                'property_id' => $property->getKey(),
                'property_name' => $property->name,
                'status' => 'saved',
                'ok' => true,
                'reason' => null,
            ],
            ...array_map(static fn (array $row): array => [
                'property_id' => $row['property_id'],
                // Not found means not this account's: say nothing about it.
                'property_name' => $row['property_name'],
                'status' => $row['status'],
                'ok' => in_array($row['status'], [KnowledgeSharing::ADDED, KnowledgeSharing::ALREADY_KNOWS], true),
                'reason' => $row['reason'],
            ], $shared),
        ];

        return response()->json([
            'data' => $this->present($entry->load('updatedBy')),
            'meta' => [
                'outcome' => $outcome,
                'listings' => $listings,
                // Listings that now hold this entry, this one included.
                'saved_count' => count(array_filter($listings, static fn (array $row): bool => $row['ok'])),
            ],
        ], $outcome === 'created' ? 201 : 200);
    }

    /**
     * The other listings to save to, without this one and without repeats.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function otherListings(Request $request, Property $property, array $data): array
    {
        if (($data['all_listings'] ?? false) === true) {
            // Every listing in this account the person may change; archived
            // ones answer nobody, so they are left out rather than refused.
            return Property::query()
                ->whereKeyNot($property->getKey())
                ->where('status', '!=', 'archived')
                ->orderBy('name')
                ->get()
                ->filter(fn (Property $each): bool => $this->knowledge->mayWrite($each, $request->user()))
                ->map(fn (Property $each): string => $each->getKey())
                ->values()
                ->all();
        }

        $ids = array_values(array_unique(array_map('strval', $data['property_ids'] ?? [])));

        return array_values(array_filter($ids, static fn (string $id): bool => $id !== $property->getKey()));
    }

    public function update(Request $request, Property $property, string $entry): JsonResponse
    {
        $this->authorize('update', $property);

        $current = $this->find($property, $entry);
        $data = $request->validate(TeamKnowledge::rules());
        $topic = TeamKnowledge::tidy($data['topic']);
        $content = trim($data['content']);
        abort_if($topic === '' || $content === '', 422, 'A topic and its text are both needed.');

        // Renaming onto another entry's topic would silently merge two facts.
        $clash = PropertyKnowledgeEntry::query()
            ->where('property_id', $property->getKey())
            ->where('topic_key', TeamKnowledge::topicKey($topic))
            ->whereKeyNot($current->getKey())
            ->exists();
        abort_if($clash, 422, 'Another entry already uses that topic. Edit that one instead.');

        $current->update([
            'topic' => $topic,
            'topic_key' => TeamKnowledge::topicKey($topic),
            'content' => $content,
            // Left alone when the request does not mention it, so an edit to
            // the wording cannot quietly change who may read the fact.
            ...(array_key_exists('guest_safe', $data) ? ['guest_safe' => (bool) $data['guest_safe']] : []),
            'source' => PropertyKnowledgeEntry::SOURCE_MANUAL,
            'updated_by_id' => $request->user()?->getKey(),
        ]);

        return response()->json(['data' => $this->present($current->load('updatedBy'))]);
    }

    public function destroy(Property $property, string $entry): JsonResponse
    {
        $this->authorize('update', $property);

        $this->find($property, $entry)->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    private function find(Property $property, string $id): PropertyKnowledgeEntry
    {
        return PropertyKnowledgeEntry::query()
            ->where('property_id', $property->getKey())
            ->whereKey($id)
            ->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PropertyKnowledgeEntry $entry): array
    {
        $by = $entry->updatedBy;

        return [
            'id' => $entry->getKey(),
            'topic' => $entry->topic,
            'content' => $entry->content,
            // Whether the guest agent may use it. Shown because an entry that
            // only the manager assistant can read looks identical to one a
            // guest can be told, and the difference is the whole point.
            'guest_safe' => (bool) $entry->guest_safe,
            'source' => $entry->source,
            'updated_by' => $by === null ? null : (trim(($by->first_name ?? '').' '.($by->last_name ?? '')) ?: $by->email),
            'updated_at' => $entry->updated_at?->toIso8601String(),
            // Where it came from, when a person shared it from another agent.
            'shared_from' => $entry->shared_at === null ? null : [
                'property_id' => $entry->shared_from_property_id,
                'property_name' => $entry->relationLoaded('sharedFromProperty') ? $entry->sharedFromProperty?->name : null,
                'by' => $entry->relationLoaded('sharedBy') && $entry->sharedBy !== null
                    ? (trim(($entry->sharedBy->first_name ?? '').' '.($entry->sharedBy->last_name ?? '')) ?: null)
                    : null,
                'at' => $entry->shared_at->toIso8601String(),
            ],
        ];
    }
}
