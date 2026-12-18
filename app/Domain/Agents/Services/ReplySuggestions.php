<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Agents\Jobs\PrepareReplySuggestions;
use App\Domain\Agents\Models\AgentActivity;
use App\Domain\Agents\Models\ReplySuggestion;
use App\Domain\Agents\Models\ReplySuggestionInteraction;
use App\Domain\Channels\Support\GoLive;
use App\Domain\Integrations\DataObjects\AIReplySuggestions;
use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Three replies for a person to choose from, when the agent did not answer.
 *
 * ## When
 *
 * A guest message whose automatic reply was held or failed, or a conversation
 * handed to a person, gets three suggestions prepared in the background, never
 * inside a web request. Only for what a guest wrote after the property's agent
 * went live: the same line {@see AutomaticGuestReplies} draws, so a hand-off
 * on an old thread does not start the model reading history.
 *
 * ## How often
 *
 * Once per guest message. The unique index on `guest_message_id` is the
 * guarantee and the checks here are the courtesy, so a hand-off flagged on
 * every pull, or a job retried, costs nothing after the first. A person can
 * ask again, a few times and not in quick succession.
 *
 * ## What it never does
 *
 * Send. Every suggestion reaches a guest only through the inbox's own send,
 * after a person has clicked it, with the same checks as any reply. What the
 * person sent is recorded only after the send has an outcome, and the agent
 * learns from it only when it was not refused ({@see ReplyExamples}).
 */
class ReplySuggestions
{
    /** How many times one message's suggestions may be asked for in all. */
    public const MAX_ATTEMPTS = 5;

    /** How soon after the last suggestions a person may ask again. */
    public const COOLDOWN_SECONDS = 30;

    /** A claim older than this belongs to a worker that died. */
    private const STALE_MINUTES = 10;

    private const OPTION_LIMIT = 2000;

    public function __construct(private readonly ReplyExamples $examples) {}

    /**
     * Ask for suggestions in the background, if this message should have any
     * and does not yet.
     */
    public function queue(Conversation $conversation, ?Message $message, string $trigger): void
    {
        $message ??= $this->latestGuestMessage($conversation);

        if ($message === null || $message->conversation_id !== $conversation->getKey()) {
            return;
        }

        $message->setRelation('conversation', $conversation);

        if ($this->refusal($message) !== null
            || ReplySuggestion::query()->where('guest_message_id', $message->getKey())->exists()) {
            return;
        }

        PrepareReplySuggestions::dispatch($message->getKey(), $message->organization_id, $trigger)->afterCommit();
    }

    /**
     * Prepare a message's suggestions again because something new is known
     * about it: what the agent saw in a photo the guest sent with it.
     *
     * Queued as {@see queue()} when there are none yet. Left alone when a
     * person already used or put them away, when they are being prepared now
     * (that run reads what is known), when they were prepared after `$since`,
     * or when the message has had its share of attempts.
     */
    public function refresh(Message $message, string $trigger, ?CarbonImmutable $since = null): void
    {
        $message->loadMissing('conversation.property');

        if ($message->conversation === null || $this->refusal($message) !== null) {
            return;
        }

        $row = ReplySuggestion::query()->where('guest_message_id', $message->getKey())->first();

        if ($row === null) {
            $this->queue($message->conversation, $message, $trigger);

            return;
        }

        if (in_array($row->status, [ReplySuggestion::STATUS_USED, ReplySuggestion::STATUS_DISMISSED, ReplySuggestion::STATUS_PENDING], true)
            || $row->attempts >= self::MAX_ATTEMPTS
            || ($since !== null && $row->generated_at !== null && $row->generated_at->greaterThanOrEqualTo($since))) {
            return;
        }

        $row->forceFill([
            'status' => ReplySuggestion::STATUS_PENDING,
            'options' => null,
            'error' => null,
            'started_at' => null,
            'generated_at' => null,
        ])->save();

        PrepareReplySuggestions::dispatch($message->getKey(), $message->organization_id, $row->trigger)->afterCommit();
    }

