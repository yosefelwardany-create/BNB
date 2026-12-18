<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant\Data;

use Carbon\CarbonImmutable;

/**
 * A booking, as far as pricing cares: when it was made and which nights it
 * took. Dates are the property's own; `checkOut` is the morning of leaving,
 * so it is not one of the nights. `bookedOn` is null when Habitat does not
 * know when the booking was made (some imported bookings), and such a stay
 * is left out of lead times rather than guessed.
 */
final class Stay
{
    public function __construct(
        public readonly string $checkIn,
        public readonly string $checkOut,
        public readonly ?string $bookedOn = null,
    ) {}

    public function nights(): int
    {
        return max(0, (int) CarbonImmutable::parse($this->checkIn)->diffInDays(CarbonImmutable::parse($this->checkOut)));
    }

    /** Days between booking and arrival, or null when unknown. */
    public function leadDays(): ?int
    {
        return $this->leadFor($this->checkIn);
    }

    /** Days between booking and one night of the stay, or null when unknown. */
    public function leadFor(string $night): ?int
    {
        if ($this->bookedOn === null) {
            return null;
        }

        return max(0, (int) CarbonImmutable::parse($this->bookedOn)->diffInDays(CarbonImmutable::parse($night), false));
    }

    /**
     * The nights of the stay, as dates.
     *
     * @return list<string>
     */
    public function nightDates(): array
    {
        $dates = [];
        $end = CarbonImmutable::parse($this->checkOut);

        for ($day = CarbonImmutable::parse($this->checkIn); $day->lessThan($end); $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }
}
