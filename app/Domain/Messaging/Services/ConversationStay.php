<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Availability\DataObjects\AvailabilityRequest;
use App\Domain\Availability\Services\AvailabilityEngine;
use App\Domain\Listings\Models\Listing;
use App\Domain\Listings\Services\AirbnbBookingLinks;
use App\Domain\Listings\Support\AirbnbBookingLink;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Properties\Enums\ListingStatus;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\CancellationStanding;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What the inbox shows about a conversation's stay, beside the thread: the
 * listing it is about and its Airbnb booking link, the booking's details on
 * the property's clock, where it stands against its cancellation policy,
 * the dates and guests the other tools start from, and whether the listing
 * the guest asked about is free for their dates.
 *
 * Read when a thread is opened, once; it changes nothing.
 */
final class ConversationStay
{
    public function __construct(
        private readonly AirbnbBookingLinks $links,
        private readonly CancellationStanding $cancellation,
        private readonly AvailabilityEngine $availability,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function describe(Conversation $conversation, User $user): array
    {
        $conversation->loadMissing(['property', 'reservation.property', 'reservation.listing']);
        $reservation = $conversation->reservation;
        $listing = $this->listingFor($conversation);
        $stay = $this->defaults($conversation);

        return [
            'conversation_id' => $conversation->getKey(),
            'listing' => $listing === null ? null : [
                'id' => $listing->getKey(),
                'name' => $listing->name,
                'title' => $listing->displayTitle(),
                'property_id' => $listing->property_id,
                'property_name' => $listing->property?->name,
            ],
            'booking_link' => $listing === null ? null : $this->bookingLink($listing, $stay, $user),
            'stay' => $stay,
            'reservation' => $reservation === null ? null : $this->reservation($reservation),
            'cancellation' => $reservation === null ? null : $this->cancellation->evaluate($reservation),
            'requested' => $this->requested($conversation, $listing),
        ];
    }

    /**
     * The listing the conversation is about: its own, its booking's, or the
     * property's only live listing. Null when it cannot be told, which is a
     * property with several rooms and none chosen yet.
     */
    public function listingFor(Conversation $conversation): ?Listing
    {
        $conversation->loadMissing(['listing.property', 'reservation.listing.property']);

        if ($conversation->listing !== null) {
            return $conversation->listing;
        }

        if ($conversation->reservation?->listing !== null) {
            return $conversation->reservation->listing;
        }

        $propertyId = $conversation->property_id ?? $conversation->reservation?->property_id;

        if ($propertyId === null) {
            return null;
        }

        $live = Listing::query()
            ->with('property')
            ->where('property_id', $propertyId)
            ->where('status', '!=', ListingStatus::Archived->value)
            ->limit(2)
            ->get();

        return $live->count() === 1 ? $live->first() : null;
    }

    /**
     * The dates and guests the tools start from: the booking's or the
     * inquiry's. Null when the conversation has neither.
     *
     * @return array{check_in: string, check_out: string, nights: int, guests: int, adults: int}|null
     */
    public function defaults(Conversation $conversation): ?array
    {
        $conversation->loadMissing('reservation');
        $reservation = $conversation->reservation;

        if ($reservation === null || $reservation->check_in_date === null || $reservation->check_out_date === null) {
            return null;
        }

        $counts = $reservation->guestCounts();
        $adults = max(1, (int) ($counts['adults'] ?? $reservation->adults ?? 1));
        $guests = max($adults, (int) ($counts['total'] ?? $reservation->totalGuests()));

        return [
            'check_in' => $reservation->check_in_date->toDateString(),
            'check_out' => $reservation->check_out_date->toDateString(),
            'nights' => (int) $reservation->check_in_date->startOfDay()->diffInDays($reservation->check_out_date->startOfDay()),
            'guests' => $guests,
            'adults' => $adults,
        ];
    }

    /**
     * Whether the listing the guest asked about can be booked for their
     * dates. Asked only of a stay still being decided (an inquiry, a
     * pre-approval, a quote or a request to book) that has not started.
     *
     * @return array{checked: bool, available: ?bool, reasons: list<string>, listing_id: ?string}
     */
    public function requested(Conversation $conversation, ?Listing $listing): array
    {
        $reservation = $conversation->reservation;
        $none = ['checked' => false, 'available' => null, 'reasons' => [], 'listing_id' => $listing?->getKey()];

        if ($reservation === null || ! $this->isUndecided($reservation)) {
            return $none;
        }

        $property = $listing?->property ?? $reservation->property;

        if ($property === null || $reservation->check_out_date->toDateString() <= $property->localNow()->toDateString()) {
            return $none;
        }

        $guests = $this->defaults($conversation)['guests'] ?? null;

        return ['checked' => true, 'listing_id' => $listing?->getKey()] + $this->check(
            $listing,
            $property,
            CarbonImmutable::parse($reservation->check_in_date->toDateString()),
            CarbonImmutable::parse($reservation->check_out_date->toDateString()),
            $guests,
            (string) $reservation->getKey(),
        );
    }

    /**
     * The availability engine's answer for one listing (or a property with
     * no room chosen), with its reasons.
     *
     * @return array{available: ?bool, reasons: list<string>}
     */
    public function check(
        ?Listing $listing,
        Property $property,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
        ?int $guests,
        ?string $ignoreReservationId = null,
    ): array {
        try {
            $result = $this->availability->check(new AvailabilityRequest(
                property: $property,
                checkIn: $checkIn,
                checkOut: $checkOut,
                listing: $listing,
                guests: $guests,
                ignoreReservationId: $ignoreReservationId,
            ));
        } catch (Throwable $exception) {
            Log::warning('A conversation’s requested stay could not be checked.', [
                'property_id' => $property->getKey(),
                'exception_type' => $exception::class,
            ]);

            return ['available' => null, 'reasons' => []];
        }

        return ['available' => $result->isAvailable, 'reasons' => array_values($result->reasons)];
    }

    /**
     * The listing's link, the same link with the guest's dates where Airbnb
     * takes them, and whether this person may change it.
     *
     * @param  array<string, mixed>|null  $stay
     * @return array<string, mixed>
     */
    public function bookingLink(Listing $listing, ?array $stay, User $user): array
    {
        $link = $this->links->forListing($listing);
        $withDates = $link['url'] === null || $stay === null ? null : AirbnbBookingLink::withStay(
            $link['url'],
            CarbonImmutable::parse($stay['check_in']),
            CarbonImmutable::parse($stay['check_out']),
            $stay['adults'] ?? null,
        );

        return $link + [
            'with_dates_url' => $withDates !== $link['url'] ? $withDates : null,
            'can_edit' => $listing->property !== null && Gate::forUser($user)->allows('update', $listing->property),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reservation(Reservation $reservation): array
    {
        $zone = $reservation->property?->timezone ?? 'UTC';
        $checkIn = $this->cancellation->checkInAt($reservation, $zone);
        $checkOut = $this->cancellation->checkOutAt($reservation, $zone);
        $channel = $reservation->bookingChannel();

        return [
            'id' => $reservation->getKey(),
            'status' => $reservation->status->value,
            'status_label' => $reservation->status->label(),
            'is_enquiry' => $reservation->status->isEnquiry(),
            'channel' => $channel,
            'channel_label' => self::channelLabel($channel),
            'confirmation_code' => $reservation->external_confirmation_code ?? $reservation->external_reservation_id ?? $reservation->confirmation_code,
            'reference_label' => $reservation->external_confirmation_code !== null
                ? ($channel === 'airbnb' ? 'Airbnb confirmation code' : 'Channel confirmation code')
                : ($reservation->external_reservation_id !== null ? 'Channel reference' : 'Confirmation code'),
            'internal_code' => $reservation->confirmation_code,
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
            'booked_at' => ($reservation->booked_at ?? $reservation->created_at)?->toIso8601String(),
        ];
    }

    private function isUndecided(Reservation $reservation): bool
    {
        return $reservation->status->isEnquiry() || $reservation->status === ReservationStatus::Tentative;
    }

    public static function channelLabel(string $channel): string
    {
        return match ($channel) {
            'website' => 'Booking website',
            'direct' => 'Direct',
            'airbnb' => 'Airbnb',
            'booking.com' => 'Booking.com',
            'vrbo' => 'Vrbo',
            'expedia' => 'Expedia',
            'agoda' => 'Agoda',
            'channel_manager' => 'Channel manager',
            default => ucfirst(str_replace('_', ' ', $channel)),
        };
    }
}