    /**
     * Why this message gets no suggestions, in words for a person; null when
     * it may have them.
     */
    public function refusal(Message $message): ?string
    {
        $message->loadMissing('conversation.property');
        $conversation = $message->conversation;
        $property = $conversation?->property;

        if ($conversation === null || $conversation->participant_type !== 'guest') {
            return 'Suggestions are offered on guest conversations only.';
        }

        if ($message->direction !== Message::INBOUND || $message->author_type !== 'guest' || $message->is_internal_note) {
            return 'There is no guest message to suggest replies to.';
        }

        if ($property === null || $property->organization_id !== $message->organization_id) {
            return 'This conversation is not attached to a property, so there is no agent to ask.';
        }

        $since = $property->settings['agent']['automatic_replies_since'] ?? null;

        if (! AgentBrief::fromSettings($property->settings)->enabled || ! is_string($since)) {
            return 'This property\'s agent is not answering guests, so it prepares no suggestions.';
        }

        /*
         * The go-live line, read exactly as the automatic replies read it.
         * Anything a guest wrote before it is history: shown in the inbox,
         * never acted on.
         */
        $at = $message->sent_at ?? $message->created_at;

        if ($at === null || $at->lessThan(CarbonImmutable::parse($since)) || $at->lessThan(GoLive::at())) {
            return 'This message was written before the agent went live, so it is history and the agent does not act on it.';
        }

        if ($this->latestGuestMessage($conversation)?->getKey() !== $message->getKey()) {
            return 'The guest has written again since this message.';
        }

        return null;
    }

    /**
     * Prepare the suggestions for one message: the queued job's whole work.
     */
    public function prepare(string $messageId, string $trigger): ?ReplySuggestion
    {
        $message = Message::query()
            ->with(['conversation.property', 'conversation.reservation', 'conversation.guest'])
            ->find($messageId);

        if ($message === null || $this->refusal($message) !== null) {
            return null;
        }

        $row = $this->claim($message, $trigger);

        if ($row === null) {
            return ReplySuggestion::query()->where('guest_message_id', $message->getKey())->first();
        }

        $conversation = $message->conversation;
        $earlier = $this->earlier($message);

        try {
            $result = app(GuestAgent::class)->suggest(
                property: $conversation->property,
                question: (string) $message->body,
                reservation: $conversation->reservation,
                history: $this->history($earlier),
                guestName: $conversation->guest?->fullName(),
                heldDraft: $this->heldDraft($message),
                count: ReplySuggestion::COUNT,
                // The photos and files in the same window, and what the agent
                // saw in the newest guest photo; read in this background job.
                files: app(AttachmentContext::class)->forThread(
                    $conversation,
                    [...$earlier->map(fn (Message $m): string => (string) $m->getKey())->all(), (string) $message->getKey()],
                ),
            );
        } catch (AIProviderUnavailableException $e) {
            return $this->fail($row, Str::limit($e->getMessage(), 400));
        } catch (Throwable $e) {
            // The class only: an exception's message can carry a guest's words
            // or a query, and this reason is shown in the inbox.
            Log::warning('Reply suggestions could not be prepared.', [
                'reply_suggestion_id' => $row->getKey(),
                'exception_type' => $e::class,
            ]);

            return $this->fail($row, sprintf('The agent could not prepare suggestions (%s).', class_basename($e)));
        }

        [$options, $problem] = $this->tidy($result);

        if ($problem !== null) {
            return $this->fail($row, $problem, $result);
        }

        return $this->finish($row, [
            'status' => ReplySuggestion::STATUS_READY,
            'options' => $options,
            'provider' => $result->provider,
            'is_simulated' => ! $result->usedModel,
            'error' => null,
            'generated_at' => now(),
        ]);
    }

