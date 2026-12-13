<?php

declare(strict_types=1);

namespace App\Domain\Operations\Support;

use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The next stay in the same space after each departure, for many departures
 * in two queries.
 *
 * The rule is the turnover scheduler's: same property, same unit when the
 * departure had one, a stay that holds the dates, arriving on or after the
 * departure day; the earliest such one.
 */
final class NextArrivals
{
    /**
     * @param  Collection<int, Reservation>  $departures  each with its property set
     * @param  Collection<string, Property>  $properties  by id, set on each arrival
     * @return array<string, Reservation> by departure id
     */
    public static function for(Collection $departures, Collection $properties): array
    {
        $ids = $departures->map(fn (Reservation $reservation): string => (string) $reservation->getKey())->unique()->values()->all();

        if ($ids === []) {
            return [];
        }

        $statuses = ReservationStatus::blockingValues();

        $pairs = DB::select(sprintf(
            'select d.id as departure_id, n.id as next_id
               from reservations d
               cross join lateral (
                   select r.id from reservations r
                    where r.organization_id = d.organization_id
                      and r.property_id = d.property_id
                      and (d.unit_id is null or r.unit_id = d.unit_id)
                      and r.id <> d.id
                      and r.status in (%s)
                      and r.check_in_date >= d.check_out_date
                    order by r.check_in_date, r.id
                    limit 1
               ) n
              where d.id in (%s)',
            implode(', ', array_fill(0, count($statuses), '?')),
            implode(', ', array_fill(0, count($ids), '?')),
        ), [...$statuses, ...$ids]);

        $nextIds = array_values(array_unique(array_map(static fn (object $row): string => (string) $row->next_id, $pairs)));

        if ($nextIds === []) {
            return [];
        }

        $next = Reservation::query()
            ->whereKey($nextIds)
            ->with(['guest:id,organization_id,first_name,display_name'])
            ->get(['id', 'organization_id', 'property_id', 'unit_id', 'guest_id', 'status', 'check_in_date', 'check_out_date', 'check_in_time', 'check_out_time', 'nights'])
            ->keyBy('id');

        $result = [];

        foreach ($pairs as $row) {
            $arrival = $next->get((string) $row->next_id);
            $property = $arrival === null ? null : $properties->get((string) $arrival->property_id);

            if ($arrival === null || $property === null) {
                continue;
            }

            $arrival->setRelation('property', $property);
            $result[(string) $row->departure_id] = $arrival;
        }

        return $result;
    }
}
