<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Listeners;

use App\Domain\Pricing\Jobs\RecomputeAutomaticPricing;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\AutomaticPricing;
use App\Domain\Reservations\Events\ReservationCancelled;
use App\Domain\Reservations\Events\ReservationConfirmed;
use App\Domain\Reservations\Events\ReservationCreated;
use App\Domain\Reservations\Events\ReservationModified;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A booking or a cancellation recomputes the property's automatic prices.
 *
 * It is what makes last-minute decay stop at a night the moment it is
 * booked, and start again on nights a cancellation gives back. Only for a
 * property whose mode is Automatic: for every other property this is one
 * indexed read and nothing else.
 *
 * Never fails the booking. Pricing bookkeeping happens after the guest's
 * reservation has been saved, and the midnight recompute is the net under
 * anything this misses.
 */
class RecomputePricingAfterBooking
{
    public function handleCreated(ReservationCreated $event): void
    {
        // An inquiry holds no inventory, so no night became booked.
        if (! $event->reservation->blocksInventory()) {
            return;
        }

        $this->recompute($event->reservation);
    }

    public function handleConfirmed(ReservationConfirmed $event): void
    {
        $this->recompute($event->reservation);
    }

    public function handleModified(ReservationModified $event): void
    {
        $payload = $event->payload();

        if (! ($payload['dates_changed'] ?? false) && ! ($payload['unit_changed'] ?? false)) {
            return;
        }

        $this->recompute($event->reservation);
    }

    public function handleCancelled(ReservationCancelled $event): void
    {
        $this->recompute($event->reservation);
    }

    private function recompute(Reservation $reservation): void
    {
        try {
            if ($reservation->property_id === null) {
                return;
            }

            $automatic = PropertyPricing::query()
                ->forOrganization($reservation->organization_id)
                ->where('property_id', $reservation->property_id)
                ->where('mode', PropertyPricing::MODE_AUTOMATIC)
                ->exists();

            if (! $automatic) {
                return;
            }

            RecomputeAutomaticPricing::dispatch(
                (string) $reservation->organization_id,
                (string) $reservation->property_id,
                AutomaticPricing::TRIGGER_BOOKING,
            )->afterCommit();
        } catch (Throwable $exception) {
            Log::error('Could not queue an automatic pricing recompute after a booking.', [
                'reservation_id' => $reservation->getKey(),
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