    /**
     * Ask again for the latest guest message, because a person pressed the
     * button. Refused, with the reason, when it would be a loop.
     *
     * @throws ValidationException
     */
    public function regenerate(Conversation $conversation): ?ReplySuggestion
    {
        $message = $this->latestGuestMessage($conversation);

        if ($message === null) {
            throw ValidationException::withMessages(['suggestions' => 'There is no guest message to suggest replies to.']);
        }

        $message->setRelation('conversation', $conversation);
        $refusal = $this->refusal($message);

        if ($refusal !== null) {
            throw ValidationException::withMessages(['suggestions' => $refusal]);
        }

        $row = ReplySuggestion::query()->where('guest_message_id', $message->getKey())->first();

        if ($row === null && $conversation->needs_human_at === null) {
            throw ValidationException::withMessages([
                'suggestions' => 'Suggestions are prepared when the agent holds a reply or hands a conversation to you.',
            ]);
        }

        if ($row !== null) {
            $working = $row->status === ReplySuggestion::STATUS_PENDING
                && ($row->started_at === null || $row->started_at->greaterThan(now()->subMinutes(self::STALE_MINUTES)));

            if ($working) {
                return $row;
            }

            if ($row->status === ReplySuggestion::STATUS_USED) {
                throw ValidationException::withMessages(['suggestions' => 'A reply has already been sent to this message.']);
            }

            if ($row->attempts >= self::MAX_ATTEMPTS) {
                throw ValidationException::withMessages([
                    'suggestions' => sprintf('Suggestions have been prepared %d times for this message already. Write the reply yourself, or ask the agent for a draft.', $row->attempts),
                ]);
            }

            if ($row->updated_at !== null && $row->updated_at->greaterThan(now()->subSeconds(self::COOLDOWN_SECONDS))) {
                throw ValidationException::withMessages(['suggestions' => 'Suggestions were prepared moments ago. Try again in a minute.']);
            }

            $row->forceFill([
                'status' => ReplySuggestion::STATUS_PENDING,
                'options' => null,
                'error' => null,
                'started_at' => null,
                'generated_at' => null,
                'dismissed_at' => null,
                'dismissed_by_id' => null,
            ])->save();
        }

        PrepareReplySuggestions::dispatch(
            $message->getKey(),
            $message->organization_id,
            $row?->trigger ?? ReplySuggestion::TRIGGER_HANDED_OFF,
        )->afterCommit();

        return ReplySuggestion::query()->where('guest_message_id', $message->getKey())->first();
    }

    /** Put them away without sending anything. */
    public function dismiss(ReplySuggestion $suggestion, User $by): ReplySuggestion
    {
        if (in_array($suggestion->status, [ReplySuggestion::STATUS_READY, ReplySuggestion::STATUS_FAILED], true)) {
            $suggestion->forceFill([
                'status' => ReplySuggestion::STATUS_DISMISSED,
                'dismissed_at' => now(),
                'dismissed_by_id' => $by->getKey(),
            ])->save();
        }

        return $suggestion;
    }

    /**
     * The suggestions for the conversation's latest guest message, if any.
     */
    public function current(Conversation $conversation): ?ReplySuggestion
    {
        $message = $this->latestGuestMessage($conversation);

        return $message === null ? null : ReplySuggestion::query()->where('guest_message_id', $message->getKey())->first();
    }

    /**
     * Whether somebody has replied to the guest since the message the
     * suggestions are for. A reply that failed to send does not count: the
     * guest is still waiting.
     */
    public function answered(ReplySuggestion $suggestion): bool
    {
        $message = $suggestion->guestMessage()->first();

        if ($message === null) {
            return true;
        }

        return Message::query()
            ->where('conversation_id', $suggestion->conversation_id)
            ->where('direction', Message::OUTBOUND)
            ->where('is_internal_note', false)
            ->where('status', '!=', 'failed')
            ->where('created_at', '>=', $message->created_at)
            ->whereKeyNot($message->getKey())
            ->exists();
    }

