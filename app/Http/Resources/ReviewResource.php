<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Agents\Models\AgentAction;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Services\ReviewService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Review
 */
class ReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $postsToChannel = app(ReviewService::class)->postsToChannel($this->resource);
        $channel = $this->channelLabel();

        return [
            'id' => $this->id,
            'direction' => $this->direction,
            'source' => $this->source,
            'external_url' => $this->external_url,

            // The raw score with its own scale, plus the normalised
            // percentage. Both, because 9 out of 10 and 9 out of 5 are not the
            // same review and a single number cannot say which this is.
            'rating' => $this->rating,
            'rating_scale' => (int) $this->rating_scale,
            'rating_percent' => $this->rating_percent,
            // The channel's own score with its decimals (Booking.com's 8.8),
            // and how to print it.
            'rating_value' => $this->rating_value,
            'score_label' => $this->scoreLabel(),
            'category_ratings' => $this->category_ratings,
            'is_negative' => $this->isNegative(),

            'title' => $this->title,
            'public_comment' => $this->public_comment,
            'private_comment' => $this->private_comment,

            'response' => $this->response,
            'has_response' => $this->hasResponse(),
            'responded_at' => $this->responded_at?->toIso8601String(),
            'response_hours' => $this->responseHours(),

            'status' => $this->status,
            // Suppressed here, still public there. Reported as its own field
            // so an interface can say so rather than implying it was removed.
            'is_hidden_internally' => $this->status === Review::HIDDEN,

            // Where the guest wrote it, by name, and the name the channel gave
            // when there is no guest record here.
            'ota' => $this->ota,
            'channel_label' => $channel,
            'reviewer_name' => $this->metadata['reviewer_name'] ?? null,

            // Airbnb keeps the review hidden until the host has reviewed the
            // guest. Not ours to change from here, and not answerable yet.
            'hidden_on_channel' => (bool) $this->hidden_on_channel,

            // Where a reply stands on the channel: null (none yet), posting,
            // posted, failed (with the channel's reason) or local (kept here
            // because the channel takes no replies from us).
            'reply_status' => $this->reply_status,
            'reply_error' => $this->reply_error,
            'reply_posted_at' => $this->reply_posted_at?->toIso8601String(),
            'posts_to_channel' => $postsToChannel,
            'reply_note' => $this->replyNote($postsToChannel, $channel),

            // The bot's draft or reply, with why it waited for a person.
            'auto_reply' => $this->whenLoaded('replyAction', fn (): ?array => $this->autoReply($this->replyAction)),

            'property_id' => $this->property_id,
            'reservation_id' => $this->reservation_id,
            'guest_id' => $this->guest_id,
            'property' => new PropertyResource($this->whenLoaded('property')),
            'guest' => new GuestResource($this->whenLoaded('guest')),

            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'stay_date' => $this->stay_date?->toDateString(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * What the screen says under a reply that is not on the channel: in the
     * channel's own name, so nobody believes a guest read it on Airbnb.
     */
    private function replyNote(bool $postsToChannel, ?string $channel): ?string
    {
        if ($channel === null || $postsToChannel && $this->reply_status !== Review::REPLY_LOCAL) {
            return null;
        }

        return sprintf('Saved here only, not on %s', $channel);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function autoReply(?AgentAction $action): ?array
    {
        if ($action === null) {
            return null;
        }

        $arguments = $action->arguments ?? [];

        return [
            'id' => $action->id,
            'status' => $action->status,
            'is_open' => $action->isOpen(),
            'was_autonomous' => (bool) $action->was_autonomous,
            'reply' => $arguments['reply'] ?? null,
            'reasons' => array_values(array_filter(
                is_array($arguments['_reasons'] ?? null) ? $arguments['_reasons'] : [],
                'is_array',
            )),
            'outcome' => $action->outcome,
            'expires_at' => $action->expires_at?->toIso8601String(),
            'created_at' => $action->created_at?->toIso8601String(),
        ];
    }
}
