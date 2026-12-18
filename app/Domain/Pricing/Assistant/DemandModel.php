<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant;

use App\Domain\Pricing\Assistant\Data\PropertyHistory;
use App\Domain\Pricing\Assistant\Data\Stay;
use Carbon\CarbonImmutable;

/**
 * How a property's nights sell, learnt from its own past and nothing else.
 *
 *  - Occupancy: booked nights over nights that could be sold, for the whole
 *    past year, by day of the week and by month. A day or month seen only a
 *    few times is pulled toward the property's overall figure (shrinkage:
 *    each figure counts as if it had `DAY_WEIGHT` or `MONTH_WEIGHT` extra
 *    nights at the overall rate), so one busy Tuesday does not make every
 *    Tuesday look busy. Months are only used with half a year of history
 *    and a handful of bookings; before that there is no seasonal figure.
 *  - Lead times: how long before each night it was booked. From these
 *    comes the on-books curve: of all the nights that end up sold, the share
 *    already booked when a night is L days away. Comparing what is booked
 *    now with that curve is the booking pace.
 *  - The chance an open night still sells: the night's expected final
 *    occupancy, less what should already be on the books, over what is
 *    still open.
 *  - The response to a price change is not something Habitat can see (it
 *    stores what booked nights sold for, not what unbooked nights were
 *    offered at), so it is a stated assumption: a price elasticity of
 *    `ELASTICITY`, applied to the chance of a booking. Every estimate that
 *    uses it says so.
 */
final class DemandModel
{
    /** The assumed price elasticity of bookings. */
    public const ELASTICITY = -1.5;

    /** Extra nights at the overall rate each day of the week counts as having. */
    private const DAY_WEIGHT = 8;

    /** The same for a month. */
    private const MONTH_WEIGHT = 20;

    /** Seasonal figures need this many past nights on the market... */
    public const SEASONAL_MIN_NIGHTS = 180;

    /** ...and this many bookings. */
    public const SEASONAL_MIN_STAYS = 8;

    /** Price moves need at least this many bookings with a known booking date... */
    public const MIN_STAYS_FOR_PRICES = 5;

    /** ...and this many past nights on the market. */
    public const MIN_NIGHTS_FOR_PRICES = 60;

    /** Weekends are compared with weekdays from this many sold nights. */
    public const MIN_SOLD_FOR_WEEKENDS = 10;

    /** Past nights on the market (with something that could be sold). */
    public readonly int $observedNights;

    public readonly int $sellableUnits;

    public readonly int $soldUnits;

    /** Booked over sellable for the whole past, null with nothing to count. */
    public readonly ?float $occupancy;

    /** @var array<int, float> 0 = Sunday => occupancy, shrunk */
    public readonly array $dayOccupancy;

    /** @var array<int, float> 1..12 => occupancy, shrunk; only months seen */
    public readonly array $monthOccupancy;

    public readonly bool $seasonal;

    /** @var list<int> Days from booking to arrival, past stays, sorted */
    public readonly array $leads;

    /** @var list<int> Days from booking to each night, past nights, sorted */
    public readonly array $nightLeads;

    /** @var list<int> Nights per past stay */
    public readonly array $lengths;

    /** Past stays (arrived before today) in the window. */
    public readonly int $pastStays;

    /** Past stays without a booking date. */
    public readonly int $unknownLeadStays;

    /** Weekend over weekday occupancy, minus one; null without enough of either. */
    public readonly ?float $weekendPremium;

    public readonly ?float $weekendOccupancy;

    public readonly ?float $weekdayOccupancy;

    /** @var list<int> */
    private readonly array $weekendDays;

