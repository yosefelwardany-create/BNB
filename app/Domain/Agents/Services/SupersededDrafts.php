<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\Enums\AgentCapability;
use App\Domain\Agents\Models\AgentAction;
use App\Domain\Agents\Models\AgentActivity;
use App\Domain\Agents\Models\ReplySuggestion;
use App\Domain\Agents\Support\HeldDraft;
use App\Domain\Messaging\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The drafts in a conversation, put away once a reply has gone to the guest.
 *
 * A conversation can hold replies nobody has sent yet: the ones the agent held
 * for review, the three it suggested, and a message it was asked to send that
 * waits for approval. Each answers the guest as things stood when it was
 * written. Once anything reaches the guest (typed here, sent from one of those
 * drafts, sent by the agent or an automation, or written in the channel's own
 * app and imported) the conversation has moved on, and they stop being offered.
 *
 * Called by {@see Message} whenever one is written or its status changes, so
 * no way of sending can miss it. Only a message that went counts: not a note,
 * not one still queued, and not one the channel refused, which leaves the
 * guest waiting and the drafts with them.
 *
 * Only drafts from before the reply are put away: written at or before it, or
 * answering a guest message at or before it, in the thread's own order. A
 * draft for a newer guest message stays. The draft or the suggestions the
 * reply was sent from are left to that send to mark, and nothing in another
 * conversation is read.
 *
 * Nothing is deleted. A held draft is marked superseded, with the reply that
 * did it; suggestions are dismissed with no person named; a proposal waiting
 * for approval expires with the reason, and the agent's activity says so, as
 * it does for any proposal that expires.
 */
final class SupersededDrafts
{
    /** What a message's status says once it has gone, or is on its way. */
    private const WENT = ['queued', 'sending', 'sent', 'delivered', 'read'];

    public const ACTION_OUTCOME = 'A reply went to the guest in this conversation before anyone decided, so this was put away.';

    public function __construct(private readonly HeldDrafts $held) {}

    /**
     * Whether this message reached the guest, or is on its way: a reply, not
     * a note, with a time it went and a status that is not a refusal.
     *
     * A reply is written queued and only then handed to its channel, and the
     * channel's answer can be a refusal, so a queued reply counts only once it
     * has a time it went. Until then it may still fail.
     */
    public static function wentToGuest(Message $message): bool
    {
        return $message->direction === Message::OUTBOUND
            && ! $message->is_internal_note
            && in_array($message->status, self::WENT, true)
            && $message->sent_at !== null;
    }

    /**
     * The model's hook: a message was written, or its status or the time it
     * went changed.
     *
     * Never throws. The reply has gone whatever happens here, and a draft
     * left on screen is the lesser harm: a person can still put it away.
     */
    public function recorded(Message $message, bool $created): void
    {
        if (! self::wentToGuest($message) || (! $created && ! $message->wasChanged(['status', 'sent_at']))) {
            return;
        }

        try {
            // Its own transaction, so a failure here is a savepoint rolled
            // back rather than a caller's transaction left unusable.
            DB::transaction(fn () => $this->putAway($message));
        } catch (Throwable $e) {
            Log::warning('Drafts could not be put away after a reply went to the guest.', [
                'message_id' => $message->getKey(),
                'conversation_id' => $message->conversation_id,
                'exception_type' => $e::class,
            ]);
        }
    }

    /**
     * Put away every draft in the reply's conversation from before it.
     *
     * @return array{held_drafts: int, suggestions: int, proposals: int} how many of each were put away now
     */
    public function putAway(Message $reply): array
    {
        if (! self::wentToGuest($reply) || $reply->conversation_id === null) {
            return ['held_drafts' => 0, 'suggestions' => 0, 'proposals' => 0];
        }

        $at = CarbonImmutable::instance($reply->sent_at);

        return [
            'held_drafts' => $this->heldDrafts($reply, $at),
            'suggestions' => $this->suggestions($reply, $at),
            'proposals' => $this->proposals($reply, $at),
        ];
    }

