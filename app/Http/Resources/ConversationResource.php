<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Channels\Services\ChannelMessageImporter;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\AirbnbLink;
use App\Domain\Messaging\Support\ThreadTopics;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Conversation
 */
class ConversationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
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
            'last_message_preview' => $this->last_message_preview,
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
            'needs_human' => $this->needs_human_at === null ? null : [
                'since' => $this->needs_human_at->toIso8601String(),
                'reason' => $this->needs_human_reason,
            ],

            // What the thread is about, with why, so staff can trust the
            // filter: [{key: "money_claim", label: "Money claim", reason:
            // "Mentions refund"}]. Null until it has been classified.
            'topics' => $this->topics === null ? null : array_values(array_map(fn (string $topic): array => [
                'key' => $topic,
                'label' => ThreadTopics::LABELS[$topic] ?? $topic,
                'reason' => $this->topic_reasons[$topic] ?? null,
            ], array_filter($this->topics, fn ($topic): bool => is_string($topic)))),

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
            'messages' => MessageResource::collection($this->whenLoaded('messages')),

            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
