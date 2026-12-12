<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Channels\Support\GoLive;
use App\Domain\Guests\Support\GuestName;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\AttentionQueue;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Reservations\Services\BookedRate;
use App\Domain\Reservations\Services\CancellationStanding;
use App\Domain\Reservations\Services\ReservationRevisions;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Support\Money\Money;

/**
 * Who the guest is and where their stay stands, for the sidebar beside a
 * thread: the guest and the team's notes on them, the room and the dates on
 * the property's clock, the nights, what the booking is worth and pays out,
 * any change request waiting, where the arrival details stand, and why the
 * thread needs attention, if it does.
 *
 * Read for whoever may read the thread. Money and change requests need the
 * permission to see bookings, and the notes the permission to see guests,
 * as they do everywhere else. Never a door code: only whether it went.
 *
 * A fixed number of queries, whatever the thread or the booking holds.
 */
final class GuestContext
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly CancellationStanding $times,
        private readonly BookedRate $rates,
        private readonly ArrivalDetails $arrival,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function describe(Conversation $conversation, User $user): array
    {
        $conversation->loadMissing(['guest', 'property', 'listing', 'reservation.unit']);
        $reservation = $conversation->reservation;

        if ($reservation !== null) {
            $this->shareRelations($conversation, $reservation);
        }

        $seesBookings = $this->access->allows($user, 'reservations.view');

        return [
            'conversation_id' => $conversation->getKey(),
            'guest' => $this->guest($conversation, $user),
            'stay' => $reservation === null ? null : $this->stay($conversation, $reservation),
            'money' => $reservation === null || ! $seesBookings ? null : $this->money($reservation),
            'change_requests' => $reservation === null || ! $seesBookings ? null : $this->changeRequests($reservation),
            'arrival' => $conversation->participant_type === 'guest' ? $this->arrival->status($reservation) : null,
            'attention' => $this->attention($conversation),
            'can' => [
                'view_bookings' => $seesBookings,
                'view_guest' => $this->access->allows($user, 'guests.view'),
                'edit_notes' => $this->access->allows($user, 'guests.update'),
            ],
        ];
    }

    /**
     * The booking's property and listing are nearly always the thread's own:
     * reuse those rather than read them again.
     */
    private function shareRelations(Conversation $conversation, Reservation $reservation): void
    {
        $property = $conversation->property;
        $listing = $conversation->listing;

        if ($property !== null && $reservation->property_id === $property->getKey()) {
            $reservation->setRelation('property', $property);
        }

        if ($listing !== null && $reservation->listing_id === $listing->getKey()) {
            $reservation->setRelation('listing', $listing);

            if ($property !== null && $listing->property_id === $property->getKey()) {
                $listing->setRelation('property', $property);
            }
        }

        $reservation->loadMissing(['property', 'listing']);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function guest(Conversation $conversation, User $user): ?array
    {
        $guest = $conversation->guest;

        if ($guest === null) {
            return null;
        }

        $name = GuestName::isPlaceholder($guest->display_name) ? $conversation->displayTitle() : trim((string) $guest->display_name);
        $words = preg_split('/\s+/u', trim($name)) ?: [];
        $initials = mb_strtoupper(implode('', array_map(
            fn (string $word): string => mb_substr($word, 0, 1),
            array_slice(array_values(array_filter($words, fn (string $word): bool => $word !== '')), 0, 2),
        )));
        $mayRead = $this->access->allows($user, 'guests.view');

        return [
            'id' => $guest->getKey(),
            'name' => $name,
            'first_name' => $guest->first_name,
            'initials' => $initials !== '' ? $initials : '?',
            'language' => $guest->language,
            'country_code' => $guest->country_code,
            // The team's own notes on the guest, never shown to the guest.
            'notes' => $mayRead ? $guest->notes : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stay(Conversation $conversation, Reservation $reservation): array
    {
        $property = $reservation->property ?? $conversation->property;
        $zone = $property?->timezone ?? 'UTC';
        $checkIn = $this->times->checkInAt($reservation, $zone);
        $checkOut = $this->times->checkOutAt($reservation, $zone);
        $listing = $reservation->listing ?? $conversation->listing;
        $channel = $reservation->bookingChannel();

        return [
            'reservation_id' => $reservation->getKey(),
            'status' => $reservation->status->value,
            'status_label' => $reservation->status->label(),
            'property' => $property === null ? null : ['id' => $property->getKey(), 'name' => $property->displayName()],
            'listing' => $listing === null ? null : ['id' => $listing->getKey(), 'name' => $listing->displayTitle()],
            'unit' => $reservation->unit === null ? null : ['id' => $reservation->unit->getKey(), 'name' => $reservation->unit->name],
            'timezone' => $zone,
            'check_in' => [
                'date' => $reservation->check_in_date->toDateString(),
                'time' => $checkIn->format('H:i'),
                'at' => $checkIn->toIso8601String(),
            ],
            'check_out' => [
                'date' => $reservation->check_out_date->toDateString(),
                'time' => $checkOut->format('H:i'),
                'at' => $checkOut->toIso8601String(),
            ],
            'nights' => (int) $reservation->nights,
            'guests' => $reservation->guestCounts(),
            'channel' => $channel,
            'channel_label' => ConversationStay::channelLabel($channel),
            'confirmation_code' => $reservation->external_confirmation_code ?? $reservation->external_reservation_id ?? $reservation->confirmation_code,
            'internal_code' => $reservation->confirmation_code,
        ];
    }

    /**
     * The booking's total and what the channel pays out, each in the
     * booking's own currency (never converted), with where the payout figure
     * came from. Null amounts where none is known.
     *
     * @return array<string, mixed>
     */
    private function money(Reservation $reservation): array
    {
        $rate = $this->rates->for($reservation);
        $currency = $rate['currency'];
        $known = $currency !== 'XXX';

        return [
            'currency' => $known ? $currency : null,
            'total' => $known && $rate['total'] > 0 ? Money::of($rate['total'], $currency)->jsonSerialize() : null,
            'payout' => $known && $rate['payout'] !== null ? Money::of($rate['payout'], $currency)->jsonSerialize() : null,
            'payout_basis' => $rate['payout_basis'],
            'balance_due' => $known && $reservation->source !== 'hostex' && (int) $reservation->balance_due > 0
                ? $reservation->balanceDue()->jsonSerialize()
                : null,
        ];
    }

    /**
     * The guest's change requests waiting for an answer: how many, and the
     * latest as it compares with the booking.
     *
     * @return array<string, mixed>
     */
    private function changeRequests(Reservation $reservation): array
    {
        $pending = ReservationAlterationRequest::query()
            ->where('reservation_id', $reservation->getKey())
            ->where('status', ReservationAlterationRequest::PENDING)
            ->where('is_history', false)
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        $latest = $pending->first();
        $currency = $latest?->currency ?? 'XXX';

        return [
            'pending' => $pending->count(),
            'latest' => $latest === null ? null : [
                'id' => $latest->getKey(),
                'received_at' => $latest->received_at?->toIso8601String(),
                'current' => ReservationRevisions::stay(
                    $latest->current_check_in, $latest->current_check_out, $latest->current_guests,
                    $latest->current_total, null, $currency,
                ),
                'requested' => ReservationRevisions::stay(
                    $latest->requested_check_in, $latest->requested_check_out, $latest->requested_guests,
                    $latest->requested_total, $latest->requested_nightly_rate, $currency,
                ),
            ],
        ];
    }

    /**
     * Why this thread is in the "Needs attention" queue, by the queue's own
     * rules, in one query: nothing for a thread filed away.
     *
     * @return list<array<string, mixed>>
     */
    private function attention(Conversation $conversation): array
    {
        $row = (new AttentionQueue(GoLive::at()))
            ->withReasons(Conversation::query()->whereKey($conversation->getKey())->inbox())
            ->first();

        return $row === null ? [] : (AttentionQueue::reasonsOf($row) ?? []);
    }
}