    public function __construct(private readonly PropertyHistory $history)
    {
        $this->weekendDays = $history->weekendDays();

        $sellable = 0;
        $sold = 0;
        $observed = 0;
        $days = array_fill(0, 7, ['sold' => 0, 'sellable' => 0]);
        $months = [];
        $split = ['weekend' => ['sold' => 0, 'sellable' => 0], 'weekday' => ['sold' => 0, 'sellable' => 0]];

        foreach ($history->past as $night) {
            if ($night->sellable() <= 0) {
                continue;
            }

            $observed++;
            $sellable += $night->sellable();
            $sold += $night->sold;

            $date = CarbonImmutable::parse($night->date);
            $dow = (int) $date->dayOfWeek;
            $month = (int) $date->month;

            $days[$dow]['sold'] += $night->sold;
            $days[$dow]['sellable'] += $night->sellable();
            $months[$month] ??= ['sold' => 0, 'sellable' => 0];
            $months[$month]['sold'] += $night->sold;
            $months[$month]['sellable'] += $night->sellable();

            $bucket = in_array($dow, $this->weekendDays, true) ? 'weekend' : 'weekday';
            $split[$bucket]['sold'] += $night->sold;
            $split[$bucket]['sellable'] += $night->sellable();
        }

        $this->observedNights = $observed;
        $this->sellableUnits = $sellable;
        $this->soldUnits = $sold;
        $this->occupancy = $sellable > 0 ? $sold / $sellable : null;

        $overall = $this->occupancy ?? 0.0;
        $this->dayOccupancy = array_map(
            fn (array $day): float => ($day['sold'] + self::DAY_WEIGHT * $overall) / ($day['sellable'] + self::DAY_WEIGHT),
            $days,
        );

        $monthOccupancy = [];
        foreach ($months as $month => $counts) {
            $monthOccupancy[$month] = ($counts['sold'] + self::MONTH_WEIGHT * $overall) / ($counts['sellable'] + self::MONTH_WEIGHT);
        }
        $this->monthOccupancy = $monthOccupancy;

        $today = $history->today->toDateString();
        $since = $history->today->subDays(365)->toDateString();
        $leads = [];
        $nightLeads = [];
        $lengths = [];
        $pastStays = 0;
        $unknown = 0;

        foreach ($history->stays as $stay) {
            if ($stay->checkIn >= $today || $stay->checkOut <= $since) {
                continue;
            }

            $pastStays++;
            $lengths[] = $stay->nights();

            if ($stay->bookedOn === null) {
                $unknown++;

                continue;
            }

            $leads[] = (int) $stay->leadDays();

            foreach ($stay->nightDates() as $night) {
                if ($night >= $since && $night < $today) {
                    $nightLeads[] = (int) $stay->leadFor($night);
                }
            }
        }

        sort($leads);
        sort($nightLeads);
        sort($lengths);

        $this->leads = $leads;
        $this->nightLeads = $nightLeads;
        $this->lengths = $lengths;
        $this->pastStays = $pastStays;
        $this->unknownLeadStays = $unknown;

        $this->seasonal = $observed >= self::SEASONAL_MIN_NIGHTS && $pastStays >= self::SEASONAL_MIN_STAYS;

        ['weekend' => $weekend, 'weekday' => $weekday] = $split;
        // A comparison needs nights of both kinds and enough sold ones to
        // mean anything: three bookings in a year say nothing about weekends.
        $enough = $weekend['sellable'] >= 8 && $weekday['sellable'] >= 16 && $sold >= self::MIN_SOLD_FOR_WEEKENDS;
        $this->weekendOccupancy = $weekend['sellable'] > 0 ? $weekend['sold'] / $weekend['sellable'] : null;
        $this->weekdayOccupancy = $weekday['sellable'] > 0 ? $weekday['sold'] / $weekday['sellable'] : null;
        $this->weekendPremium = $enough && $this->weekdayOccupancy > 0
            ? $this->weekendOccupancy / $this->weekdayOccupancy - 1
            : null;
    }

    /** Whether there is enough history to move prices on it. */
    public function supportsPrices(): bool
    {
        return count($this->leads) >= self::MIN_STAYS_FOR_PRICES
            && $this->observedNights >= self::MIN_NIGHTS_FOR_PRICES
            && $this->occupancy !== null
            && $this->nightLeads !== [];
    }

    /**
     * How much data the estimates rest on: high, medium or low.
     */
    public function dataLevel(): string
    {
        $stays = count($this->leads);

        return match (true) {
            $stays >= 40 && $this->observedNights >= 270 => 'high',
            $stays >= 12 && $this->observedNights >= 90 => 'medium',
            default => 'low',
        };
    }

    /**
     * How full a night is expected to end up, from its day of the week and,
     * with a seasonal figure, its month. Null without a past.
     */
    public function finalOccupancy(string $date): ?float
    {
        if ($this->occupancy === null) {
            return null;
        }

        if ($this->occupancy <= 0.0) {
            return 0.02;
        }

        $day = CarbonImmutable::parse($date);
        $index = $this->dayIndex((int) $day->dayOfWeek) * $this->monthIndex((int) $day->month);

        return self::clamp($this->occupancy * self::clamp($index, 0.3, 2.5), 0.02, 0.97);
    }

