<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\Models\AgentActivity;
use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Agents\Models\AgentLearningRun;
use App\Domain\Agents\Models\AgentLearningSetting;
use App\Domain\Agents\Models\AgentLearningThread;
use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Agents\Support\LearningRedactor;
use App\Domain\Integrations\DataObjects\AILearningContext;
use App\Domain\Integrations\DataObjects\AILearningResult;
use App\Domain\Integrations\DataObjects\AILearningSuggestion;
use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Integrations\Support\StaffAnswerPatterns;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads a property's finished threads and proposes what its agent should learn.
 *
 * ## What it reads
 *
 * Guest conversations that are finished — closed, archived, or quiet for a
 * week — and that it has not read since their last message. Threads where a
 * member of staff answered after the agent handed over (held a reply, or
 * failed to send one) are read first, then threads with any staff reply: those
 * are where the agent did not know something a person did. A thread with no
 * staff reply is read and counted, and teaches nothing.
 *
 * ## What it does with them
 *
 * Proposes. Each proposal is a row a person approves or rejects on the Agents
 * screen; this class never writes to the knowledge base, never sends a
 * message, and never reads or writes the agent brief — the switch it obeys is
 * its own table. Guest names, contact details, booking references and codes
 * are scrubbed before anything is shown to a model, and again on everything
 * that comes back.
 *
 * ## When no model is configured
 *
 * It still proposes simple pattern notes from staff replies — keyword
 * matching, not judgement — and the run and every proposal say so. It never
 * presents those as something an AI concluded. A live model that fails leaves
 * the run failed and the threads unread, so the next run tries again.
 *
 * ## Learning off
 *
 * The run is recorded as skipped and nothing is read: not a conversation, not
 * a message.
 */
class LearningReview
{
    /** Exchanges sent from one thread: the handed-over ones first. */
    private const EXCHANGES_PER_THREAD = 3;

    private const GUEST_TEXT_LIMIT = 600;

    private const STAFF_TEXT_LIMIT = 800;

    public function __construct(
        private readonly AIProviderRegistry $providers,
        private readonly Notifier $notifier,
    ) {}

    /**
     * Review one property for one slot. Null when that slot has already run.
     */
    public function run(
        Property $property,
        AgentLearningSetting $setting,
        string $windowKey,
        CarbonImmutable $now,
        string $trigger = AgentLearningRun::TRIGGER_SCHEDULED,
        ?User $requestedBy = null,
    ): ?AgentLearningRun {
        $run = $this->claim($property, $windowKey, $trigger, $now, $requestedBy);

        if ($run === null) {
            return null;
        }

        if (! $setting->enabled) {
            $run->forceFill([
                'status' => AgentLearningRun::STATUS_SKIPPED,
                'note' => 'Learning is off for this property, so nothing was read and nothing was proposed.',
                'skipped' => ['learning_off' => 1],
                'finished_at' => CarbonImmutable::now(),
            ])->save();

            return $run;
        }

        try {
            return $this->review($property, $run, $now);
        } catch (Throwable $e) {
            Log::error('The agent learning review stopped.', [
                'run_id' => $run->getKey(),
                'property_id' => $property->getKey(),
                'exception_type' => $e::class,
            ]);

            $run->forceFill([
                'status' => AgentLearningRun::STATUS_FAILED,
                'errors' => [...($run->errors ?? []), 'The review stopped part-way ('.class_basename($e).'). Nothing was proposed; the threads will be read again next time.'],
                'finished_at' => CarbonImmutable::now(),
            ])->save();

            return $run;
        }
    }