    /**
     * The agent's held replies still waiting, except the one this reply was
     * sent from: that one is being sent, and its send marks it.
     */
    private function heldDrafts(Message $reply, CarbonImmutable $at): int
    {
        $sending = $reply->metadata['held_draft_id'] ?? null;

        $waiting = Message::query()
            ->forOrganization($reply->organization_id)
            ->where('conversation_id', $reply->conversation_id)
            ->where('is_internal_note', true)
            ->where(fn (Builder $held) => $held
                ->whereRaw("(metadata->'held_draft') is not null")
                ->orWhere('body', 'like', HeldDraft::PREFIX.'%'))
            ->whereRaw("coalesce(metadata->'held_draft'->>'state', ?) = ?", [HeldDraft::PENDING, HeldDraft::PENDING])
            ->when(is_string($sending), fn (Builder $query) => $query->whereKeyNot($sending))
            ->get();

        $drafts = $waiting
            ->map(fn (Message $note): ?HeldDraft => HeldDraft::of($note))
            ->filter(fn (?HeldDraft $draft): bool => $draft !== null && $draft->state() === HeldDraft::PENDING);

        $asked = $this->positions($reply, $drafts->map(fn (HeldDraft $draft): ?string => $draft->forMessageId())->all());
        $count = 0;

        foreach ($drafts as $draft) {
            $before = $this->position($draft->note)->lessThanOrEqualTo($at)
                || ($asked->get((string) $draft->forMessageId())?->lessThanOrEqualTo($at) ?? false);

            if ($before && $this->held->supersede((string) $draft->note->getKey(), $reply)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The agent's suggested replies, being prepared or on offer, except the
     * ones this reply was sent from: their send marks them used.
     */
    private function suggestions(Message $reply, CarbonImmutable $at): int
    {
        $using = $reply->metadata['reply_suggestion_id'] ?? null;
        $open = [ReplySuggestion::STATUS_PENDING, ReplySuggestion::STATUS_READY];

        $offered = ReplySuggestion::query()
            ->forOrganization($reply->organization_id)
            ->where('conversation_id', $reply->conversation_id)
            ->whereIn('status', $open)
            ->when(is_string($using), fn (Builder $query) => $query->whereKeyNot($using))
            ->get(['id', 'guest_message_id', 'created_at']);

        $asked = $this->positions($reply, $offered->pluck('guest_message_id')->all());
        $count = 0;

        foreach ($offered as $suggestion) {
            $before = ($suggestion->created_at?->lessThanOrEqualTo($at) ?? false)
                || ($asked->get((string) $suggestion->guest_message_id)?->lessThanOrEqualTo($at) ?? false);

            if (! $before) {
                continue;
            }

            // Only if still open: a person may have used or put them away
            // a moment ago, and that is the truer record.
            $count += ReplySuggestion::query()
                ->forOrganization($reply->organization_id)
                ->whereKey($suggestion->getKey())
                ->whereIn('status', $open)
                ->update([
                    'status' => ReplySuggestion::STATUS_DISMISSED,
                    'dismissed_at' => CarbonImmutable::now()->toIso8601String(),
                ]);
        }

        return $count;
    }

    /**
     * Messages to this guest the agent was asked to send, still waiting for a
     * person to approve them. Approving one now would send an answer to a
     * conversation that has moved on, so it expires, as a proposal nobody
     * decided on does, with the reason on it and in the agent's activity.
     */
    private function proposals(Message $reply, CarbonImmutable $at): int
    {
        $waiting = AgentAction::query()
            ->forOrganization($reply->organization_id)
            ->where('conversation_id', $reply->conversation_id)
            ->where('capability', AgentCapability::SendMessage->value)
            ->where('status', AgentAction::STATUS_PROPOSED)
            ->where('created_at', '<=', $at->toIso8601String())
            ->get();
        $count = 0;

        foreach ($waiting as $action) {
            $expired = AgentAction::query()
                ->forOrganization($reply->organization_id)
                ->whereKey($action->getKey())
                ->where('status', AgentAction::STATUS_PROPOSED)
                ->update([
                    'status' => AgentAction::STATUS_EXPIRED,
                    'outcome' => self::ACTION_OUTCOME,
                    'decided_at' => CarbonImmutable::now()->toIso8601String(),
                ]);

            if ($expired !== 1) {
                continue;
            }

            AgentActivity::record([
                'organization_id' => $action->organization_id,
                'property_id' => $action->property_id,
                'reservation_id' => $action->reservation_id,
                'conversation_id' => $action->conversation_id,
                'kind' => AgentActivity::KIND_EXPIRED,
                'summary' => sprintf(
                    '%s - put away, a reply went to the guest first: %s',
                    $action->capability->label(),
                    $action->summary,
                ),
                'detail' => [
                    'action_id' => $action->getKey(),
                    'capability' => $action->capability->value,
                    'superseded_by_message_id' => $reply->getKey(),
                ],
                // Nobody decided, and the agent did not either: a reply did.
                'is_autonomous' => false,
            ]);

            $count++;
        }

        return $count;
    }

    /**
     * Where these messages of the reply's conversation sit in the thread:
     * when each went, else when it was written.
     *
     * @param  array<int, string|null>  $ids
     * @return Collection<string, CarbonImmutable>
     */
    private function positions(Message $reply, array $ids): Collection
    {
        $ids = array_values(array_unique(array_filter($ids, 'is_string')));

        if ($ids === []) {
            return collect();
        }

        return Message::query()
            ->forOrganization($reply->organization_id)
            ->where('conversation_id', $reply->conversation_id)
            ->whereKey($ids)
            ->get(['id', 'sent_at', 'created_at'])
            ->mapWithKeys(fn (Message $message): array => [(string) $message->getKey() => $this->position($message)]);
    }

    private function position(Message $message): CarbonImmutable
    {
        return CarbonImmutable::instance($message->sent_at ?? $message->created_at ?? CarbonImmutable::now());
    }
}
