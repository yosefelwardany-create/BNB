<?php

declare(strict_types=1);

namespace App\Domain\Operations\Bots;

use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;

/**
 * When a bot's card is due, and why, in the property's own clock.
 *
 * Each deadline carries the rule it came from, so when a booking moves the
 * bot can work the same rule out again from the new dates.
 */
final class BotDeadlines
{
    /** How soon an urgent problem needs somebody. */
    public const URGENT_HOURS = 2;

    /** The evening a staying guest's problem is sorted by. */
    private const EVENING = '20:00';

    /** The time the day before is planned by. */
    private const PLANNING = '18:00';

    /** No deadline is set closer than this, so there is time to act. */
    private const LEAD_MINUTES = 60;

    /** Rules worked out from a booking's dates; the others are fixed when set. */
    private const FROM_BOOKING = ['arrival', 'day_before_arrival', 'arrival_day', 'day_before_departure'];

    /**
     * A problem a guest reported.
     *
     * @return array{at: CarbonImmutable, rule: string, why: string, in_house: bool}
     */
    public function forProblem(Property $property, ?Reservation $reservation, bool $urgent): array
    {
        $now = CarbonImmutable::now();
        $inHouse = $reservation !== null && $this->isStaying($reservation, $now);

        if ($urgent) {
            return [
                'at' => $now->addHours(self::URGENT_HOURS)->startOfMinute(),
                'rule' => 'urgent',
                'why' => 'It sounds urgent, so it needs somebody within two hours.',
                'in_house' => $inHouse,
            ];
        }

        if ($inHouse) {
            $evening = $this->nextLocal($property, self::EVENING, 2);
            $departure = $reservation->departureMoment();

            if ($evening->lessThanOrEqualTo($departure)) {
                return [
                    'at' => $evening,
                    'rule' => 'tonight',
                    'why' => sprintf('The guest is staying until %s, so it should be sorted before their next night.', $this->day($property, $departure)),
                    'in_house' => true,
                ];
            }

            $next = $this->nextArrival($property, $departure);

            return [
                'at' => $this->notBefore($next?->arrivalMoment() ?? $departure->addHours(4)),
                'rule' => 'next_arrival',
                'why' => $next === null
                    ? 'The guest leaves before it could be done, so it is due on the day they leave.'
                    : sprintf('The guest leaves before it could be done, so it is due before the next guest arrives (%s).', $this->moment($property, $next->arrivalMoment())),
                'in_house' => true,
            ];
        }

        if ($reservation !== null && $reservation->status->isCommitted() && $reservation->arrivalMoment()->isFuture()) {
            return [
                'at' => $this->notBefore($reservation->arrivalMoment()),
                'rule' => 'arrival',
                'why' => sprintf('The guest arrives %s, so it must be fixed before then.', $this->moment($property, $reservation->arrivalMoment())),
                'in_house' => false,
            ];
        }

        $next = $this->nextArrival($property, $now);

        if ($next !== null) {
            return [
                'at' => $this->notBefore($next->arrivalMoment()),
                'rule' => 'next_arrival',
                'why' => sprintf('The next guest arrives %s, so it must be fixed before then.', $this->moment($property, $next->arrivalMoment())),
                'in_house' => false,
            ];
        }

        return [
            'at' => $property->localDateTime($property->localNow()->addDays(3)->toDateString(), self::PLANNING),
            'rule' => 'in_days',
            'why' => 'Nobody is booked to arrive soon, so it has three days.',
            'in_house' => false,
        ];
    }

    /**
     * Something a guest asked to have ready.
     *
     * @return array{at: CarbonImmutable, rule: string, why: string, in_house: bool}
     */
    public function forRequest(Property $property, Reservation $reservation, string $type, bool $aboutDeparture): array
    {
        $now = CarbonImmutable::now();
        $inHouse = $this->isStaying($reservation, $now);

        $rule = match (true) {
            $type === 'late_checkout', $aboutDeparture => 'day_before_departure',
            $type === 'late_arrival' => 'arrival_day',
            in_array($type, ['extra_bed', 'cot', 'high_chair'], true) => $inHouse ? 'tonight' : 'arrival',
            default => $inHouse ? 'tonight' : 'day_before_arrival',
        };

        $at = $rule === 'tonight'
            ? $this->nextLocal($property, self::EVENING, 2)
            : ($this->atFor($rule, $property, $reservation) ?? $this->notBefore($reservation->arrivalMoment()));

        $why = match ($rule) {
            'day_before_departure' => sprintf('So the guest has an answer before they leave %s.', $this->moment($property, $reservation->departureMoment())),
            'arrival_day' => sprintf('So the late arrival is arranged on the day, %s.', $this->day($property, $reservation->arrivalMoment())),
            'arrival' => sprintf('Ready for when the guest arrives, %s.', $this->moment($property, $reservation->arrivalMoment())),
            'tonight' => 'The guest is staying, so it should be ready this evening.',
            default => sprintf('So it is arranged the day before the guest arrives (%s).', $this->moment($property, $reservation->arrivalMoment())),
        };

        return ['at' => $at, 'rule' => $rule, 'why' => $why, 'in_house' => $inHouse];
    }

