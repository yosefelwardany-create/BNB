<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Channels\Services\AlterationRequests;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Reservations\Services\ReservationRevisions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A guest's own request to change their booking, as Channex relayed it.
 *
 * @mixin ReservationAlterationRequest
 */
class ReservationAlterationRequestResource extends JsonResource
{
    private const LABELS = [
        ReservationAlterationRequest::PENDING => 'Waiting for an answer',
        ReservationAlterationRequest::ACCEPTED => 'Accepted',
        ReservationAlterationRequest::DECLINED => 'Declined',
        ReservationAlterationRequest::CANCELLED => 'Closed',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ReservationAlterationRequest $alteration */
        $alteration = $this->resource;
        $currency = $alteration->currency ?? 'XXX';
        $cannot = app(AlterationRequests::class)->cannotResolve($alteration);

        return [
            'id' => $alteration->getKey(),
            'reservation_id' => $alteration->reservation_id,
            'conversation_id' => $alteration->conversation_id,
            'status' => $alteration->status,
            'status_label' => self::LABELS[$alteration->status] ?? $alteration->status,
            'is_pending' => $alteration->isPending(),
            'is_history' => (bool) $alteration->is_history,
            'received_at' => $alteration->received_at?->toIso8601String(),
            'current' => ReservationRevisions::stay(
                $alteration->current_check_in, $alteration->current_check_out, $alteration->current_guests,
                $alteration->current_total, null, $currency,
            ),
            'requested' => ReservationRevisions::stay(
                $alteration->requested_check_in, $alteration->requested_check_out, $alteration->requested_guests,
                $alteration->requested_total, $alteration->requested_nightly_rate, $currency,
            ),
            'difference' => $alteration->requested_total !== null && $alteration->current_total !== null
                ? ReservationRevisions::money($alteration->requested_total - $alteration->current_total, $currency)
                : null,
            'can_resolve' => $cannot === null,
            'cannot_resolve_reason' => $alteration->isPending() ? $cannot : null,
            'resolved_at' => $alteration->resolved_at?->toIso8601String(),
            'resolved_by' => $alteration->resolvedBy?->fullName(),
            'resolution_source' => $alteration->resolution_source,
            'last_error' => $alteration->last_error,
        ];
    }
}
