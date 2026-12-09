<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Messaging\Models\ScheduledMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ScheduledMessage
 */
class ScheduledMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'body' => $this->body,
            'send_at' => $this->send_at?->utc()->toIso8601String(),
            'status' => $this->status,
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator === null ? null : [
                'id' => $this->creator->getKey(),
                'name' => $this->creator->name,
            ]),
            // Who or what queued it: a person, or a template a person
            // switched on for this property.
            'source' => $this->message_template_id === null ? 'staff' : 'template',
            'template' => $this->whenLoaded('template', fn () => $this->template === null ? null : [
                'id' => $this->template->getKey(),
                'name' => $this->template->name,
            ], null),
            'reservation_id' => $this->reservation_id,
            'timing' => $this->timing,
            'timing_label' => $this->timingRule()?->describe(),
            'edited_at' => $this->edited_at?->toIso8601String(),
            'message_id' => $this->message_id,
            'failure_reason' => $this->failure_reason,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