    /**
     * Record what a person sent with the suggestions on screen, once the send
     * has an outcome, and teach the agent from it when it was not refused.
     *
     * Never throws: the send already happened (or already failed), and a
     * mistake in keeping the record must not turn a sent reply into an error
     * on the person's screen.
     */
    public function recordSend(
        ReplySuggestion $suggestion,
        ?int $pickedIndex,
        string $finalText,
        ?Message $sent,
        ?Throwable $failure,
        User $by,
    ): ?ReplySuggestionInteraction {
        try {
            $options = $suggestion->texts();
            $picked = $pickedIndex === null ? null : ($options[$pickedIndex] ?? null);

            [$outcome, $reason] = match (true) {
                $failure !== null || $sent === null => [
                    ReplySuggestionInteraction::OUTCOME_FAILED,
                    'It could not be sent: '.Str::limit($failure?->getMessage() ?? 'no message was written.', 300),
                ],
                $sent->status === 'failed' => [
                    ReplySuggestionInteraction::OUTCOME_FAILED,
                    $sent->failure_reason ?? 'The channel did not accept it.',
                ],
                ($sent->metadata['delivery']['simulated'] ?? false) === true => [
                    ReplySuggestionInteraction::OUTCOME_SIMULATED,
                    $sent->metadata['delivery']['reason'] ?? 'Recorded here, but no live transport carried it.',
                ],
                default => [ReplySuggestionInteraction::OUTCOME_SENT, null],
            };

            $interaction = ReplySuggestionInteraction::query()->create([
                'organization_id' => $suggestion->organization_id,
                'property_id' => $suggestion->property_id,
                'conversation_id' => $suggestion->conversation_id,
                'reply_suggestion_id' => $suggestion->getKey(),
                'guest_message_id' => $suggestion->guest_message_id,
                'sent_message_id' => $sent?->getKey(),
                'options' => $options,
                'picked_index' => $picked === null ? null : $pickedIndex,
                'final_text' => $sent?->body ?? $finalText,
                'edited' => $picked === null ? null : self::normal($picked) !== self::normal($sent?->body ?? $finalText),
                'edit_distance' => $picked === null ? null : self::distance($picked, $sent?->body ?? $finalText),
                'outcome' => $outcome,
                'outcome_reason' => $reason === null ? null : Str::limit($reason, 500),
                'user_id' => $by->getKey(),
            ]);

            // A refused send leaves the guest waiting: the suggestions stay on
            // screen to try again, and nothing is learned from words nobody
            // received.
            if ($outcome !== ReplySuggestionInteraction::OUTCOME_FAILED) {
                $suggestion->forceFill(['status' => ReplySuggestion::STATUS_USED, 'used_at' => now()])->save();

                $guestMessage = $suggestion->guestMessage()->with('conversation')->first();

                if ($guestMessage?->conversation !== null) {
                    $this->examples->learn($interaction, $guestMessage, $guestMessage->conversation, $by);
                }
            }

            return $interaction;
        } catch (Throwable $e) {
            Log::error('A suggested reply was sent but its record could not be kept.', [
                'reply_suggestion_id' => $suggestion->getKey(),
                'exception_type' => $e::class,
            ]);

            return null;
        }
    }

    /**
     * How much a person changed the option they picked, in characters.
     *
     * Cheap on purpose: what both texts share at the start and the end is set
     * aside, and only what is left in the middle is compared.
     */
    public static function distance(string $from, string $to): int
    {
        $a = mb_str_split($from);
        $b = mb_str_split($to);

        while ($a !== [] && $b !== [] && $a[0] === $b[0]) {
            array_shift($a);
            array_shift($b);
        }

        while ($a !== [] && $b !== [] && end($a) === end($b)) {
            array_pop($a);
            array_pop($b);
        }

        $left = implode('', $a);
        $right = implode('', $b);

        // A full edit distance on two long middles is quadratic; past this
        // size the longer middle is a fair enough measure.
        return strlen($left) * strlen($right) <= 250_000
            ? levenshtein($left, $right)
            : max(count($a), count($b));
    }