    /** A day of the week's occupancy over the overall rate. */
    public function dayIndex(int $dayOfWeek): float
    {
        if ($this->occupancy === null || $this->occupancy <= 0.0) {
            return 1.0;
        }

        return $this->dayOccupancy[$dayOfWeek] / $this->occupancy;
    }

    /** A month's occupancy over the overall rate; 1 without a seasonal figure. */
    public function monthIndex(int $month): float
    {
        if (! $this->seasonal || $this->occupancy === null || $this->occupancy <= 0.0 || ! isset($this->monthOccupancy[$month])) {
            return 1.0;
        }

        return $this->monthOccupancy[$month] / $this->occupancy;
    }

    /**
     * Of the nights that end up sold, the share already booked when a night
     * is `$lead` days away. Null without booking dates.
     */
    public function onBooksAt(int $lead): ?float
    {
        $total = count($this->nightLeads);

        if ($total === 0) {
            return null;
        }

        if ($lead <= 0) {
            return 1.0;
        }

        // Nights booked at least `$lead` days ahead: everything from the
        // first lead that is >= $lead.
        $low = 0;
        $high = $total;

        while ($low < $high) {
            $mid = intdiv($low + $high, 2);

            if ($this->nightLeads[$mid] < $lead) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return ($total - $low) / $total;
    }

    /**
     * The share of a night's eventual bookings already made at the start of
     * the day it is `$lead` days away: those made earlier than that day.
     */
    public function bookedBy(int $lead): ?float
    {
        return $this->onBooksAt($lead + 1);
    }

    /**
     * The chance an open night `$lead` days away still sells, given how
     * full it is expected to end up (`$final`, after any pace correction).
     */
    public function saleChance(float $final, int $lead): float
    {
        $booked = $this->bookedBy($lead) ?? 0.0;
        $final = self::clamp($final, 0.02, 0.97);
        $open = max(0.03, 1 - $final * $booked);

        return self::clamp($final * (1 - $booked) / $open, 0.01, 0.95);
    }

    /**
     * The chance of a sale after a price change of `$change` (0.1 = 10%
     * higher), from the chance before it, under the assumed elasticity: the
     * rate at which bookings arrive scales with (1 + change) ^ elasticity.
     */
    public static function chanceAfter(float $chance, float $change): float
    {
        $chance = self::clamp($chance, 0.0, 0.99);
        $scale = (1 + $change) ** self::ELASTICITY;

        return 1 - (1 - $chance) ** $scale;
    }

    /**
     * A lead time percentile (0.5 = the median), in days; null without leads.
     */
    public function leadPercentile(float $share): ?int
    {
        return self::percentile($this->leads, $share);
    }

    public function averageLead(): ?float
    {
        return $this->leads === [] ? null : array_sum($this->leads) / count($this->leads);
    }

    public function averageLength(): ?float
    {
        return $this->lengths === [] ? null : array_sum($this->lengths) / count($this->lengths);
    }

    /** Share of past stays booked at most `$days` days before arrival. */
    public function shareBookedWithin(int $days): ?float
    {
        if ($this->leads === []) {
            return null;
        }

        return $this->countBookedWithin($days) / count($this->leads);
    }

    public function countBookedWithin(int $days): int
    {
        return count(array_filter($this->leads, fn (int $lead): bool => $lead <= $days));
    }

    /** Past stays of at most `$nights` nights. */
    public function staysAtMost(int $nights): int
    {
        return count(array_filter($this->lengths, fn (int $length): bool => $length <= $nights));
    }

    /** Past stays of exactly `$nights` nights. */
    public function staysOf(int $nights): int
    {
        return count(array_filter($this->lengths, fn (int $length): bool => $length === $nights));
    }

    /**
     * @param  list<Stay>  $stays
     * @return list<Stay> The past stays that include a weekend night.
     */
    public function weekendStays(array $stays): array
    {
        $today = $this->history->today->toDateString();

        return array_values(array_filter($stays, function (Stay $stay) use ($today): bool {
            if ($stay->checkIn >= $today) {
                return false;
            }

            foreach ($stay->nightDates() as $night) {
                if (in_array((int) CarbonImmutable::parse($night)->dayOfWeek, $this->weekendDays, true)) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * @param  list<int>  $sorted
     */
    public static function percentile(array $sorted, float $share): ?int
    {
        if ($sorted === []) {
            return null;
        }

        $index = (int) floor($share * (count($sorted) - 1));

        return $sorted[max(0, min(count($sorted) - 1, $index))];
    }

    public static function clamp(float $value, float $low, float $high): float
    {
        return max($low, min($high, $value));
    }
}
