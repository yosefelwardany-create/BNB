<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Channels\Services\AlterationRequests;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Reservations\Services\ChangeRequests;
use App\Domain\Reservations\Services\ChangeRequestSummary;
use App\Domain\Reservations\Services\ReservationRevisions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A request to change a booking: the guest's own, as Channex relayed it, or
 * one staff logged from a thread.
 *
 * Carries everything a card needs to decide on it without another call: the
 * summary worked out on the server ({@see ChangeRequestSummary}), who can
 * decide it and how ({@see ChangeRequests::route()}), what it runs into now
 * (while it waits), and how it ended.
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
        ReservationAlterationRequest::HANDLED => 'Handled on the channel',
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
        $changes = app(ChangeRequests::class);
        $reservation = $alteration->reservation;
        $reservation?->loadMissing('property');
        $route = $changes->route($alteration);

        return [
            'id' => $alteration->getKey(),
            'reservation_id' => $alteration->reservation_id,
            'conversation_id' => $alteration->conversation_id,
            'origin' => $alteration->origin,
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
            // Answerable through Channex's resolve; kept for older screens.
            'can_resolve' => $cannot === null && ! $alteration->is_history,
            'cannot_resolve_reason' => $alteration->isPending() ? ($route['unsupported'] ?? $cannot) : null,
            'summary' => ChangeRequestSummary::for($alteration, $reservation),
            'decision' => $route,
            // What the change runs into now; read only while it waits.
            'conflicts' => $alteration->isPending() && ! $alteration->is_history && $reservation !== null
                ? $changes->preview($alteration, $reservation)
                : null,
            'outcome' => $this->outcome($alteration),
            'created_by' => $alteration->createdBy?->fullName(),
            'resolved_at' => $alteration->resolved_at?->toIso8601String(),
            'resolved_by' => $alteration->resolvedBy?->fullName(),
            'resolution_source' => $alteration->resolution_source,
            'applied_at' => $alteration->applied_at?->toIso8601String(),
            'channel_answer' => $alteration->channel_answer,
            'last_error' => $alteration->last_error,
        ];
    }

    /**
     * How it ended, in one state and one sentence. Accepted on Airbnb is not
     * applied: it says so until Airbnb's updated booking arrives.
     *
     * @return array{state: string, text: string, turnover: ?array<string, mixed>}
     */
    private function outcome(ReservationAlterationRequest $alteration): array
    {
        $by = $alteration->resolvedBy?->fullName();
        $turnover = is_array($alteration->metadata['turnover'] ?? null) ? $alteration->metadata['turnover'] : null;

        $state = match (true) {
            $alteration->isPending() => 'pending',
            $alteration->status === ReservationAlterationRequest::ACCEPTED && $this->applied($alteration) => 'applied',
            $alteration->status === ReservationAlterationRequest::ACCEPTED => 'waiting_for_channel',
            $alteration->status === ReservationAlterationRequest::DECLINED => 'declined',
            $alteration->status === ReservationAlterationRequest::HANDLED => 'handled',
            default => 'closed',
        };

        $who = $by === null ? '' : ' by '.$by;
        $onChannel = $alteration->resolution_source === ReservationAlterationRequest::RESOLVED_ON_CHANNEL;

        $text = match ($state) {
            'pending' => $alteration->is_history ? 'From before go-live, kept as history.' : 'Waiting for an answer.',
            'applied' => $onChannel
                ? 'Accepted on Airbnb, and the updated booking has arrived.'
                : ($alteration->origin === ReservationAlterationRequest::ORIGIN_CHANNEX
                    ? sprintf('Accepted on Airbnb%s. Airbnb\'s updated booking has arrived: applied.', $who)
                    : sprintf('Accepted%s and applied to the booking.', $who)),
            'waiting_for_channel' => $onChannel
                ? 'Accepted on Airbnb or in Channex — waiting for Airbnb\'s updated booking.'
                : sprintf('Accepted on Airbnb%s — waiting for Airbnb\'s updated booking.', $who),
            'declined' => $onChannel
                ? 'Declined on Airbnb or in Channex.'
                : ($alteration->origin === ReservationAlterationRequest::ORIGIN_CHANNEX && $alteration->channel_answer !== null
                    ? sprintf('Declined on Airbnb%s.', $who)
                    : sprintf('Declined%s. Nothing was changed or sent.', $who)),
            'handled' => sprintf('Marked as handled on the channel%s. Nothing was changed from Habitat.', $who),
            default => 'Closed on Airbnb or in Channex.',
        };

        return ['state' => $state, 'text' => $text, 'turnover' => $turnover];
    }

    /**
     * Applied: written down when the channel's updated booking arrived (or
     * when Habitat changed its own booking), or plainly true now: the booking
     * already has the dates and guests asked for.
     */
    private function applied(ReservationAlterationRequest $alteration): bool
    {
        if ($alteration->applied_at !== null) {
            return true;
        }

        $reservation = $alteration->reservation;

        if ($reservation === null || $alteration->requested_check_in === null || $alteration->requested_check_out === null) {
            return false;
        }

        return $reservation->check_in_date->isSameDay($alteration->requested_check_in)
            && $reservation->check_out_date->isSameDay($alteration->requested_check_out)
            && ($alteration->requested_guests === null || $alteration->requested_guests === $reservation->totalGuests())
            && ChangeRequestSummary::datesMoved($alteration);
    }
}
