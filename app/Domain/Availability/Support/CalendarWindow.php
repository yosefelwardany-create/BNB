<?php

declare(strict_types=1);

namespace App\Domain\Availability\Support;

use App\Domain\Availability\Models\CalendarBlock;
use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Listings\Models\Listing;
use App\Domain\Pricing\Models\AutomaticNightRate;
use App\Domain\Pricing\Models\PricingRule;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Properties\Models\Unit;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Everything the calendar grid reads, read once for all of its listings.
 *
 * The availability and pricing engines read a listing's bookings, blocks,
 * nightly rows, rules and pricing settings one listing at a time. That is
 * right for a quote, and slow for a grid of twenty rooms: each read is a
 * round trip to the database, and the grid made six per room. Given a
 * window, the engines take their rows from here instead, filtered exactly
 * as their own queries filter them, and fall back to reading when asked for
 * anything the window does not hold.
 *
 * It is a snapshot for one request. Nothing writes through it, and it is
 * never kept.
 */
final class CalendarWindow
{
    /**
     * @param  Collection<string, Collection<int, CalendarDay>>  $days  by listing
     * @param  Collection<string, Collection<int, Reservation>>  $reservations  by property
     * @param  Collection<string, Collection<int, CalendarBlock>>  $blocks  by property
     * @param  Collection<int, Unit>  $units  sellable units of the window's properties and room types
     * @param  Collection<int, PricingRule>  $rules  active rules, in the order they run
     * @param  Collection<string, PropertyPricing>  $pricing  by organization and property
     * @param  Collection<string, Collection<int, AutomaticNightRate>>  $automatic  by listing
     */
    private function __construct(
        private readonly string $from,
        private readonly string $to,
        private readonly Collection $days,
        private readonly Collection $reservations,
        private readonly Collection $blocks,
        private readonly Collection $units,
        private readonly Collection $rules,
        private readonly Collection $pricing,
        private readonly Collection $automatic,
    ) {}

    /**
     * Read the rows behind every night from `$from` up to, not including,
     * `$to` for these listings.
     *
     * @param  Collection<int, Listing>  $listings
     */
    public static function load(Collection $listings, CarbonImmutable $from, CarbonImmutable $to): self
    {
        $from = $from->toDateString();
        $to = $to->toDateString();
        $listingIds = $listings->map(fn (Listing $l): string => (string) $l->getKey())->all();
        $propertyIds = $listings->pluck('property_id')->filter()->unique()->values()->all();
        $unitTypeIds = $listings->pluck('unit_type_id')->filter()->unique()->values()->all();

        $none = collect();

        if ($listingIds === []) {
            return new self($from, $to, $none, $none, $none, $none, $none, $none, $none);
        }

        $days = CalendarDay::query()
            ->whereIn('listing_id', $listingIds)
            ->between($from, $to)
            ->get()
            ->groupBy(fn (CalendarDay $day): string => (string) $day->listing_id);

        $reservations = Reservation::query()
            ->select(['id', 'unit_id', 'check_in_date', 'check_out_date', 'listing_id', 'property_id'])
            ->whereIn('property_id', $propertyIds)
            ->blocking()
            ->overlapping($from, $to)
            ->get()
            ->groupBy(fn (Reservation $r): string => (string) $r->property_id);

        $blocks = CalendarBlock::query()
            ->select(['id', 'unit_id', 'start_date', 'end_date', 'property_id'])
            ->whereIn('property_id', $propertyIds)
            ->overlapping($from, $to)
            ->get()
            ->groupBy(fn (CalendarBlock $b): string => (string) $b->property_id);

        $units = Unit::query()
            ->select(['id', 'property_id', 'unit_type_id'])
            ->where(fn ($q) => $q->whereIn('property_id', $propertyIds)->orWhereIn('unit_type_id', $unitTypeIds))
            ->sellable()
            ->get();

        $rules = PricingRule::query()
            ->active()
            ->where(fn ($q) => $q->whereNull('property_id')->orWhereIn('property_id', $propertyIds))
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        $pricing = PropertyPricing::query()
            ->withoutGlobalScope('organization')
            ->whereIn('organization_id', $listings->pluck('organization_id')->unique()->values()->all())
            ->whereIn('property_id', $propertyIds)
            ->get()
            ->keyBy(fn (PropertyPricing $p): string => $p->organization_id.':'.$p->property_id);

        $automaticListings = $listings
            ->filter(fn (Listing $l): bool => $pricing->get($l->organization_id.':'.$l->property_id)?->isAutomatic() === true)
            ->map(fn (Listing $l): string => (string) $l->getKey())
            ->values()
            ->all();

        $automatic = $automaticListings === [] ? $none : AutomaticNightRate::query()
            ->withoutGlobalScope('organization')
            ->whereIn('organization_id', $listings->pluck('organization_id')->unique()->values()->all())
            ->whereIn('listing_id', $automaticListings)
            ->where('night', '>=', $from)
            ->where('night', '<', $to)
            ->get()
            ->groupBy(fn (AutomaticNightRate $n): string => (string) $n->listing_id);

        return new self($from, $to, $days, $reservations, $blocks, $units, $rules, $pricing, $automatic);
    }

