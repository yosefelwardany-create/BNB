<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Availability\DataObjects\AvailabilityRequest;
use App\Domain\Availability\DataObjects\DayAvailability;
use App\Domain\Availability\Services\AvailabilityEngine;
use App\Domain\Availability\Services\StayRestrictionChecker;
use App\Domain\Channels\Support\GoLive;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\UpsellOfferText;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\PricingEngine;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\CancellationStanding;
use App\Domain\Upsells\Models\UpsellProduct;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Small, honest offers for a guest's own stay, worked out from the calendar:
 *
 *  - An extra night, when one or two nights right before arrival or right
 *    after departure are free and then something else is booked or blocked
 *    (a gap nobody else is likely to fill). Three or more free nights is an
 *    open calendar, not a gap, and is left to sell on its own. Today's night
 *    is the earliest that can be offered; a night already gone bounds a gap
 *    the way a booking does.
 *  - A late checkout, when nobody arrives on the departure day.
 *  - An early check-in, when nobody leaves on the arrival day.
 *
 * "Free" is the availability engine's answer for the listing (bookings,
 * blocks, blocked days, the imported calendar) and, where the property sells
 * rooms or units separately, for the guest's own unit. The longer stay must
 * also pass the listing's stay rules (minimum and maximum nights, arrival
 * and departure days), so nothing offered breaks them.
 *
 * An extra night is priced by the pricing engine (which applies the minimum
 * nightly price), less the property's gap-night discount (10% unless the
 * property says otherwise), and never below that minimum. A late checkout or
 * early check-in takes the price of the property's matching extra when there
 * is one; otherwise the offer leaves the price for a person to fill in, and
 * says so.
 *
 * Nothing is sent and nothing is booked: each offer is text for the
 * composer. When the guest says yes, a person changes the booking.
 *
 * Only for a confirmed stay that has not ended, on a guest thread that is
 * not history.
 */
final class StayUpsells
{
    /** Free nights beyond which the calendar is open rather than a gap. */
    public const MAX_GAP = 2;

    /** The gap-night discount when the property has not set one. */
    public const DEFAULT_DISCOUNT = 10;

    /** The highest discount a property may set. */
    public const MAX_DISCOUNT = 50;

    public const SETTING = 'upsells.gap_night_discount_percent';

    public function __construct(
        private readonly AvailabilityEngine $availability,
        private readonly StayRestrictionChecker $restrictions,
        private readonly PricingEngine $pricing,
        private readonly CancellationStanding $times,
    ) {}

    public static function discountFor(?Property $property): int
    {
        $value = $property?->setting(self::SETTING);

        return is_numeric($value) ? max(0, min(self::MAX_DISCOUNT, (int) $value)) : self::DEFAULT_DISCOUNT;
    }

    /**
     * @return array<string, mixed>
     */
    public function find(Conversation $conversation, string $language): array
    {
        $language = UpsellOfferText::supports($language) ? $language : 'en';
        $conversation->loadMissing(['reservation.property', 'reservation.listing.property', 'reservation.unit', 'reservation.guest', 'guest']);
        $reservation = $conversation->reservation;
        $property = $reservation?->property;
        $listing = $reservation?->listing;

        $none = fn (string $why): array => [
            'reservation_id' => $reservation?->getKey(),
            'language' => $language,
            'discount_percent' => self::discountFor($property),
            'offers' => [],
            'none_because' => $why,
        ];

        if ($conversation->participant_type !== 'guest' || $this->isHistory($conversation)) {
            return $none('history');
        }

        if ($reservation === null || $property === null || $listing === null) {
            return $none('no_booking');
        }

        if (! in_array($reservation->status, [ReservationStatus::Confirmed, ReservationStatus::CheckedIn], true)) {
            return $none('not_confirmed');
        }

        $zone = $property->timezone ?: 'UTC';
        $today = CarbonImmutable::now($zone)->startOfDay();
        $arrival = CarbonImmutable::parse($reservation->check_in_date->toDateString(), $zone);
        $departure = CarbonImmutable::parse($reservation->check_out_date->toDateString(), $zone);

        if ($departure->lessThan($today)) {
            return $none('ended');
        }

        $discount = self::discountFor($property);
        $before = $this->calendar($listing, $arrival->subDays(self::MAX_GAP + 1), $arrival);
        $after = $this->calendar($listing, $departure, $departure->addDays(self::MAX_GAP + 1));
        $name = $this->firstName($conversation, $reservation);
        $offers = [];

        // An extra night after the stay first: the guest is already there.
        $gapAfter = $this->gap(array_values($after), $reservation, $property, $today);
        if ($gapAfter !== null) {
            $offers[] = $this->extraNight($reservation, $listing, $property, 'after', $gapAfter, $discount, $language, $name);
        }

        $gapBefore = $this->gap(array_reverse(array_values($before)), $reservation, $property, $today);
        if ($gapBefore !== null && $arrival->greaterThan($today)) {
            $offers[] = $this->extraNight($reservation, $listing, $property, 'before', array_reverse($gapBefore), $discount, $language, $name);
        }

        // Late checkout: nobody arrives on the departure day.
        $departureNight = $after[$departure->toDateString()] ?? null;
        if ($departureNight !== null && $this->times->checkOutAt($reservation, $zone)->isFuture()
            && $this->free($departureNight, $reservation, $property)) {
            $offers[] = $this->timeOffer('late_checkout', $reservation, $property, $departure, $language, $name);
        }

        // Early check-in: nobody leaves on the arrival day, and it is still ahead.
        $nightBefore = $before[$arrival->subDay()->toDateString()] ?? null;
        if ($nightBefore !== null && $arrival->greaterThanOrEqualTo($today) && $this->times->checkInAt($reservation, $zone)->isFuture()
            && $this->free($nightBefore, $reservation, $property)) {
            $offers[] = $this->timeOffer('early_check_in', $reservation, $property, $arrival, $language, $name);
        }

        $offers = array_values(array_filter($offers));

        return [
            'reservation_id' => $reservation->getKey(),
            'language' => $language,
            'discount_percent' => $discount,
            'offers' => $offers,
            'none_because' => $offers === [] ? 'nothing_free' : null,
        ];
    }

