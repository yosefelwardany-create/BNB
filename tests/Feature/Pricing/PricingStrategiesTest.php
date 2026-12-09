<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Listings\Models\Listing;
use App\Domain\Pricing\DataObjects\PlannedNight;
use App\Domain\Pricing\Models\PricingRule;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\AutomaticPricing;
use App\Domain\Pricing\Strategies\StrategyCatalogue;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Services\ReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What each strategy proposes, read through the plan the Pricing page and
 * the recompute share. Suggest only throughout, so nothing here writes.
 */
class PricingStrategiesTest extends TestCase
{
    use RefreshDatabase;

    private AutomaticPricing $pricing;

    private Property $property;

    private Listing $listing;

    private CarbonImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();

        $organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'UTC']);

        $this->property = Property::factory()->active()->inTimezone('UTC', 'EUR')->create([
            'organization_id' => $organization->getKey(),
            'base_rate' => 10000,
            'cleaning_fee' => 0,
            'max_occupancy' => 4,
        ]);

        $this->listing = Listing::factory()->published()->create([
            'organization_id' => $organization->getKey(),
            'property_id' => $this->property->getKey(),
            'currency' => 'EUR',
            'minimum_nights' => 1,
        ]);

        $this->pricing = $this->app->make(AutomaticPricing::class);
        $this->today = $this->pricing->localToday($this->property);
    }

    public function test_last_minute_decay_steps_down_the_first_unbooked_run_and_stops_at_a_booked_night(): void
    {
        // Nights 0 to 7 free, 8 and 9 booked, 10 onwards free again.
        $this->book(8, 10);

        $nights = $this->plan($this->settings(), 14);

        $this->assertSame(
            [-500, -500, -500, -1000, -1500, -2000, -2500, -3000],
            array_map(fn (PlannedNight $n): int => $n->basisPoints, array_slice($nights, 0, 8)),
        );
        $this->assertSame(
            [9500, 9500, 9500, 9000, 8500, 8000, 7500, 7000],
            array_map(fn (PlannedNight $n): int => $n->proposed->minorUnits, array_slice($nights, 0, 8)),
        );

        // The booked nights and every night after the run are untouched.
        foreach (array_slice($nights, 8) as $night) {
            $this->assertSame(0, $night->targetBasisPoints(), $night->date);
            $this->assertSame(10000, $night->proposed->minorUnits, $night->date);
        }
    }

    public function test_the_last_step_repeats_and_the_window_ends_the_run(): void
    {
        $nights = $this->plan($this->settings([
            'last_minute_decay' => ['enabled' => true, 'window_days' => 6, 'steps_percent' => [5, 5, 5, 10, 15]],
        ]), 10);

        $this->assertSame(
            [-500, -500, -500, -1000, -1500, -1500, 0, 0, 0, 0],
            array_map(fn (PlannedNight $n): int => $n->targetBasisPoints(), $nights),
        );
    }

    public function test_the_run_starts_at_the_first_unbooked_night_and_restores_when_the_days_move(): void
    {
        // Tonight and tomorrow are booked: the run starts the night after.
        $this->book(0, 2);

        $nights = $this->plan($this->settings(), 6);

        $this->assertSame([0, 0, -500, -500, -500, -1000], array_map(fn (PlannedNight $n): int => $n->targetBasisPoints(), $nights));

        // A day later the first free night is a step further along: each
        // night's step follows from the run, not from a stored countdown.
        $this->travelTo($this->today->addDay()->setTime(9, 0));
        $later = $this->pricing->plan($this->property, $this->settings(), $this->listing->fresh(['property', 'unitType', 'unit']), $this->today->addDay(), 5)['nights'];

        $this->assertSame([0, -500, -500, -500, -1000], array_map(fn (PlannedNight $n): int => $n->targetBasisPoints(), $later));
    }

    public function test_gap_and_orphan_nights_are_discounted_by_their_own_kinds(): void
    {
        // A single free night (20) between two stays, and a two-night gap (24, 25).
        $this->book(18, 20);
        $this->book(21, 24);
        $this->book(26, 28);

        $nights = $this->keyed($this->plan($this->settings([
            'last_minute_decay' => ['enabled' => false],
            'gap_fill' => ['enabled' => true, 'max_gap_nights' => 3, 'gap_percent' => 10, 'orphan_percent' => 20],
        ]), 30));

        $orphan = $nights[$this->day(20)];
        $this->assertSame(-2000, $orphan->basisPoints);
        $this->assertSame(PricingRule::KIND_ORPHAN_NIGHT, $orphan->adjustments[0]->kind);

        foreach ([24, 25] as $offset) {
            $this->assertSame(-1000, $nights[$this->day($offset)]->basisPoints);
            $this->assertSame(PricingRule::KIND_GAP_NIGHT, $nights[$this->day($offset)]->adjustments[0]->kind);
        }

        // Open-ended free nights are not a gap.
        $this->assertSame(0, $nights[$this->day(17)]->basisPoints);
        $this->assertSame(0, $nights[$this->day(29)]->basisPoints);
    }

    public function test_weekend_far_out_and_seasonal_strategies_multiply(): void
    {
        $settings = $this->settings([
            'last_minute_decay' => ['enabled' => false],
            'weekday_premiums' => ['enabled' => true, 'weekend_days' => [5, 6], 'weekend_percent' => 10, 'weekday_percent' => 0],
            'early_booking' => ['enabled' => true, 'days_ahead' => 60, 'percent' => 10],
            'seasonal' => ['enabled' => true, 'windows' => [[
                'name' => 'Festival week',
                'from' => $this->day(70),
                'to' => $this->day(76),
                'percent' => 20,
            ]]],
        ]);

        $nights = $this->keyed($this->plan($settings, 90));

        // A Saturday inside the festival and more than 60 days out:
        // 1.10 × 1.10 × 1.20 = 1.452.
        $saturday = $this->today->addDays(70);
        while ($saturday->dayOfWeek !== 6) {
            $saturday = $saturday->addDay();
        }
        $this->assertSame(4520, $nights[$saturday->toDateString()]->basisPoints);
        $this->assertSame(14520, $nights[$saturday->toDateString()]->proposed->minorUnits);

        // A weekday soon: nothing.
        $weekday = $this->today->addDays(10);
        while (in_array($weekday->dayOfWeek, [5, 6], true)) {
            $weekday = $weekday->addDay();
        }
        $this->assertSame(0, $nights[$weekday->toDateString()]->basisPoints);
    }

    public function test_fill_strategies_do_not_stack_the_deepest_discount_stands(): void
    {
        // Night 1 is an orphan inside the decay window.
        $this->book(0, 1);
        $this->book(2, 4);

        $nights = $this->keyed($this->plan($this->settings([
            'gap_fill' => ['enabled' => true, 'orphan_percent' => 20],
        ]), 5));

        $this->assertSame(-2000, $nights[$this->day(1)]->basisPoints);
        $this->assertCount(1, $nights[$this->day(1)]->adjustments);
    }

    public function test_a_night_with_a_manual_price_is_untouched_by_every_strategy(): void
    {
        $this->book(20, 21);
        $this->book(22, 24);

        CalendarDay::query()->create([
            'organization_id' => $this->property->organization_id,
            'listing_id' => $this->listing->getKey(),
            'calendar_date' => $this->day(2),
            'rate_override' => 12345,
        ]);
        CalendarDay::query()->create([
            'organization_id' => $this->property->organization_id,
            'listing_id' => $this->listing->getKey(),
            'calendar_date' => $this->day(21),
            'rate_override' => 15000,
        ]);

        $all = [];
        foreach (StrategyCatalogue::ORDER as $key) {
            $all[$key] = ['enabled' => true];
        }
        $all['seasonal']['windows'] = [['name' => 'All year', 'from' => $this->day(0), 'to' => $this->day(60), 'percent' => -40]];

        $nights = $this->keyed($this->plan($this->settings($all, minimum: 9000), 30));

        foreach ([2 => 12345, 21 => 15000] as $offset => $price) {
            $night = $nights[$this->day($offset)];
            $this->assertSame(0, $night->targetBasisPoints());
            $this->assertSame($price, $night->proposed->minorUnits);
            $this->assertFalse($night->changes());
            $this->assertSame([], $night->toArray()['strategies']);
        }
    }

    public function test_off_shows_no_adjustment_in_the_table(): void
    {
        $settings = PropertyPricing::for($this->property);

        $table = $this->pricing->table($this->property, $settings, $this->listing);

        $this->assertCount(AutomaticPricing::TABLE_NIGHTS, $table['nights']);
        $this->assertSame([0], array_values(array_unique(array_column($table['nights'], 'adjustment_basis_points'))));
    }

    public function test_a_property_without_settings_is_off_with_no_floor(): void
    {
        $settings = PropertyPricing::for($this->property);

        $this->assertFalse($settings->exists);
        $this->assertSame(PropertyPricing::MODE_OFF, $settings->mode);
        $this->assertNull($settings->floor());
    }

    /**
     * @return list<PlannedNight>
     */
    private function plan(PropertyPricing $settings, int $days): array
    {
        $listing = $this->listing->fresh(['property', 'unitType', 'unit']);

        return $this->pricing->plan($this->property, $settings, $listing, $this->today, $days)['nights'];
    }

    /**
     * @param  list<PlannedNight>  $nights
     * @return array<string, PlannedNight>
     */
    private function keyed(array $nights): array
    {
        $keyed = [];

        foreach ($nights as $night) {
            $keyed[$night->date] = $night;
        }

        return $keyed;
    }

    private function settings(array $strategies = [], ?int $minimum = null): PropertyPricing
    {
        $settings = PropertyPricing::for($this->property);
        $settings->forceFill([
            'mode' => PropertyPricing::MODE_SUGGEST,
            'strategies' => $strategies,
            'minimum_nightly_rate' => $minimum,
        ])->save();

        return $settings->fresh();
    }

    private function day(int $offset): string
    {
        return $this->today->addDays($offset)->toDateString();
    }

    private function book(int $inDays, int $outDays): void
    {
        $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $this->listing,
            checkIn: $this->today->addDays($inDays),
            checkOut: $this->today->addDays($outDays),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: [
                'first_name' => 'Test',
                'last_name' => 'Guest',
                'email' => 'guest-'.uniqid().'@example.test',
            ],
            bookedAt: $this->today,
        ));
    }
}
