<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Domain\Pricing\Models\PricingAssistantBatch;
use App\Domain\Pricing\Models\PricingAssistantBatchChange;
use App\Domain\Users\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An accepted batch of the pricing bot's suggestions, for the history.
 *
 * `undo_blocked_reason` is what always stops an undo (already undone, or a
 * later batch changed the same values); a change a person made by hand
 * since is only found by trying, because it can be overwritten on purpose.
 *
 * @mixin PricingAssistantBatch
 */
class PricingAssistantBatchResource extends JsonResource
{
    private ?string $blocked = null;

    public function blockedBy(?string $reason): self
    {
        $this->blocked = $reason;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PricingAssistantBatch $batch */
        $batch = $this->resource;
        $blocked = $batch->isApplied() ? $this->blocked : 'Already undone.';

        return [
            'id' => $batch->getKey(),
            'created_at' => $batch->created_at?->toIso8601String(),
            'created_by' => $this->person($batch->createdBy),
            'status' => $batch->status,
            'undone_at' => $batch->undone_at?->toIso8601String(),
            'undone_by' => $this->person($batch->undoneBy),
            'summary' => $batch->summary,
            'suggestions' => array_values((array) $batch->suggestions),
            'changes_count' => (int) $batch->changes_count,
            'can_undo' => $blocked === null,
            'undo_blocked_reason' => $blocked,
            'undo_forced' => (bool) $batch->undo_forced,
            'undo_notes' => array_values((array) ($batch->undo_notes ?? [])),
            'changes' => $batch->relationLoaded('entries')
                ? $batch->entries->take(500)->map(fn (PricingAssistantBatchChange $change): array => [
                    'type' => $change->type,
                    'property_id' => $change->property_id,
                    'property_name' => $change->display['property_name'] ?? null,
                    'date' => $change->night?->toDateString(),
                    'key' => $change->setting_key,
                    'label' => $change->display['label'] ?? null,
                    'from' => $change->display['from'] ?? null,
                    'to' => $change->display['to'] ?? null,
                    'currency' => $change->display['currency'] ?? null,
                ])->values()->all()
                : [],
        ];
    }

    /**
     * @return array{id: string, name: string}|null
     */
    private function person(?User $user): ?array
    {
        return $user === null ? null : ['id' => (string) $user->getKey(), 'name' => $user->fullName()];
    }
}