    /**
     * A thread from before go-live is history: nothing is suggested on it.
     */
    private function isHistory(Conversation $conversation): bool
    {
        $last = $conversation->last_message_at ?? $conversation->created_at;

        return $last === null || $last->lessThan(GoLive::at());
    }

    /**
     * The listing's nights from `$from` to `$to` (exclusive), by date.
     *
     * @return array<string, DayAvailability>
     */
    private function calendar(Listing $listing, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = [];

        foreach ($this->availability->calendar($listing, $from->startOfDay(), $to->startOfDay()) as $day) {
            $days[$day->date] = $day;
        }

        return $days;
    }

    /**
     * The free nights next to the stay, nearest first, when there are one or
     * two of them and then something else (a booking, a block, a night
     * already gone). Null for no free night or an open calendar.
     *
     * @param  list<DayAvailability>  $nights  nearest the stay first
     * @return list<string>|null
     */
    private function gap(array $nights, Reservation $reservation, Property $property, CarbonImmutable $today): ?array
    {
        $free = [];

        foreach ($nights as $night) {
            if ($night->date < $today->toDateString() || ! $this->free($night, $reservation, $property)) {
                break;
            }

            $free[] = $night->date;
        }

        $count = count($free);

        return $count >= 1 && $count <= self::MAX_GAP ? $free : null;
    }

    /**
     * Free on the listing's calendar and, where the property sells units
     * separately, for the guest's own unit.
     */
    private function free(DayAvailability $night, Reservation $reservation, Property $property): bool
    {
        if (! $night->isAvailable || $night->isManuallyBlocked) {
            return false;
        }

        if ($reservation->unit === null || ! $property->tracksAvailabilityPerUnit()) {
            return true;
        }

        $date = CarbonImmutable::parse($night->date);

        return $this->availability->check(new AvailabilityRequest(
            property: $property,
            checkIn: $date,
            checkOut: $date->addDay(),
            listing: $reservation->listing,
            unit: $reservation->unit,
            ignoreReservationId: $reservation->getKey(),
            ignoreRestrictions: true,
            ignorePropertyStatus: true,
        ))->isAvailable;
    }

