<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Reservations;

use App\Domain\Availability\DataObjects\AvailabilityRequest;
use App\Domain\Availability\DataObjects\DayAvailability;
use App\Domain\Availability\Events\CalendarBlockChanged;
use App\Domain\Availability\Events\CalendarDaysChanged;
use App\Domain\Availability\Models\CalendarBlock;
use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Availability\Services\AvailabilityEngine;
use App\Domain\Availability\Services\CalendarListingSummary;
use App\Domain\Availability\Support\CalendarBounds;
use App\Domain\Availability\Support\CalendarWindow;
use App\Domain\Listings\Models\Listing;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\PricingEngine;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\Unit;
use App\Domain\Properties\Support\ListingPhotoUrls;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The multi-calendar and the availability it renders.
 *
 * Everything here reads from the availability engine rather than computing
 * occupancy itself, so the calendar can never disagree with what the booking
 * engine will accept.
 */
class CalendarController extends Controller
{
    /** A calendar request is capped so one call cannot pull years of data. */
    private const MAX_DAYS = 400;

    public function __construct(
        private readonly AvailabilityEngine $availability,
        private readonly AccessControl $access,
        private readonly PricingEngine $pricing,
    ) {}

    /**
     * The multi-calendar: one row per listing, with a day-by-day state.
     *
     * It reaches twelve months back and twelve months ahead of the
     * organization's today ({@see CalendarBounds}); a window reaching
     * further is refused with a 422 naming the dates it may ask for, rather
     * than cut short, because nights silently missing would read as free.
     * A screen asks per visible window, and one request is still capped at
     * MAX_DAYS nights.
     *
     * A night that is over carries `past: true` and the price that was in
     * effect where Habitat kept one: what it was sold at for a booked night
     * (`rate_source: booked`), else the manual price set on it (`manual`),
     * else no price at all. Today's pricing rules say nothing about what a
     * night went for last spring, so they are not run for it.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('calendar.view');

        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after:from'],
            'property_ids' => ['sometimes', 'array'],
            'property_ids.*' => ['string'],
            'listing_ids' => ['sometimes', 'array'],
            'listing_ids.*' => ['string'],
            'portfolio_id' => ['sometimes', 'nullable', 'string'],
        ]);

        $bounds = $this->bounds();
        $refusal = $bounds->refusal(
            CarbonImmutable::parse($data['from'])->startOfDay(),
            CarbonImmutable::parse($data['to'])->startOfDay(),
        );

        if ($refusal !== null) {
            throw ValidationException::withMessages($refusal);
        }

        [$from, $to] = $this->window($data['from'], $data['to']);

        $restricted = $this->access->restrictedPropertyIds($this->currentUser());

        $listings = $this->visibleListings($from, $to, $restricted, $data)
            // The whole property is loaded rather than a column subset: the
            // availability engine reads inventory mode, rental kind and
            // capacity from it, and a partial select would fail on the first
            // field somebody forgot to list.
            ->with(['property', 'unitType', 'unit'])
            ->orderBy('name')
            ->limit(200)
            ->get();

        // A room sold on its own prices from its own rate, which falls back to
        // its room type's and its property's. Both are already loaded with
        // the listing, so the room is given them rather than reading them
        // again, once per room.
        foreach ($listings as $listing) {
            if ($listing->unit !== null && (string) $listing->unit->property_id === (string) $listing->property_id) {
                $listing->unit->setRelation('property', $listing->property);
            }
            if ($listing->unit !== null && $listing->unit->unit_type_id === null) {
                $listing->unit->setRelation('unitType', null);
            } elseif ($listing->unit !== null && (string) $listing->unit->unit_type_id === (string) $listing->unit_type_id) {
                $listing->unit->setRelation('unitType', $listing->unitType);
            }
        }

        // Every listing's bookings, blocks, nightly rows, rules and pricing
        // settings, read once for the grid rather than once per listing. The
        // window runs to the day after the last one shown, which is where the
        // pricing engine's nights end.
        $window = CalendarWindow::load($listings, $from, $to->addDay());

        // Each listing's nights first, so the prices past nights were sold
        // at can be read for all of them at once.
        $computed = [];
        $pastBookings = [];

        foreach ($listings as $listing) {
            $days = $this->availability->calendar($listing, $from, $to, $window);
            $over = $this->overBefore($listing, $bounds);

            foreach ($days as $day) {
                if ($day->date < $over) {
                    foreach ($day->reservationIds as $id) {
                        $pastBookings[$id] = true;
                    }
                }
            }

            $computed[] = [$listing, $days, $over];
        }

        $booked = $this->bookedRates(array_keys($pastBookings), $from, $to);

        // A photo to know each row by, the same one the month view's rail
        // shows; null where the property has none, and the grid draws its
        // initials instead.
        $photos = ListingPhotoUrls::for($listings);

        $rows = [];

        foreach ($computed as [$listing, $days, $over]) {
            // Each night's price, worked out exactly as a channel is sent it,
            // so the grid shows what went out. The pricing engine counts
            // nights up to the day before its end, so it is given the day
            // after the last one shown. A window entirely in the past has
            // nothing left to send and is not priced at all.
            $rates = $to->toDateString() > $over
                ? $this->pricing->rateCalendar($listing, $from, $to->addDay(), window: $window)
                : [];
            $pricing = $window->pricing($listing);

            $rows[] = [
                'listing_id' => $listing->getKey(),
                'listing_name' => $listing->name,
                // Reported because the calendar now carries rows that are not on
                // sale. A draft's nights are bookable by hand and not by a guest,
                // and a grid that looked identical either way would be telling
                // somebody their flat was live when it was not.
                'listing_status' => $listing->status->value,
                'property_id' => $listing->property_id,
                'property_name' => $listing->property?->displayName(),
                'photo_url' => $photos[(string) $listing->getKey()] ?? null,
                'timezone' => $listing->property?->timezone,
                'currency' => $listing->currency,
                // The property's minimum nightly price in this listing's
                // currency (null when none, or when the listing is sold in
                // another currency and so not clamped), and whether automatic
                // pricing is on: a night's manual price is changed or removed
                // on the spot from the grid, and the editor says both before
                // the server has to refuse anything.
                'floor' => $pricing?->floorIn($listing->currency)?->minorUnits,
                'automatic_pricing' => $pricing?->isAutomatic() === true,
                'inventory_scope' => $listing->inventoryScope(),
                'days' => array_map(fn (DayAvailability $d): array => $d->date < $over
                    ? $this->pastDay($d, $listing, $booked)
                    : $d->toArray() + [
                        'rate' => isset($rates[$d->date]) ? $rates[$d->date]->minorUnits : null,
                    ], $days),
                'summary' => $this->summarise($days),
            ];
        }

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'bounds' => $bounds->toArray(),
            'listings' => $rows,
            // The bookings and blocks behind the cells, so the calendar can
            // draw bars without a second round trip per listing.
            'reservations' => $this->reservationsIn($listings->pluck('property_id')->unique()->all(), $from, $to),
            'blocks' => $this->blocksIn($listings->pluck('property_id')->unique()->all(), $from, $to),
        ]);
    }

    /**
     * The listings the calendar's month view chooses between: the same
     * listings the grid shows across the whole twelve months either side,
     * each with one photo to recognise it by. No nights, no prices.
     */
    public function listings(): JsonResponse
    {
        $this->authorize('calendar.view');

        $bounds = $this->bounds();
        $restricted = $this->access->restrictedPropertyIds($this->currentUser());

        $listings = $this->visibleListings($bounds->earliest(), $bounds->latest()->addDay(), $restricted, [])
            // One photo per property, in one query (a limited eager load);
            // see ListingPhotoUrls for when it has to look further.
            ->with(['property.coverPhoto'])
            ->orderBy('name')
            ->limit(200)
            ->get();

        $photos = ListingPhotoUrls::for($listings);

        return response()->json([
            'data' => $listings->map(fn (Listing $listing): array => [
                'listing_id' => $listing->getKey(),
                'listing_name' => $listing->name,
                'listing_status' => $listing->status->value,
                'property_id' => $listing->property_id,
                'property_name' => $listing->property?->displayName(),
                'currency' => $listing->currency,
                'timezone' => $listing->property?->timezone,
                'photo_url' => $photos[(string) $listing->getKey()] ?? null,
            ])->values()->all(),
            'meta' => ['bounds' => $bounds->toArray()],
        ]);
    }