    /**
     * Take the slot, or learn that somebody already has.
     *
     * Checked first and then inserted inside its own savepoint, so the unique
     * index is the last word under a race without aborting a surrounding
     * transaction.
     */
    private function claim(Property $property, string $windowKey, string $trigger, CarbonImmutable $now, ?User $requestedBy): ?AgentLearningRun
    {
        $taken = AgentLearningRun::query()
            ->where('property_id', $property->getKey())
            ->where('window_key', $windowKey)
            ->exists();

        if ($taken) {
            return null;
        }

        try {
            return DB::transaction(fn (): AgentLearningRun => AgentLearningRun::query()->create([
                'organization_id' => $property->organization_id,
                'property_id' => $property->getKey(),
                'window_key' => $windowKey,
                'trigger' => $trigger,
                'status' => AgentLearningRun::STATUS_RUNNING,
                'requested_by_id' => $requestedBy?->getKey(),
                'started_at' => $now,
            ]));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private function review(Property $property, AgentLearningRun $run, CarbonImmutable $now): AgentLearningRun
    {
        $quietDays = max(1, (int) config('pms.agents.learning.quiet_days', 7));
        $periodFrom = AgentLearningRun::query()
            ->where('property_id', $property->getKey())
            ->where('status', AgentLearningRun::STATUS_COMPLETED)
            ->whereNotNull('period_to')
            ->latest('period_to')
            ->value('period_to');
        $periodFrom = $periodFrom !== null
            ? CarbonImmutable::parse($periodFrom)
            : $now->subDays(max(1, (int) config('pms.agents.learning.first_lookback_days', 14)));

        $run->forceFill(['period_from' => $periodFrom, 'period_to' => $now])->save();

        $skipped = [];
        $threads = $this->finishedThreads($property, $periodFrom, $now, $quietDays);

        [$chosen, $signals] = $this->prioritise($threads);

        if ($threads->count() > $chosen->count()) {
            $skipped['over_thread_cap'] = $threads->count() - $chosen->count();
        }

        $refs = [];
        $exchanges = [];
        $names = [];
        $references = [];
        $withStaff = 0;
        $handedOff = 0;

        foreach ($chosen->values() as $index => $conversation) {
            $ref = 'T'.($index + 1);
            $refs[$ref] = (string) $conversation->getKey();
            [$threadNames, $threadReferences] = $this->identifiers($conversation);
            $names = [...$names, ...$threadNames];
            $references = [...$references, ...$threadReferences];

            $found = $this->exchanges(
                $conversation,
                $signals[$conversation->getKey()]['handoff_at'] ?? null,
                new LearningRedactor($threadNames, $threadReferences),
                $ref,
            );

            if ($found['staff_replies'] > 0) {
                $withStaff++;
            } else {
                $skipped['no_staff_reply'] = ($skipped['no_staff_reply'] ?? 0) + 1;
            }

            if ($found['handed_off'] > 0) {
                $handedOff++;
            }

            $exchanges = [...$exchanges, ...$found['exchanges']];
        }

        $run->forceFill([
            'threads_read' => $chosen->count(),
            'threads_with_staff' => $withStaff,
            'threads_handed_off' => $handedOff,
        ]);

        if ($exchanges === []) {
            $this->markRead($property, $run, $chosen, $signals);

            $run->forceFill([
                'status' => AgentLearningRun::STATUS_COMPLETED,
                'note' => $chosen->isEmpty()
                    ? 'No finished conversations since the last review.'
                    : 'No staff replies to learn from in the conversations read.',
                'skipped' => $skipped === [] ? null : $skipped,
                'finished_at' => CarbonImmutable::now(),
            ])->save();

            return $run;
        }

        $knowledge = PropertyKnowledgeEntry::query()
            ->where('property_id', $property->getKey())
            ->orderBy('topic_key')
            ->get();

        $context = new AILearningContext(
            propertyName: (string) ($property->display_name ?? $property->name),
            exchanges: $exchanges,
            knowledge: $knowledge->map(fn (PropertyKnowledgeEntry $entry): array => [
                'topic' => $entry->topic,
                'content' => $entry->content,
            ])->values()->all(),
            maxSuggestions: max(1, (int) config('pms.agents.learning.max_proposals', 10)),
        );

        $provider = $this->providers->forProperty($property);

        try {
            $result = $provider->proposeLearnings($context);
        } catch (AIProviderUnavailableException $e) {
            if ($provider->isLive()) {
                // A model that should have answered and did not. The threads
                // stay unread so the next run asks again, rather than settling
                // for keyword matching on the threads that mattered most.
                $run->forceFill([
                    'status' => AgentLearningRun::STATUS_FAILED,
                    'method' => AgentLearningRun::METHOD_MODEL,
                    'provider' => $provider->key(),
                    'errors' => [Str::limit($e->getMessage(), 400)],
                    'note' => 'The model could not be reached, so nothing was proposed. These conversations will be read again at the next review.',
                    'skipped' => $skipped === [] ? null : $skipped,
                    'finished_at' => CarbonImmutable::now(),
                ])->save();

                return $run;
            }

            $result = new AILearningResult(
                suggestions: StaffAnswerPatterns::suggest($context),
                provider: $provider->key(),
                usedModel: false,
                note: sprintf(
                    '%s Only simple pattern notes were drawn from staff replies, without AI.',
                    rtrim(Str::limit($e->getMessage(), 300), '.').'.',
                ),
            );
        }

        $redactor = new LearningRedactor(array_values(array_unique($names)), array_values(array_unique($references)));
        $made = $this->propose($property, $run, $result, $refs, $knowledge, $redactor, $now, $skipped);

        $this->markRead($property, $run, $chosen, $signals);

        $run->forceFill([
            'status' => AgentLearningRun::STATUS_COMPLETED,
            'method' => $result->usedModel ? AgentLearningRun::METHOD_MODEL : AgentLearningRun::METHOD_HEURISTIC,
            'provider' => $result->provider,
            'proposals_made' => $made,
            'note' => $result->note,
            'skipped' => $skipped === [] ? null : $skipped,
            'finished_at' => CarbonImmutable::now(),
        ])->save();

        if ($made > 0) {
            $this->tell($property, $run, $made);
        }

        return $run;
    }

    /**
     * Guest threads at this property that are finished and unread since their
     * last message.
     *
     * Bounded below by the last review less the quiet period, so a thread that
     * went quiet since then is included and the months before are not.
     *
     * @return Collection<int, Conversation>
     */
    private function finishedThreads(Property $property, CarbonImmutable $since, CarbonImmutable $now, int $quietDays): Collection
    {
        $quietBefore = $now->subDays($quietDays);

        return Conversation::query()
            ->where('property_id', $property->getKey())
            ->where('participant_type', 'guest')
            ->whereNotNull('last_message_at')
            ->where('last_message_at', '>=', $since->subDays($quietDays))
            ->where('last_message_at', '<=', $now)
            ->where(fn (Builder $query) => $query
                ->whereIn('status', [Conversation::STATUS_CLOSED, Conversation::STATUS_ARCHIVED])
                ->orWhere('last_message_at', '<=', $quietBefore))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from('agent_learning_threads')
                ->whereColumn('agent_learning_threads.conversation_id', 'conversations.id')
                ->whereColumn('agent_learning_threads.reviewed_through', '>=', 'conversations.last_message_at'))
            ->orderByDesc('last_message_at')
            ->limit(500)
            ->get();
    }

    /**
     * The threads worth reading first, up to the cap, and what is known about
     * each before reading it.
     *
     * @param  Collection<int, Conversation>  $threads
     * @return array{0: Collection<int, Conversation>, 1: array<string, array{handoff_at: CarbonImmutable|null, last_staff_at: CarbonImmutable|null}>}
     */
    private function prioritise(Collection $threads): array
    {
        if ($threads->isEmpty()) {
            return [$threads, []];
        }

        $ids = $threads->modelKeys();

        $handoffs = AgentActivity::query()
            ->whereIn('conversation_id', $ids)
            ->whereIn('kind', [AgentActivity::KIND_HELD, AgentActivity::KIND_FAILED])
            ->groupBy('conversation_id')
            ->selectRaw('conversation_id, min(occurred_at) as first_handoff')
            ->pluck('first_handoff', 'conversation_id');

        $staff = $this->staffReplies(Message::query()->whereIn('conversation_id', $ids))
            ->groupBy('conversation_id')
            ->selectRaw('conversation_id, max(coalesce(sent_at, created_at)) as last_staff_at')
            ->pluck('last_staff_at', 'conversation_id');

        $signals = [];

        foreach ($threads as $conversation) {
            $id = (string) $conversation->getKey();
            $handoff = $handoffs[$id] ?? null;
            $handoffAt = $handoff !== null ? CarbonImmutable::parse($handoff) : null;

            // Still flagged: handed over and not yet answered by a person.
            if ($conversation->needs_human_at !== null && ($handoffAt === null || $conversation->needs_human_at->lessThan($handoffAt))) {
                $handoffAt = $conversation->needs_human_at;
            }

            $signals[$id] = [
                'handoff_at' => $handoffAt,
                'last_staff_at' => isset($staff[$id]) ? CarbonImmutable::parse($staff[$id]) : null,
            ];
        }

        $score = static function (Conversation $conversation) use ($signals): int {
            $signal = $signals[(string) $conversation->getKey()];

            if ($signal['last_staff_at'] === null) {
                return 0;
            }

            return $signal['handoff_at'] !== null && $signal['last_staff_at']->greaterThanOrEqualTo($signal['handoff_at']) ? 2 : 1;
        };

        $chosen = $threads
            ->sort(fn (Conversation $a, Conversation $b): int => [$score($b), $b->last_message_at?->getTimestamp() ?? 0]
                <=> [$score($a), $a->last_message_at?->getTimestamp() ?? 0])
            ->take(max(1, (int) config('pms.agents.learning.max_threads', 40)))
            ->values();

        return [new Collection($chosen->all()), $signals];
    }

    /**
     * A reply a person wrote: outbound, not a note, not the agent's, not an
     * automation's, and not a draft the agent wrote that somebody approved.
     *
     * The same reading of a message as the inbox's sender labels, so "staff"
     * means one thing across the product.
     *
     * @param  Builder<Message>  $query
     * @return Builder<Message>
     */
    private function staffReplies(Builder $query): Builder
    {
        return $query
            ->where('direction', Message::OUTBOUND)
            ->where('is_internal_note', false)
            ->where(fn (Builder $q) => $q->whereNull('author_type')->orWhereNotIn('author_type', ['ai', 'system']))
            ->whereNull('automation_rule_id')
            ->where('is_ai_generated', false)
            ->whereNull('metadata->automatic_reply_to');
    }

    private function isStaffReply(Message $message): bool
    {
        return $message->direction === Message::OUTBOUND
            && ! $message->is_internal_note
            && ! in_array($message->author_type, ['ai', 'system'], true)
            && $message->automation_rule_id === null
            && ! $message->is_ai_generated
            && ! isset($message->metadata['automatic_reply_to']);
    }

    /**
     * What identifies this thread's guest, for the scrubber to take out.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function identifiers(Conversation $conversation): array
    {
        $conversation->loadMissing(['guest', 'reservation']);

        $guest = $conversation->guest;
        $reservation = $conversation->reservation;

        $authors = Message::query()
            ->where('conversation_id', $conversation->getKey())
            ->where('direction', Message::INBOUND)
            ->whereNotNull('author_name')
            ->distinct()
            ->limit(10)
            ->pluck('author_name')
            ->all();

        $names = array_filter([
            $guest?->fullName(),
            $guest?->display_name,
            $guest?->first_name,
            $guest?->last_name,
            ...$authors,
        ], static fn (mixed $name): bool => is_string($name) && trim($name) !== '');

        // Each word of a full name too, so "Delicia" is caught where only
        // "Delicia Moreau" was on record.
        foreach ($names as $name) {
            foreach (preg_split('/\s+/u', trim($name)) ?: [] as $part) {
                $names[] = $part;
            }
        }

        $references = array_filter([
            $reservation?->confirmation_code,
            $reservation?->external_confirmation_code,
            $reservation?->external_reservation_id,
            $guest?->email,
            $guest?->phone,
            $guest?->secondary_phone,
        ], static fn (mixed $value): bool => is_string($value) && trim($value) !== '');

        return [array_values(array_unique($names)), array_values(array_unique($references))];
    }

    /**
     * Each question a member of staff answered, with the answer, scrubbed.
     *
     * @return array{exchanges: list<array{ref: string, handed_off: bool, guest: string, staff: string}>, staff_replies: int, handed_off: int}
     */
    private function exchanges(Conversation $conversation, ?CarbonImmutable $handoffAt, LearningRedactor $redactor, string $ref): array
    {
        $messages = Message::query()
            ->where('conversation_id', $conversation->getKey())
            ->where('is_internal_note', false)
            ->orderByRaw('COALESCE(sent_at, created_at) DESC')
            ->orderByDesc('id')
            ->limit(80)
            ->get()
            ->reverse()
            ->values();

        $waiting = [];
        $found = [];
        $staffReplies = 0;
        $handedOff = 0;

        foreach ($messages as $message) {
            if ($message->direction === Message::INBOUND) {
                $waiting[] = (string) $message->body;
                $waiting = array_slice($waiting, -2);

                continue;
            }

            if (! $this->isStaffReply($message)) {
                continue;
            }

            $staffReplies++;
            $at = $message->sent_at ?? $message->created_at;
            $afterHandoff = $handoffAt !== null && $at !== null && $at->greaterThanOrEqualTo($handoffAt);

            if ($afterHandoff) {
                $handedOff++;
            }

            if ($waiting === []) {
                continue;
            }

            $guest = trim($redactor->scrub(implode("\n", $waiting)));
            $staff = trim($redactor->scrub((string) $message->body));
            $waiting = [];

            if ($guest === '' || $staff === '') {
                continue;
            }

            $found[] = [
                'ref' => $ref,
                'handed_off' => $afterHandoff,
                'guest' => Str::limit($guest, self::GUEST_TEXT_LIMIT),
                'staff' => Str::limit($staff, self::STAFF_TEXT_LIMIT),
            ];
        }

        // The handed-over answers first, then the latest; at most a few.
        $ordered = [
            ...array_filter($found, static fn (array $exchange): bool => $exchange['handed_off']),
            ...array_reverse(array_filter($found, static fn (array $exchange): bool => ! $exchange['handed_off'])),
        ];

        return [
            'exchanges' => array_values(array_slice($ordered, 0, self::EXCHANGES_PER_THREAD)),
            'staff_replies' => $staffReplies,
            'handed_off' => $handedOff,
        ];
    }

    /**
     * Turn what came back into proposals a person can decide on.
     *
     * Every field is checked and scrubbed again. Whether it is a new entry or a
     * change is decided here from the knowledge base itself, not taken from the
     * claim, so the "before" a person reads is the text that is really there.
     *
     * @param  array<string, string>  $refs
     * @param  \Illuminate\Support\Collection<int, PropertyKnowledgeEntry>  $knowledge
     * @param  array<string, int>  $skipped
     */
    private function propose(
        Property $property,
        AgentLearningRun $run,
        AILearningResult $result,
        array $refs,
        \Illuminate\Support\Collection $knowledge,
        LearningRedactor $redactor,
        CarbonImmutable $now,
        array &$skipped,
    ): int {
        $byTopic = $knowledge->keyBy('topic_key');
        $limit = max(1, (int) config('pms.agents.learning.max_proposals', 10));
        $expires = $now->addDays(max(1, (int) config('pms.agents.learning.proposal_days', 14)));
        $seen = [];
        $made = 0;

        $skip = static function (string $reason) use (&$skipped): void {
            $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
        };

        foreach ($result->suggestions as $suggestion) {
            if (! $suggestion instanceof AILearningSuggestion) {
                $skip('unreadable');

                continue;
            }

            if ($made >= $limit) {
                $skip('over_proposal_cap');

                continue;
            }

            if (! in_array($suggestion->kind, AgentLearningProposal::kinds(), true)) {
                $skip('unknown_kind');

                continue;
            }

            $topic = mb_substr(TeamKnowledge::tidy($redactor->scrub($suggestion->topic)), 0, 120);
            $content = mb_substr(trim($redactor->scrub($suggestion->content)), 0, 2000);
            $key = TeamKnowledge::topicKey($topic);

            if ($key === '' || $content === '') {
                $skip('empty');

                continue;
            }

            $sources = array_values(array_unique(array_filter(array_map(
                static fn (string $ref): ?string => $refs[trim($ref)] ?? null,
                $suggestion->threadRefs,
            ))));

            if ($sources === []) {
                $skip('no_source_thread');

                continue;
            }

            $existing = $byTopic->get($key);

            if ($existing !== null && $this->same($existing->content, $content)) {
                $skip('already_known');

                continue;
            }

            $fingerprint = AgentLearningProposal::fingerprint($topic, $content);

            if (isset($seen[$fingerprint])) {
                $skip('duplicate');

                continue;
            }
            $seen[$fingerprint] = true;

            $earlier = AgentLearningProposal::query()
                ->where('property_id', $property->getKey())
                ->where('fingerprint', $fingerprint)
                ->whereIn('status', [AgentLearningProposal::STATUS_PROPOSED, AgentLearningProposal::STATUS_REJECTED, AgentLearningProposal::STATUS_APPROVED])
                ->orderByRaw("CASE status WHEN 'rejected' THEN 0 WHEN 'proposed' THEN 1 ELSE 2 END")
                ->value('status');

            if ($earlier !== null) {
                $skip(match ($earlier) {
                    AgentLearningProposal::STATUS_REJECTED => 'rejected_before',
                    AgentLearningProposal::STATUS_PROPOSED => 'already_waiting',
                    default => 'approved_before',
                });

                continue;
            }

            // Two open proposals on one topic would make the second a conflict
            // the moment the first is approved.
            $topicWaiting = AgentLearningProposal::query()
                ->where('property_id', $property->getKey())
                ->where('topic_key', $key)
                ->open()
                ->exists();

            if ($topicWaiting) {
                $skip('topic_already_waiting');

                continue;
            }

            $kind = $suggestion->kind === AgentLearningProposal::KIND_PATTERN_NOTE
                ? AgentLearningProposal::KIND_PATTERN_NOTE
                : ($existing === null ? AgentLearningProposal::KIND_NEW_ENTRY : AgentLearningProposal::KIND_CHANGE_ENTRY);

            AgentLearningProposal::query()->create([
                'organization_id' => $property->organization_id,
                'property_id' => $property->getKey(),
                'run_id' => $run->getKey(),
                'kind' => $kind,
                'topic' => $topic,
                'topic_key' => $key,
                'proposed_content' => $content,
                'current_content' => $existing?->content,
                'knowledge_entry_id' => $existing?->getKey(),
                'summary' => $this->summary($redactor->scrub($suggestion->summary), count($sources)),
                'source_conversation_ids' => $sources,
                'confidence' => round(max(0.0, min(1.0, $suggestion->confidence)), 2),
                'origin' => $result->usedModel ? AgentLearningRun::METHOD_MODEL : AgentLearningRun::METHOD_HEURISTIC,
                'provider' => $result->provider,
                'fingerprint' => $fingerprint,
                'status' => AgentLearningProposal::STATUS_PROPOSED,
                'expires_at' => $expires,
            ]);

            $made++;
        }

        return $made;
    }

    /**
     * A short paraphrase for the reviewer: no long quotes, one or two sentences.
     */
    private function summary(string $summary, int $threads): string
    {
        $summary = (string) preg_replace('/["“”«»][^"“”«»]{30,}["“”«»]/u', '(quote left out)', $summary);
        $summary = trim((string) preg_replace('/\s+/u', ' ', $summary));

        if ($summary === '') {
            return sprintf('Learned from %d conversation%s where staff answered a guest.', $threads, $threads === 1 ? '' : 's');
        }

        return Str::limit($summary, 280);
    }

    private function same(string $a, string $b): bool
    {
        $fold = static fn (string $text): string => trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)));

        return $fold($a) === $fold($b);
    }

    /**
     * Note how far each thread was read, so it is read again only after
     * somebody writes in it.
     *
     * @param  Collection<int, Conversation>  $chosen
     * @param  array<string, array{handoff_at: CarbonImmutable|null, last_staff_at: CarbonImmutable|null}>  $signals
     */
    private function markRead(Property $property, AgentLearningRun $run, Collection $chosen, array $signals): void
    {
        foreach ($chosen as $conversation) {
            $signal = $signals[(string) $conversation->getKey()] ?? ['handoff_at' => null, 'last_staff_at' => null];

            AgentLearningThread::query()->updateOrCreate(
                ['conversation_id' => $conversation->getKey()],
                [
                    'organization_id' => $property->organization_id,
                    'property_id' => $property->getKey(),
                    'run_id' => $run->getKey(),
                    'reviewed_through' => $conversation->last_message_at,
                    'had_staff_reply' => $signal['last_staff_at'] !== null,
                    'had_handoff' => $signal['handoff_at'] !== null,
                ],
            );
        }
    }

    /**
     * One notification per run, never one per proposal: a review that finds
     * eight things should interrupt somebody once.
     */
    private function tell(Property $property, AgentLearningRun $run, int $made): void
    {
        $this->notifier->notifyPermissionHolders(
            organizationId: (string) $property->organization_id,
            permission: 'agents.manage',
            type: 'agent.learning',
            title: sprintf(
                '%d thing%s the agent learned at %s %s waiting for approval',
                $made,
                $made === 1 ? '' : 's',
                $property->name,
                $made === 1 ? 'is' : 'are',
            ),
            body: 'Nothing changes in the knowledge base until somebody approves it.',
            subject: $property,
            url: '/agent?property='.$property->getKey(),
            priority: 'normal',
            icon: 'graduation-cap',
            data: [
                'property_id' => $property->getKey(),
                'property_name' => $property->name,
                'run_id' => $run->getKey(),
                'proposals' => $made,
            ],
        );
    }
}
