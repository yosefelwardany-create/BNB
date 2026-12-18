<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Agents\Services\AgentOnDuty;
use App\Domain\Agents\Services\ConversationPause;
use App\Domain\Channels\Services\ChannelMessageImporter;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Services\MessageAttachments;
use App\Domain\Messaging\Services\MessageTranslations;
use App\Domain\Messaging\Support\AirbnbLink;
use App\Domain\Messaging\Support\AttachmentLines;
use App\Domain\Messaging\Support\HandoffEvidence;
use App\Domain\Messaging\Support\ThreadTopics;
use App\Domain\Reviews\Services\GuestReviews;
use App\Domain\WhatsApp\Services\WhatsAppWindow;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Conversation
 */
class ConversationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // The thread itself, as opened: the one payload with its messages.
        $thread = $this->relationLoaded('messages');
        $onDuty = $this->agentOnDuty($request, $thread);

        return [
            'id' => $this->id,
            'subject' => $this->subject,
            'title' => $this->displayTitle(),
            'participant_type' => $this->participant_type,
            'status' => $this->status,
            'priority' => $this->priority,

            'reservation_id' => $this->reservation_id,
            'guest_id' => $this->guest_id,
            'owner_id' => $this->owner_id,
            'property_id' => $this->property_id,
            'listing_id' => $this->listing_id,

            'guest' => new GuestResource($this->whenLoaded('guest')),
            'property' => new PropertyResource($this->whenLoaded('property')),
            'reservation' => new ReservationResource($this->whenLoaded('reservation')),

            'assigned_to_id' => $this->assigned_to_id,
            'team_id' => $this->team_id,
            'assignee' => new UserResource($this->whenLoaded('assignee')),

            'unread_count' => (int) $this->unread_count,
            'messages_count' => (int) $this->messages_count,
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            // "Photo" or "File: menu.pdf" where an older preview has a
            // channel's attachment link.
            'last_message_preview' => AttachmentLines::storedPreview($this->last_message_preview, $this->channel),
            // The latest guest message in the account's language, when it was
            // translated: kept on the thread, so the list reads no messages.
            'last_message_translation' => app(MessageTranslations::class)->listPreview($this->resource),
            'last_message_direction' => $this->last_message_direction,

            // The inbox's primary sort. Sent as a computed value so the front
            // end never has to reimplement what "waiting" means.
            'is_awaiting_reply' => $this->isAwaitingReply(),
            'minutes_waiting' => $this->minutesWaiting(),

            'first_response_minutes' => $this->first_response_minutes,
            'last_inbound_at' => $this->last_inbound_at?->toIso8601String(),
            'last_outbound_at' => $this->last_outbound_at?->toIso8601String(),
            'snoozed_until' => $this->snoozed_until?->toIso8601String(),

            // Handed to a person by the agent and not yet answered by one.
            // With the thread (and only there): the guest message it was
            // handed over about, and what in it to mark.
            'needs_human' => $this->needs_human_at === null ? null : [
                'since' => $this->needs_human_at->toIso8601String(),
                'reason' => $this->needs_human_reason,
            ] + ($thread ? ['evidence' => HandoffEvidence::of($this->resource, $this->messages)] : []),

            // Whether the agent is paused for this guest, why and since when,
            // and who last let it answer again. With the thread only: the
            // list does not show it, and it is worked out, not stored.
            'agent_pause' => $this->when($thread, fn (): ?array => app(ConversationPause::class)->state($this->resource)),

            // Whether the property's agent is answering this guest on its own
            // right now (on, not paused, nothing in its way), and in a few
            // words why not. On the list, worked out for the page at once,
            // and on the thread.
            'agent_active' => $this->when($onDuty !== null, fn (): bool => $onDuty['active']),
            'agent_state' => $this->when($onDuty !== null, fn (): string => $onDuty['code']),
            'agent_state_reason' => $this->when($onDuty !== null, fn (): string => $onDuty['reason']),

            // What the thread is about, with why, so staff can trust the
            // filter: [{key: "money_claim", label: "Money claim", reason:
            // "Mentions refund"}]. Null until it has been classified.
            //
            // With the thread, each also says where its words are, so they
            // can be marked: {message_id, start, length, text, kind}, or null when
            // nothing the guest wrote points at it. Never on the list, which
            // has no messages to mark and is read far more often.
            'topics' => $this->topics === null ? null : array_values(array_map(fn (string $topic): array => [
                'key' => $topic,
                'label' => ThreadTopics::LABELS[$topic] ?? $topic,
                'reason' => $this->topic_reasons[$topic] ?? null,
            ] + ($thread ? ['evidence' => $this->evidenceOf($topic)] : []), array_filter($this->topics, fn ($topic): bool => is_string($topic)))),

            // On its property but on no room yet: the inbox asks a person to
            // choose the room, and the bot leaves it alone until then.
            'needs_room' => is_array($this->metadata[ChannelMessageImporter::NEEDS_ROOM] ?? null) ? [
                'since' => $this->metadata[ChannelMessageImporter::NEEDS_ROOM]['since'] ?? null,
                'reason' => $this->metadata[ChannelMessageImporter::NEEDS_ROOM]['reason'] ?? null,
            ] : null,

            'channel' => $this->channel,
            'source_channel' => $this->metadata['source_channel'] ?? $this->channel,
            // "Open on Airbnb": the conversation, else the reservation, else
            // the host's inbox, and which of those it is. Null if not Airbnb.
            'airbnb_link' => AirbnbLink::forConversation($this->resource),
            // A WhatsApp thread's number and its 24-hour window; null on
            // every other channel.
            'whatsapp' => app(WhatsAppWindow::class)->state($this->resource),
            'messages' => MessageResource::collection($this->whenLoaded('messages')),

            // With the thread: whether guest messages are translated and into
            // what, the language the guest writes in (which a reply may be
            // sent in), and how many translations it is still waiting for.
            'translation' => $this->when($thread, fn (): array => app(MessageTranslations::class)->threadState($this->resource, $this->messages)),
            // What the composer may attach here, and why not when it may not:
            // a channel that carries no files says so before anything is
            // uploaded. With the thread only.
            'attachments_support' => $this->when($thread, fn (): array => app(MessageAttachments::class)->support($this->resource)),
            // With the thread: an Airbnb guest who has left and is waiting
            // for our review of them, with the deadline and whether it can be
            // posted from here (and why not). Null when they are not.
            'pending_guest_review' => $this->when($thread, fn (): ?array => app(GuestReviews::class)->pendingFor($this->resource, $request->user())),

            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * Whether the agent is answering this guest: from the list's answers for
     * its page when there are some, worked out for the opened thread, and
     * left out of every other response.
     *
     * @return array{active: bool, code: string, reason: string}|null
     */
    private function agentOnDuty(Request $request, bool $thread): ?array
    {
        $page = $request->attributes->get(AgentOnDuty::REQUEST_KEY);

        if (is_array($page) && isset($page[(string) $this->getKey()])) {
            return $page[(string) $this->getKey()];
        }

        return $thread ? app(AgentOnDuty::class)->of($this->resource) : null;
    }

    /**
     * Where a topic's words are, as the classifier recorded them, or null.
     *
     * @return array{message_id: string, start: int, length: int, text: string, kind: 'words'}|null
     */
    private function evidenceOf(string $topic): ?array
    {
        $span = $this->topic_evidence[$topic] ?? null;

        if (! is_array($span) || ! is_string($span['message_id'] ?? null) || ! is_int($span['start'] ?? null)
            || ! is_int($span['length'] ?? null) || ! is_string($span['text'] ?? null)) {
            return null;
        }

        return [
            'message_id' => $span['message_id'],
            'start' => $span['start'],
            'length' => $span['length'],
            'text' => $span['text'],
            // As the hand-off's evidence says it, so one reader serves both.
            'kind' => 'words',
        ];
    }
}