    /**
     * The month view's sidebar for one listing: discounts, how long and how
     * far ahead it may be booked, and its cancellation policy. Only facts
     * Habitat holds; see {@see CalendarListingSummary}.
     */
    public function summary(Listing $listing, CalendarListingSummary $summary): JsonResponse
    {
        $this->authorize('calendar.view');
        $listing->loadMissing('property');
        $this->authorize('view', $listing->property);

        return response()->json([
            'data' => $summary->for($listing, $this->bounds()->today()),
        ]);
    }

    /**
     * Whether a specific stay can be sold, with the reasons when it cannot.
     */
    public function check(Request $request): JsonResponse
    {
        $this->authorize('calendar.view');

        $data = $request->validate([
            'listing_id' => ['required', 'string', 'exists:listings,id'],
            'check_in' => ['required', 'date'],
            'check_out' => ['required', 'date', 'after:check_in'],
            'guests' => ['sometimes', 'integer', 'min:1'],
            'unit_id' => ['sometimes', 'nullable', 'string', 'exists:units,id'],
            'ignore_reservation_id' => ['sometimes', 'nullable', 'string'],
        ]);

        $listing = Listing::query()->with(['property', 'unit', 'unitType'])->findOrFail($data['listing_id']);

        $this->authorize('view', $listing->property);

        $result = $this->availability->check(new AvailabilityRequest(
            property: $listing->property,
            checkIn: CarbonImmutable::parse($data['check_in']),
            checkOut: CarbonImmutable::parse($data['check_out']),
            listing: $listing,
            unit: isset($data['unit_id'])
                ? Unit::query()->find($data['unit_id'])
                : null,
            unitTypeId: $listing->unit_type_id,
            guests: $data['guests'] ?? null,
            ignoreReservationId: $data['ignore_reservation_id'] ?? null,
        ));

        return response()->json($result->toArray());
    }

