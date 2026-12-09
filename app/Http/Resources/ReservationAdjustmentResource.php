<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Reservations\Models\ReservationAdjustment;
use App\Domain\Reservations\Services\ReservationAdjustments;
use App\Domain\Reservations\Services\ReservationRevisions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A change to a booking worked out in Habitat, with the message and the
 * numbers that go with it.
 *
 * @mixin ReservationAdjustment
 */
class ReservationAdjustmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ReservationAdjustment $adjustment */
        $adjustment = $this->resource;
        $service = app(ReservationAdjustments::class);
        $currency = $adjustment->currency;

        return [
            'id' => $adjustment->getKey(),
            'reservation_id' => $adjustment->reservation_id,
            'status' => $adjustment->status,
            'status_label' => ReservationAdjustment::LABELS[$adjustment->status] ?? $adjustment->status,
            'is_open' => $adjustment->isOpen(),
            'before' => ReservationRevisions::stay(
                $adjustment->before_check_in, $adjustment->before_check_out, $adjustment->before_guests,
                $adjustment->before_total, $adjustment->before_nightly_rate, $currency,
            ),
            'proposed' => ReservationRevisions::stay(
                $adjustment->proposed_check_in, $adjustment->proposed_check_out, $adjustment->proposed_guests,
                $adjustment->proposed_total, $adjustment->proposed_nightly_rate, $currency,
            ),
            'difference' => ReservationRevisions::money($adjustment->proposed_total - $adjustment->before_total, $currency),
            'extras' => ReservationRevisions::money($adjustment->extras, $currency),
            'price_basis' => $adjustment->price_basis,
            'formula' => $adjustment->metadata['formula'] ?? null,
            'note' => $adjustment->note,
            'created_by' => $adjustment->createdBy?->fullName(),
            'notified_at' => $adjustment->notified_at?->toIso8601String(),
            'notified_by' => $adjustment->notifiedBy?->fullName(),
            'message_id' => $adjustment->message_id,
            'conversation_id' => $adjustment->conversation_id,
            'resolved_at' => $adjustment->resolved_at?->toIso8601String(),
            'resolved_by' => $adjustment->resolvedBy?->fullName(),
            'applied_by_revision' => $adjustment->metadata['applied_by_revision'] ?? null,
            'last_error' => $adjustment->last_error,
            'courtesy_message' => $adjustment->reservation === null ? null : $service->courtesyMessage($adjustment),
            'copy_text' => $service->copyText($adjustment),
            'created_at' => $adjustment->created_at?->toIso8601String(),
        ];
    }
}