    /**
     * The conversation's newest message from the guest.
     */
    public function latestGuestMessage(Conversation $conversation): ?Message
    {
        return Message::query()
            ->where('conversation_id', $conversation->getKey())
            ->where('direction', Message::INBOUND)
            ->where('is_internal_note', false)
            ->orderByRaw('COALESCE(sent_at, created_at) DESC')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Take the row for this message, creating it if need be. Null when it is
     * not this worker's to fill: already done, or somebody else is on it.
     */
    private function claim(Message $message, string $trigger): ?ReplySuggestion
    {
        $row = ReplySuggestion::query()->where('guest_message_id', $message->getKey())->first();

        if ($row === null) {
            try {
                // Its own transaction, so a lost race is a savepoint rolled
                // back rather than a caller's transaction left unusable.
                $row = DB::transaction(fn (): ReplySuggestion => ReplySuggestion::query()->create([
                    'organization_id' => $message->organization_id,
                    'property_id' => $message->conversation->property_id,
                    'conversation_id' => $message->conversation_id,
                    'guest_message_id' => $message->getKey(),
                    'status' => ReplySuggestion::STATUS_PENDING,
                    'trigger' => $trigger,
                ]));
            } catch (UniqueConstraintViolationException) {
                $row = ReplySuggestion::query()->where('guest_message_id', $message->getKey())->first();
            }
        }

        if ($row === null || $row->status !== ReplySuggestion::STATUS_PENDING) {
            return null;
        }

        $taken = ReplySuggestion::query()
            ->whereKey($row->getKey())
            ->where('status', ReplySuggestion::STATUS_PENDING)
            ->where(fn ($query) => $query->whereNull('started_at')
                ->orWhere('started_at', '<', now()->subMinutes(self::STALE_MINUTES)->toIso8601String()))
            ->update(['started_at' => now()->toIso8601String(), 'attempts' => DB::raw('attempts + 1')]);

        return $taken === 1 ? $row->refresh() : null;
    }

    private function fail(ReplySuggestion $row, string $reason, ?AIReplySuggestions $result = null): ReplySuggestion
    {
        return $this->finish($row, [
            'status' => ReplySuggestion::STATUS_FAILED,
            'options' => null,
            'provider' => $result?->provider ?? $row->provider,
            'error' => $reason,
            'generated_at' => now(),
        ]);
    }

    /**
     * Write what this run found, unless the row stopped waiting for it while
     * it ran: a reply went to the guest meanwhile and the suggestions were
     * put away ({@see SupersededDrafts}), which stays the record.
     *
     * @param  array<string, mixed>  $values
     */
    private function finish(ReplySuggestion $row, array $values): ReplySuggestion
    {
        return DB::transaction(function () use ($row, $values): ReplySuggestion {
            $current = ReplySuggestion::query()->whereKey($row->getKey())->lockForUpdate()->first();

            if ($current === null || $current->status !== ReplySuggestion::STATUS_PENDING) {
                return $current ?? $row;
            }

            $current->forceFill($values)->save();

            return $current;
        });
    }

    /**
     * Three different, non-empty replies, or the reason there are not.
     *
     * @return array{0: list<string>, 1: string|null}
     */
    private function tidy(AIReplySuggestions $result): array
    {
        $options = [];
        $seen = [];

        foreach ($result->replies as $reply) {
            $text = trim(mb_substr(str_replace(["\r\n", "\r"], "\n", trim($reply)), 0, self::OPTION_LIMIT));
            $key = self::normal($text);

            if ($key === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $options[] = $text;
        }

        if (count($options) < ReplySuggestion::COUNT) {
            return [[], sprintf(
                'The agent offered %s, not %d different ones.',
                match (count($options)) {
                    0 => 'no usable replies',
                    1 => 'one usable reply',
                    default => count($options).' different replies',
                },
                ReplySuggestion::COUNT,
            )];
        }

        return [array_slice($options, 0, ReplySuggestion::COUNT), null];
    }

    /**
     * The conversation before this message, oldest first, as the automatic
     * reply reads it.
     *
     * @return Collection<int, Message>
     */
    private function earlier(Message $message): Collection
    {
        return Message::query()
            ->where('conversation_id', $message->conversation_id)
            ->where('is_internal_note', false)
            ->whereKeyNot($message->getKey())
            ->orderByRaw('COALESCE(sent_at, created_at) DESC')
            ->orderByDesc('id')
            ->limit(20)
            ->get(['id', 'direction', 'body', 'sent_at', 'created_at'])
            ->reverse()
            ->values();
    }

    /**
     * @param  Collection<int, Message>  $earlier
     * @return list<array{role: string, body: string}>
     */
    private function history(Collection $earlier): array
    {
        return $earlier
            ->map(fn (Message $m): array => [
                'role' => $m->direction === Message::INBOUND ? 'guest' : 'host',
                'body' => (string) $m->body,
            ])
            ->values()
            ->all();
    }

    /** The draft the agent held for this message, if it held one. */
    private function heldDraft(Message $message): ?string
    {
        $draft = AgentActivity::query()
            ->where('conversation_id', $message->conversation_id)
            ->where('kind', AgentActivity::KIND_HELD)
            ->where('detail->inbound_message_id', $message->getKey())
            ->latest('occurred_at')
            ->value('detail');

        $draft = is_string($draft) ? json_decode($draft, true) : $draft;

        return is_array($draft) && is_string($draft['draft'] ?? null) ? $draft['draft'] : null;
    }

    private static function normal(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }
}