    /**
     * An extra night (or two) next to the stay, priced, or null when the
     * longer stay would break the listing's rules or cannot be priced.
     *
     * @param  list<string>  $dates  in date order
     * @return array<string, mixed>|null
     */
    private function extraNight(
        Reservation $reservation,
        Listing $listing,
        Property $property,
        string $side,
        array $dates,
        int $discount,
        string $language,
        ?string $name,
    ): ?array {
        $checkIn = CarbonImmutable::parse($reservation->check_in_date->toDateString());
        $checkOut = CarbonImmutable::parse($reservation->check_out_date->toDateString());

        // The whole gap if the longer stay keeps the rules, else the one
        // night next to the stay.
        $candidates = count($dates) > 1 ? [$dates, $side === 'before' ? [end($dates)] : [$dates[0]]] : [$dates];
        $chosen = null;

        foreach ($candidates as $candidate) {
            $first = CarbonImmutable::parse($candidate[0]);
            $last = CarbonImmutable::parse(end($candidate))->addDay();
            $newIn = $side === 'before' ? $first : $checkIn;
            $newOut = $side === 'after' ? $last : $checkOut;

            if ($this->restrictions->check($listing, $newIn, $newOut, forSale: false) === []) {
                $chosen = [$candidate, $first, $last, $newIn, $newOut];
                break;
            }
        }

        if ($chosen === null) {
            return null;
        }

        [$nights, $first, $last, $newIn, $newOut] = $chosen;

        try {
            $rates = $this->pricing->rateCalendar($listing, $first, $last);
        } catch (Throwable $exception) {
            Log::warning('An extra night could not be priced.', [
                'listing_id' => $listing->getKey(),
                'exception_type' => $exception::class,
            ]);

            return null;
        }

        $currency = (string) $listing->currency;
        $floor = PropertyPricing::forListing($listing)?->floorIn($currency);
        $usual = Money::zero($currency);
        $offered = Money::zero($currency);
        $floorHeld = false;
        $perNight = [];

        foreach ($nights as $date) {
            $rate = $rates[$date] ?? null;

            if (! $rate instanceof Money || ! $rate->isPositive()) {
                return null;
            }

            [$price, $held] = $this->discounted($rate, $discount, $floor);
            $floorHeld = $floorHeld || $held;
            $usual = $usual->add($rate);
            $offered = $offered->add($price);
            $perNight[] = ['date' => $date, 'usual' => $rate->jsonSerialize(), 'offered' => $price->jsonSerialize()];
        }

        $applied = $usual->minorUnits > 0 ? (int) round(100 * ($usual->minorUnits - $offered->minorUnits) / $usual->minorUnits) : 0;

        return [
            'kind' => 'extra_night',
            'side' => $side,
            'dates' => $nights,
            'nights' => count($nights),
            'new_check_in' => $newIn->toDateString(),
            'new_check_out' => $newOut->toDateString(),
            'per_night' => $perNight,
            'usual' => $usual->jsonSerialize(),
            'price' => $offered->jsonSerialize(),
            'discount_percent' => $discount,
            'discount_applied_percent' => max(0, $applied),
            'floor_held' => $floorHeld,
            'needs_price' => false,
            'text' => UpsellOfferText::extraNight($language, $name, $side, array_map(
                fn (string $date): CarbonImmutable => CarbonImmutable::parse($date),
                $nights,
            ), $offered, $applied > 0 ? $applied : null),
            'price_note' => 'The nightly rate from Habitat’s pricing, before any taxes, with the gap-night discount; never below the property’s minimum nightly price.',
        ];
    }

    /**
     * The discounted night and whether the minimum nightly price held it up.
     * A night already at or below the minimum (a manual price) is not
     * discounted further.
     *
     * @return array{0: Money, 1: bool}
     */
    private function discounted(Money $rate, int $discount, ?Money $floor): array
    {
        if ($discount <= 0) {
            return [$rate, false];
        }

        if ($floor !== null && ! $rate->greaterThan($floor)) {
            return [$rate, true];
        }

        $price = Money::of((int) round($rate->minorUnits * (100 - $discount) / 100), $rate->currency);

        if ($floor !== null && $price->lessThan($floor)) {
            return [$floor, true];
        }

        return [$price, false];
    }

    /**
     * A late checkout or an early check-in, at the price of the property's
     * matching extra when there is one.
     *
     * @return array<string, mixed>
     */
    private function timeOffer(string $kind, Reservation $reservation, Property $property, CarbonImmutable $day, string $language, ?string $name): array
    {
        $product = $this->product($kind, $property);
        $price = $product?->priceFor(1, (int) $reservation->nights, $reservation->totalGuests());
        $price = $price !== null && $price->isPositive() ? $price : null;
        $usualTime = $kind === 'late_checkout'
            ? $this->times->time($reservation, 'check_out_time', '11:00')
            : $this->times->time($reservation, 'check_in_time', '15:00');

        return [
            'kind' => $kind,
            'date' => $day->toDateString(),
            'usual_time' => $usualTime,
            'price' => $price?->jsonSerialize(),
            'product' => $product === null ? null : ['id' => $product->getKey(), 'name' => $product->name],
            'needs_price' => $price === null,
            'text' => UpsellOfferText::time($language, $name, $kind, $day, $usualTime, $price),
            'price_note' => $price === null
                ? sprintf('No %s extra is set up for this property, so the offer leaves the price for you to fill in.', $kind === 'late_checkout' ? 'late-checkout' : 'early check-in')
                : sprintf('The price of the property’s “%s” extra.', $product?->name),
        ];
    }

    /**
     * The property's active extra for a late checkout or an early check-in:
     * by its kind, else by its code or name.
     */
    private function product(string $kind, Property $property): ?UpsellProduct
    {
        $kinds = $kind === 'late_checkout' ? ['late_checkout', 'late_check_out'] : ['early_check_in', 'early_checkin'];
        $pattern = $kind === 'late_checkout' ? '%late%check%out%' : '%early%check%in%';

        return UpsellProduct::query()
            ->forOrganization($property->organization_id)
            ->active()
            ->forProperty((string) $property->getKey())
            ->where(function (Builder $query) use ($kinds, $pattern): void {
                $query->whereIn('kind', $kinds)
                    ->orWhere('code', 'ilike', $pattern)
                    ->orWhere('name', 'ilike', $pattern);
            })
            ->orderByRaw('CASE WHEN kind IN (?, ?) THEN 0 ELSE 1 END', $kinds)
            ->orderBy('position')
            ->orderBy('id')
            ->first();
    }

    private function firstName(Conversation $conversation, Reservation $reservation): ?string
    {
        $guest = $conversation->guest ?? $reservation->guest;
        $first = trim((string) ($guest?->first_name ?? ''));

        return $first === '' ? null : $first;
    }
}