    /**
     * Getting a property ready for an arrival.
     *
     * @return array{at: CarbonImmutable, rule: string, why: string, in_house: bool}
     */
    public function forPreparation(Property $property, Reservation $arrival): array
    {
        return [
            'at' => $this->notBefore($arrival->arrivalMoment()),
            'rule' => 'arrival',
            'why' => sprintf('The guest arrives %s.', $this->moment($property, $arrival->arrivalMoment())),
            'in_house' => false,
        ];
    }

    /**
     * The same rule worked out again from a booking's dates, or null for a rule
     * that does not follow the booking.
     */
    public function atFor(string $rule, Property $property, Reservation $reservation): ?CarbonImmutable
    {
        if (! in_array($rule, self::FROM_BOOKING, true)) {
            return null;
        }

        $at = match ($rule) {
            'arrival' => $reservation->arrivalMoment(),
            'day_before_arrival' => $property->localDateTime($reservation->check_in_date->subDay()->toDateString(), self::PLANNING),
            'arrival_day' => $property->localDateTime($reservation->check_in_date->toDateString(), '12:00'),
            'day_before_departure' => $property->localDateTime($reservation->check_out_date->subDay()->toDateString(), self::PLANNING),
        };

        return $this->notBefore($at);
    }

    public function followsBooking(string $rule): bool
    {
        return in_array($rule, self::FROM_BOOKING, true);
    }

    /** A guest in the property now. */
    public function isStaying(Reservation $reservation, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        if ($reservation->status === ReservationStatus::CheckedIn) {
            return true;
        }

        return $reservation->status === ReservationStatus::Confirmed
            && $reservation->arrivalMoment()->lessThanOrEqualTo($now)
            && $reservation->departureMoment()->greaterThan($now);
    }

    /** The next guest to arrive at a property after a moment. */
    public function nextArrival(Property $property, CarbonImmutable $after): ?Reservation
    {
        return Reservation::query()
            ->with('property')
            ->where('property_id', $property->getKey())
            ->whereIn('status', [ReservationStatus::Confirmed->value, ReservationStatus::Tentative->value])
            ->where('check_in_date', '>=', $after->setTimezone($property->timezone ?: 'UTC')->toDateString())
            ->orderBy('check_in_date')
            ->limit(20)
            ->get()
            ->first(fn (Reservation $reservation): bool => $reservation->arrivalMoment()->greaterThan($after));
    }

    /** "Fri 19 Dec, 15:00", in the property's clock. */
    public function moment(Property $property, CarbonImmutable $at): string
    {
        return 'on '.$at->setTimezone($property->timezone ?: 'UTC')->format('D j M \a\t H:i');
    }

    public function day(Property $property, CarbonImmutable $at): string
    {
        return $at->setTimezone($property->timezone ?: 'UTC')->format('D j M');
    }

    /** Today at a local time, or tomorrow when today's is less than some hours away. */
    private function nextLocal(Property $property, string $time, int $hoursAhead): CarbonImmutable
    {
        $local = $property->localNow();
        $today = $property->localDateTime($local->toDateString(), $time);

        return $today->greaterThanOrEqualTo(CarbonImmutable::now()->addHours($hoursAhead))
            ? $today
            : $property->localDateTime($local->addDay()->toDateString(), $time);
    }

    /** Never a deadline in the past or within the hour: there must be time to act. */
    private function notBefore(CarbonImmutable $at): CarbonImmutable
    {
        $earliest = CarbonImmutable::now()->addMinutes(self::LEAD_MINUTES)->startOfMinute();

        return $at->lessThan($earliest) ? $earliest : $at;
    }
}