    /**
     * Set per-date rates and restrictions across a range.
     *
     * A single call covers the common operator action — "close arrivals every
     * Saturday in July and set a five-night minimum" — without the client
     * issuing one request per day.
     */
    public function updateDays(Request $request, Listing $listing): JsonResponse
    {
        $this->authorize('update', $listing);
        $this->authorize('calendar.update');

        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            // 0 = Sunday. Omitted means every day in the range.
            'days_of_week' => ['sometimes', 'array'],
            'days_of_week.*' => ['integer', 'between:0,6'],

            'rate_override' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'minimum_nights' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
            'maximum_nights' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'closed_to_arrival' => ['sometimes', 'boolean'],
            'closed_to_departure' => ['sometimes', 'boolean'],
            'is_blocked' => ['sometimes', 'boolean'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        [$from, $to] = $this->window($data['from'], $data['to'], inclusive: true);

        // A night that is over stays as it was sold: the grid shows past
        // nights read-only, and the server keeps them so for every caller.
        $firstOpen = $this->overBefore($listing, $this->bounds());

        if ($from->toDateString() < $firstOpen) {
            throw ValidationException::withMessages(['from' => sprintf(
                'Nights before %s are over and stay as they were: past nights are read-only. Start the change on %s or later.',
                $firstOpen,
                $firstOpen,
            )]);
        }

        $attributes = array_intersect_key($data, array_flip([
            'rate_override', 'minimum_nights', 'maximum_nights',
            'closed_to_arrival', 'closed_to_departure', 'is_blocked', 'note',
        ]));

        if ($attributes === []) {
            return response()->json(['message' => 'No changes were supplied.'], 422);
        }

        // The property's minimum nightly price (Manage > Pricing) is a hard
        // floor. A manual price below it is refused rather than kept, so a
        // mistyped zero cannot sell a night for nothing; somebody who means
        // it lowers the minimum first. A manual price already below it
        // predates the floor and is left exactly as a person set it.
        if (($attributes['rate_override'] ?? null) !== null) {
            $refusal = PropertyPricing::refusalFor(
                PropertyPricing::forListing($listing),
                (int) $attributes['rate_override'],
                $listing->currency,
            );

            if ($refusal !== null) {
                throw ValidationException::withMessages(['rate_override' => $refusal]);
            }
        }

        $daysOfWeek = $data['days_of_week'] ?? null;
        $updated = 0;

        DB::transaction(function () use ($listing, $from, $to, $attributes, $daysOfWeek, &$updated): void {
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
                    'updated_by_id' => auth()->id(),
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
        // committed — never one per night. A season-long edit touches hundreds
        // of rows and is a single business act; per-row events would flood the
        // event store, the automation engine and every webhook subscriber with
        // hundreds of copies of one decision.
        //
        // Dispatched here rather than from a model hook because only the
        // request knows which columns the operator actually supplied, and that
        // is what decides whether the rates payload, the availability payload
        // or both have moved.
        if ($updated > 0) {
            CalendarDaysChanged::dispatch(
                $listing,
                $from->toDateString(),
                $to->toDateString(),
                CalendarDaysChanged::pushAffectedBy(array_keys($attributes)),
                array_keys($attributes),
            );
        }

        return response()->json([
            'message' => sprintf('%d date(s) updated.', $updated),
            'updated' => $updated,
        ]);
    }

    /**
     * Take dates off the market for something other than a booking.
     */
    public function storeBlock(Request $request): JsonResponse
    {
        $this->authorize('calendar.update');

        $data = $request->validate([
            'property_id' => ['required', 'string', 'exists:properties,id'],
            'unit_id' => ['sometimes', 'nullable', 'string', 'exists:units,id'],
            'kind' => ['required', Rule::in([
                CalendarBlock::KIND_OWNER_STAY, CalendarBlock::KIND_MAINTENANCE,
                CalendarBlock::KIND_CLEANING, CalendarBlock::KIND_MANUAL,
                CalendarBlock::KIND_RENOVATION, CalendarBlock::KIND_HOLD,
            ])],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'title' => ['sometimes', 'nullable', 'string', 'max:160'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'owner_id' => ['sometimes', 'nullable', 'string', 'exists:owners,id'],
        ]);

        $property = Property::query()->findOrFail($data['property_id']);
        $this->authorize('view', $property);

        // Blocking dates that are already sold would hide a real booking from
        // the calendar, so it is refused with the specific conflict named.
        $conflicts = Reservation::query()
            ->where('property_id', $property->getKey())
            ->blocking()
            ->overlapping($data['start_date'], $data['end_date'])
            ->when(! empty($data['unit_id']), fn ($q) => $q->where('unit_id', $data['unit_id']))
            ->get(['id', 'confirmation_code', 'check_in_date', 'check_out_date']);

        if ($conflicts->isNotEmpty()) {
            return response()->json([
                'message' => 'Those dates already have reservations.',
                'conflicts' => $conflicts->map(fn (Reservation $r): array => [
                    'id' => $r->getKey(),
                    'confirmation_code' => $r->confirmation_code,
                    'check_in_date' => $r->check_in_date->toDateString(),
                    'check_out_date' => $r->check_out_date->toDateString(),
                ])->all(),
            ], 409);
        }

        $block = CalendarBlock::query()->create($data + [
            'organization_id' => $property->organization_id,
            'created_by_id' => auth()->id(),
        ]);

        CalendarBlockChanged::dispatch($block, CalendarBlockChanged::ACTION_CREATED);

        return response()->json(['data' => $this->presentBlock($block)], 201);
    }

    public function destroyBlock(CalendarBlock $block): JsonResponse
    {
        $this->authorize('calendar.update');
        $this->authorize('view', $block->property);

        $block->delete();

        // After the delete, while the model is still in memory: its dates are
        // the nights that just became sellable again, and that is the more
        // urgent direction of the two. Reading them off a deleted row later
        // would not be possible.
        CalendarBlockChanged::dispatch($block, CalendarBlockChanged::ACTION_REMOVED);

        return response()->json(['message' => 'Block removed.']);
    }

    // ------------------------------------------------------------------

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function window(string $from, string $to, bool $inclusive = false): array
    {
        $start = CarbonImmutable::parse($from)->startOfDay();
        $end = CarbonImmutable::parse($to)->startOfDay();

        $limit = $start->addDays(self::MAX_DAYS);

        if ($end > $limit) {
            $end = $limit;
        }

        return [$start, $inclusive ? $end : $end];
    }

    /**
     * The listings a calendar of these nights draws a row for.
     *
     * Everything but archived — drafts included. This used to be published
     * and paused only, which put the calendar and the booking engine into
     * disagreement about what counts as inventory. The engine sells a draft
     * listing quite happily, because a booking taken by hand is legitimate
     * before anything is on sale; the calendar then showed no row for it at
     * all, so a stay that existed and was paid for appeared nowhere.
     *
     * That is worse than a missing feature. A person reading the calendar
     * sees those nights as free and sells them again. The engine would
     * refuse the clash — availability is computed, not read off this
     * screen — but only after somebody has promised the dates to a guest.
     *
     * Archived listings stay visible while a booking occupies this window.
     * Retirement must not hide a real imported stay.
     *
     * @param  list<string>|null  $restricted
     * @param  array<string, mixed>  $filters
     * @return Builder<Listing>
     */
    private function visibleListings(CarbonImmutable $from, CarbonImmutable $to, ?array $restricted, array $filters): Builder
    {
        return Listing::query()
            ->where(fn ($q) => $q->where('status', '!=', 'archived')
                // A room synced from Hostex keeps its calendar when its only
                // listing is archived. Once another listing has taken its
                // place, the archived one is the same room twice.
                ->orWhere(fn ($archived) => $archived
                    ->whereHas('property', fn ($p) => $p->whereNotNull('settings->hostex->availability'))
                    ->whereDoesntHave('property.listings', fn ($l) => $l->where('status', '!=', 'archived')))
                ->orWhereIn('id', Reservation::query()->blocking()
                    ->overlapping($from->toDateString(), $to->toDateString())->select('listing_id')))
            ->when($restricted !== null, fn ($q) => $q->whereIn('property_id', $restricted))
            ->when(! empty($filters['property_ids']), fn ($q) => $q->whereIn('property_id', $filters['property_ids']))
            ->when(! empty($filters['listing_ids']), fn ($q) => $q->whereIn('id', $filters['listing_ids']))
            ->when(! empty($filters['portfolio_id']), fn ($q) => $q->whereHas(
                'property',
                fn ($p) => $p->where('portfolio_id', $filters['portfolio_id']),
            ));
    }

    /** How far the calendar reaches, from the organization's today. */
    private function bounds(): CalendarBounds
    {
        return CalendarBounds::for($this->organizationOrNull()?->timezone);
    }

    /**
     * The first night of a listing that is not over yet. A night is over
     * once it has passed on both the organization's clock, which the screen
     * reads "today" from, and the property's own: a property behind the
     * office still sells tonight for a few hours after the office's
     * midnight, and is not locked before it has finished selling.
     */
    private function overBefore(Listing $listing, CalendarBounds $bounds): string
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
     * What each booking was sold at, night by night, for the bookings on
     * past nights: one read for the whole grid.
     *
     * @param  list<string>  $reservationIds
     * @return array<string, array<string, array{amount: int, currency: string}>> reservation => date => rate
     */
    private function bookedRates(array $reservationIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rates = [];

        foreach (array_chunk($reservationIds, 1000) as $chunk) {
            ReservationNight::query()
                ->whereIn('reservation_id', $chunk)
                ->where('stay_date', '>=', $from->toDateString())
                ->where('stay_date', '<', $to->toDateString())
                ->get(['reservation_id', 'stay_date', 'rate_amount', 'currency'])
                ->each(function (ReservationNight $night) use (&$rates): void {
                    $rates[(string) $night->reservation_id][$night->stay_date->toDateString()] = [
                        'amount' => (int) $night->rate_amount,
                        'currency' => (string) $night->currency,
                    ];
                });
        }

        return $rates;
    }

    /**
     * A night that is over, with the price that was in effect where Habitat
     * kept one. Read-only: nobody sells or reprices a night that has gone.
     *
     * @param  array<string, array<string, array{amount: int, currency: string}>>  $booked
     * @return array<string, mixed>
     */
    private function pastDay(DayAvailability $day, Listing $listing, array $booked): array
    {
        $rate = null;
        $source = null;

        // A night one booking held: what that guest paid for it. With more
        // than one (rooms of a type), there is no single price to show.
        if (count($day->reservationIds) === 1) {
            $sold = $booked[$day->reservationIds[0]][$day->date] ?? null;

            if ($sold !== null && $sold['currency'] === $listing->currency) {
                $rate = $sold['amount'];
                $source = 'booked';
            }
        }

        if ($rate === null && $day->rateOverride !== null) {
            $rate = $day->rateOverride;
            $source = 'manual';
        }

        return $day->toArray() + [
            'rate' => $rate,
            'past' => true,
            'rate_source' => $source,
        ];
    }

    /**
     * @param  list<DayAvailability>  $days
     * @return array<string, mixed>
     */
    private function summarise(array $days): array
    {
        $total = count($days);

        if ($total === 0) {
            return ['nights' => 0, 'sold' => 0, 'occupancy_rate' => 0.0];
        }

        $sold = 0;
        $blocked = 0;

        foreach ($days as $day) {
            $sold += $day->soldUnits;
            $blocked += $day->blockedUnits;
        }

        $capacity = $days[0]->totalUnits * $total;

        return [
            'nights' => $total,
            'sold' => $sold,
            'blocked' => $blocked,
            'occupancy_rate' => $capacity > 0 ? round(($sold / $capacity) * 100, 2) : 0.0,
        ];
    }

    /**
     * @param  list<string>  $propertyIds
     * @return list<array<string, mixed>>
     */
    private function reservationsIn(array $propertyIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($propertyIds === []) {
            return [];
        }

        return Reservation::query()
            ->with('guest:id,display_name')
            ->whereIn('property_id', $propertyIds)
            ->blocking()
            ->overlapping($from->toDateString(), $to->toDateString())
            ->get()
            ->map(fn (Reservation $r): array => [
                'id' => $r->getKey(),
                'confirmation_code' => $r->confirmation_code,
                'property_id' => $r->property_id,
                'display_reference' => $r->external_confirmation_code ?? $r->external_reservation_id ?? $r->confirmation_code,
                'listing_id' => $r->listing_id,
                'unit_id' => $r->unit_id,
                'status' => $r->status->value,
                'status_colour' => $r->status->colour(),
                'guest_name' => $r->guest?->display_name,
                'check_in_date' => $r->check_in_date->toDateString(),
                'check_out_date' => $r->check_out_date->toDateString(),
                'nights' => (int) $r->nights,
                'guests' => $r->guestCounts()['total'],
                'source' => $r->source,
                // Where the guest booked: the website, Airbnb, by hand.
                'channel' => $r->bookingChannel(),
                'channel_name' => $r->bookingChannelName(),
                'balance_due' => $r->balance_due === null ? null : (int) $r->balance_due,
                'currency' => $r->currency === 'XXX' ? null : $r->currency,
            ])->all();
    }

    /**
     * @param  list<string>  $propertyIds
     * @return list<array<string, mixed>>
     */
    private function blocksIn(array $propertyIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($propertyIds === []) {
            return [];
        }

        return CalendarBlock::query()
            ->whereIn('property_id', $propertyIds)
            ->overlapping($from->toDateString(), $to->toDateString())
            ->get()
            ->map(fn (CalendarBlock $b): array => $this->presentBlock($b))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function presentBlock(CalendarBlock $block): array
    {
        return [
            'id' => $block->getKey(),
            'property_id' => $block->property_id,
            'unit_id' => $block->unit_id,
            'kind' => $block->kind,
            'label' => $block->label(),
            'start_date' => $block->start_date->toDateString(),
            'end_date' => $block->end_date->toDateString(),
            'nights' => $block->nights(),
            'notes' => $block->notes,
            'owner_id' => $block->owner_id,
            'source' => $block->source,
        ];
    }
}
