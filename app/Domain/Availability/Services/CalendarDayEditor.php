<?php

declare(strict_types=1);

namespace App\Domain\Availability\Services;

use App\Domain\Availability\Events\CalendarDaysChanged;
use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Availability\Support\CalendarBounds;
use App\Domain\Listings\Models\Listing;
use App\Domain\Pricing\Models\PropertyPricing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Per-date rates and restrictions written to a listing's own calendar.
 *
 * What `PATCH calendar/listings/{listing}/days` does once the request has
 * been checked, kept in one place so that everything writing the same nights
 * writes them the same way: the calendar's "Change nights", the Pricing
 * page's manual prices and multi-night edits (both through that endpoint),
 * and the pricing bot's accepted suggestions and their undo. The floor is
 * checked here, the rows are written here, and the one event that marks the
 * channels is dispatched here, so none of those callers can forget a step.
 *
 * The event goes out once the outermost transaction has committed. For the
 * endpoint there is none around this, so it goes out straight away, exactly
 * as before; a caller writing several ranges inside a transaction of its own
 * (an accepted batch of suggestions) only tells the channels about nights
 * that were really saved.
 */
class CalendarDayEditor
{
    /** The `calendar_days` columns a change may set. */
    public const COLUMNS = [
        'rate_override', 'minimum_nights', 'maximum_nights',
        'closed_to_arrival', 'closed_to_departure', 'is_blocked', 'note',
    ];

    /**
     * The first night of a listing that is not over yet. A night is over
     * once it has passed on both the organization's clock, which the screen
     * reads "today" from, and the property's own: a property behind the
     * office still sells tonight for a few hours after the office's
     * midnight, and is not locked before it has finished selling.
     */
    public static function firstOpenNight(Listing $listing, CalendarBounds $bounds): string
    {
        $organization = $bounds->today()->toDateString();
        $zone = $listing->property?->timezone;

        if ($zone === null || $zone === '') {
            return $organization;
        }

        try {
            $local = CarbonImmutable::now($zone)->toDateString();
        } catch (\Throwable) {
            return $organization;
        }

        return min($organization, $local);
    }

    /**
     * Set the given columns on every night from `$from` to `$to`, both
     * included, optionally only on some days of the week (0 = Sunday).
     *
     * `$enforceFloor` false writes a manual price below the property's
     * minimum nightly price. Only an undo that puts back a price a person
     * set before the minimum existed, and was told so, passes it.
     *
     * @param  array<string, mixed>  $attributes  column => value, from {@see self::COLUMNS}
     * @param  list<int>|null  $daysOfWeek
     * @return int The number of nights the change covered.
     *
     * @throws ValidationException When a manual price is below the floor.
     */
    public function write(
        Listing $listing,
        CarbonImmutable $from,
        CarbonImmutable $to,
        array $attributes,
        ?array $daysOfWeek = null,
        ?string $userId = null,
        bool $enforceFloor = true,
    ): int {
        $attributes = array_intersect_key($attributes, array_flip(self::COLUMNS));

        if ($attributes === []) {
            return 0;
        }

        // The property's minimum nightly price (Manage > Pricing) is a hard
        // floor. A manual price below it is refused rather than kept, so a
        // mistyped zero cannot sell a night for nothing; somebody who means
        // it lowers the minimum first. A manual price already below it
        // predates the floor and is left exactly as a person set it.
        if ($enforceFloor && ($attributes['rate_override'] ?? null) !== null) {
            $refusal = PropertyPricing::refusalFor(
                PropertyPricing::forListing($listing),
                (int) $attributes['rate_override'],
                $listing->currency,
            );

            if ($refusal !== null) {
                throw ValidationException::withMessages(['rate_override' => $refusal]);
            }
        }

        $updated = 0;

        DB::transaction(function () use ($listing, $from, $to, $attributes, $daysOfWeek, $userId, &$updated): void {
            // The range is read once and written in bulk. Night by night it
            // was two queries a night: half a year, three hundred round trips
            // to the database, ran past the proxy's time limit while staff
            // watched the dialog.
            $existing = CalendarDay::query()
                ->where('listing_id', $listing->getKey())
                ->where('calendar_date', '>=', $from->toDateString())
                ->where('calendar_date', '<=', $to->toDateString())
                ->get()
                ->keyBy(fn (CalendarDay $day): string => $day->calendar_date->toDateString());

            $rows = [];
            $emptied = [];

            for ($cursor = $from; $cursor <= $to; $cursor = $cursor->addDay()) {
                if ($daysOfWeek !== null && ! in_array((int) $cursor->dayOfWeek, $daysOfWeek, true)) {
                    continue;
                }

                $date = $cursor->toDateString();
                $day = $existing->get($date) ?? new CalendarDay([
                    'listing_id' => $listing->getKey(),
                    'calendar_date' => $date,
                ]);

                $day->fill($attributes + [
                    'organization_id' => $listing->organization_id,
                    'updated_by_id' => $userId,
                ]);

                $updated++;

                // An override reset back to the defaults leaves no row
                // behind, so the calendar stays free of inert records.
                if ($day->isEmpty()) {
                    if ($day->exists) {
                        $emptied[] = $day->getKey();
                    }

                    continue;
                }

                if ($day->exists && ! $day->isDirty()) {
                    continue;
                }

                $rows[] = [
                    'id' => $day->exists ? $day->getKey() : $day->newUniqueId(),
                    'organization_id' => $listing->organization_id,
                    'listing_id' => $listing->getKey(),
                    'calendar_date' => $date,
                    'rate_override' => $day->rate_override,
                    'minimum_nights' => $day->minimum_nights,
                    'maximum_nights' => $day->maximum_nights,
                    'closed_to_arrival' => (bool) $day->closed_to_arrival,
                    'closed_to_departure' => (bool) $day->closed_to_departure,
                    'is_blocked' => (bool) $day->is_blocked,
                    'note' => $day->note,
                    'updated_by_id' => $day->updated_by_id,
                ];
            }

            if ($emptied !== []) {
                CalendarDay::query()->whereKey($emptied)->delete();
            }

            // Timestamps are added by the builder; an existing night keeps
            // the moment it was first set.
            foreach (array_chunk($rows, 500) as $chunk) {
                CalendarDay::query()->upsert($chunk, ['listing_id', 'calendar_date'], [
                    'rate_override', 'minimum_nights', 'maximum_nights',
                    'closed_to_arrival', 'closed_to_departure', 'is_blocked',
                    'note', 'updated_by_id',
                ]);
            }
        });

        // One event for the whole operation, after the transaction has
        // committed, never one per night. A season-long edit touches hundreds
        // of rows and is a single business act; per-row events would flood the
        // event store, the automation engine and every webhook subscriber with
        // hundreds of copies of one decision.
        //
        // Dispatched here rather than from a model hook because only the
        // caller knows which columns were actually supplied, and that is what
        // decides whether the rates payload, the availability payload or both
        // have moved.
        if ($updated > 0) {
            $columns = array_keys($attributes);

            DB::afterCommit(fn () => CalendarDaysChanged::dispatch(
                $listing,
                $from->toDateString(),
                $to->toDateString(),
                CalendarDaysChanged::pushAffectedBy($columns),
                $columns,
            ));
        }

        return $updated;
    }
}
