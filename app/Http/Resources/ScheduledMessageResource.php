<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Messaging\Support\Languages;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ScheduledMessage
 */
class ScheduledMessageResource extends JsonResource
{
    /**
     * @return array{original: string, source_language: string|null, target_language: string|null, target_language_name: string|null, edited: bool}|null
     */
    private function translationSummary(): ?array
    {
        // Read only when loaded: a row selected by column, or written before
        // the column existed, has nothing to say here.
        $stored = array_key_exists('translation', $this->resource->getAttributes()) ? $this->resource->translation : null;

        if (! is_array($stored)) {
            return null;
        }

        return [
            'original' => (string) ($stored['original'] ?? ''),
            'source_language' => $stored['source_language'] ?? null,
            'target_language' => $stored['target_language'] ?? null,
            'target_language_name' => Languages::name($stored['target_language'] ?? null),
            'edited' => (bool) ($stored['edited'] ?? false),
        ];
    }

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
            // Written in the account's language and going in the guest's:
            // what the person wrote, and the two languages.
            'translation' => $this->translationSummary(),
            'message_id' => $this->message_id,
            'failure_reason' => $this->failure_reason,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