    /**
     * Whether the window holds every night from `$from` up to `$to`.
     */
    public function covers(string $from, string $to): bool
    {
        return $from >= $this->from && $to <= $this->to;
    }

    /**
     * The listing's nightly rows between the dates, keyed by date, as
     * `CalendarDay::between()` would read them.
     *
     * @return Collection<string, CalendarDay>
     */
    public function days(Listing $listing, string $from, string $to): Collection
    {
        return ($this->days->get((string) $listing->getKey()) ?? collect())
            ->filter(function (CalendarDay $day) use ($from, $to): bool {
                $date = $day->calendar_date->toDateString();

                return $date >= $from && $date < $to;
            })
            ->keyBy(fn (CalendarDay $day): string => $day->calendar_date->toDateString());
    }

    /**
     * The property's bookings that hold nights between the dates, on the
     * given units or on none (a booking with no unit holds them all).
     *
     * @param  list<string>|null  $unitIds  null for the whole property
     * @return Collection<int, Reservation>
     */
    public function reservations(string $propertyId, ?array $unitIds, string $from, string $to): Collection
    {
        return ($this->reservations->get($propertyId) ?? collect())
            ->filter(fn (Reservation $r): bool => $r->check_in_date->toDateString() < $to
                && $r->check_out_date->toDateString() > $from
                && $this->onUnits($r->unit_id, $unitIds))
            ->values();
    }

    /**
     * The property's blocks between the dates, as for {@see reservations()}.
     *
     * @param  list<string>|null  $unitIds
     * @return Collection<int, CalendarBlock>
     */
    public function blocks(string $propertyId, ?array $unitIds, string $from, string $to): Collection
    {
        return ($this->blocks->get($propertyId) ?? collect())
            ->filter(fn (CalendarBlock $b): bool => $b->start_date->toDateString() < $to
                && $b->end_date->toDateString() > $from
                && $this->onUnits($b->unit_id, $unitIds))
            ->values();
    }

    /**
     * The sellable units of a room type.
     *
     * @return list<string>
     */
    public function sellableUnitsOfType(string $unitTypeId): array
    {
        return $this->units
            ->filter(fn (Unit $u): bool => (string) $u->unit_type_id === $unitTypeId)
            ->map(fn (Unit $u): string => (string) $u->getKey())
            ->values()
            ->all();
    }

    /**
     * How many sellable units the property has.
     */
    public function sellableUnitsOfProperty(string $propertyId): int
    {
        return $this->units->filter(fn (Unit $u): bool => (string) $u->property_id === $propertyId)->count();
    }

    /**
     * The active rules that could apply to the listing, in the order they
     * run, as `PricingRule::applicableTo()` would read them.
     *
     * @return Collection<int, PricingRule>
     */
    public function rules(Listing $listing): Collection
    {
        return $this->rules->filter(fn (PricingRule $rule): bool => $rule->couldApplyTo($listing))->values();
    }

    /**
     * The listing's property's pricing settings, as `PropertyPricing::forListing()`.
     */
    public function pricing(Listing $listing): ?PropertyPricing
    {
        if ($listing->property_id === null) {
            return null;
        }

        return $this->pricing->get($listing->organization_id.':'.$listing->property_id);
    }

    /**
     * What automatic pricing set for the listing's nights between the
     * dates, keyed by night. Only read for properties in Automatic.
     *
     * @return Collection<string, AutomaticNightRate>
     */
    public function automatic(Listing $listing, string $from, string $to): Collection
    {
        return ($this->automatic->get((string) $listing->getKey()) ?? collect())
            ->filter(function (AutomaticNightRate $night) use ($from, $to): bool {
                $date = $night->night->toDateString();

                return $date >= $from && $date < $to;
            })
            ->keyBy(fn (AutomaticNightRate $night): string => $night->night->toDateString());
    }

    /**
     * @param  list<string>|null  $unitIds
     */
    private function onUnits(mixed $unitId, ?array $unitIds): bool
    {
        return $unitIds === null || $unitId === null || in_array((string) $unitId, array_map('strval', $unitIds), true);
    }
}
