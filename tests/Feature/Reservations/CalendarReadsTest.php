<?php

declare(strict_types=1);

namespace Tests\Feature\Reservations;

use App\Domain\Availability\Models\CalendarBlock;
use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Availability\Services\AvailabilityEngine;
use App\Domain\Guests\Models\Guest;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\Models\PricingRule;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\PricingEngine;
use App\Domain\Properties\Models\Portfolio;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\Unit;
use App\Domain\Properties\Models\UnitType;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The calendar reads each kind of row once for the whole screen, not once
 * per listing: on a database a continent away every read costs a round trip,
 * and a portfolio of twenty rooms made the screen take seconds. Reading in
 * bulk must not change a single cell, so the batched grid is compared with
 * what the engines say for each listing on its own.
 */
class CalendarReadsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);
        $this->admin = $this->createUser($this->organization);
    }

    public function test_the_calendar_reads_the_same_number_of_times_however_many_listings_it_shows(): void
    {
        $this->wholeProperty();
        $this->multiUnitProperty();
        $few = $this->countReads();

        $this->wholeProperty();
        $this->wholeProperty();
        $this->multiUnitProperty();
        $many = $this->countReads();

        $this->assertSame($few, $many, "The calendar read {$few} times for 3 listings and {$many} times for 7.");
    }

    public function test_reading_in_bulk_changes_no_cell(): void
    {
        $this->wholeProperty();
        $this->wholeProperty();
        $this->multiUnitProperty();

        [$from, $to] = $this->window();

        $grid = $this->actingAsUser($this->admin, $this->organization)
            ->getJson("/api/v1/calendar?from={$from->toDateString()}&to={$to->toDateString()}")
            ->assertOk()
            ->json('listings');

        $this->assertCount(4, $grid);

        $availability = $this->app->make(AvailabilityEngine::class);
        $pricing = $this->app->make(PricingEngine::class);

        foreach ($grid as $row) {
            $listing = Listing::query()->with(['property', 'unitType', 'unit'])->findOrFail($row['listing_id']);
            $rates = $pricing->rateCalendar($listing, $from, $to->addDay());

            $expected = array_map(fn ($day): array => $day->toArray() + [
                'rate' => isset($rates[$day->date]) ? $rates[$day->date]->minorUnits : null,
            ], $availability->calendar($listing, $from, $to));

            $this->assertEquals($expected, $row['days'], "Listing {$listing->name} differs when read in bulk.");
        }

        // The fixtures are not trivially empty: something is sold, blocked,
        // overridden and repriced somewhere in the window.
        $days = collect($grid)->flatMap(fn (array $row) => $row['days']);
        $this->assertTrue($days->contains(fn (array $d): bool => $d['sold_units'] > 0));
        $this->assertTrue($days->contains(fn (array $d): bool => $d['blocked_units'] > 0));
        $this->assertTrue($days->contains(fn (array $d): bool => $d['rate_override'] !== null));
        $this->assertTrue($days->contains(fn (array $d): bool => $d['rate'] === 9000));
    }

    public function test_picking_a_listings_rules_from_all_of_them_agrees_with_reading_its_own(): void
    {
        $this->wholeProperty();
        $this->multiUnitProperty();
        $portfolio = Portfolio::factory()->create(['organization_id' => $this->organization->getKey()]);
        $inPortfolio = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'portfolio_id' => $portfolio->getKey()]);
        $this->listing($inPortfolio);

        $rule = fn (array $scope, bool $active = true) => PricingRule::query()->create($scope + [
            'organization_id' => $this->organization->getKey(),
            'name' => 'Rule '.Str::random(4),
            'kind' => PricingRule::KIND_CUSTOM,
            'adjustment_type' => PricingRule::ADJUST_DECREASE_PERCENT,
            'adjustment_value' => 500,
            'priority' => random_int(1, 5),
            'is_active' => $active,
        ]);
        $rule([]);
        $rule([], active: false);
        $rule(['portfolio_id' => $portfolio->getKey()]);
        $rule(['unit_type_id' => UnitType::query()->value('id')]);
        $rule(['property_id' => $inPortfolio->getKey(), 'portfolio_id' => $portfolio->getKey()]);

        $all = PricingRule::query()->active()->orderBy('priority')->orderBy('id')->get();

        foreach (Listing::query()->with('property')->get() as $listing) {
            $this->assertSame(
                PricingRule::query()->applicableTo($listing)->pluck('id')->map(fn ($id): string => (string) $id)->all(),
                $all->filter(fn (PricingRule $r): bool => $r->couldApplyTo($listing))->pluck('id')->map(fn ($id): string => (string) $id)->values()->all(),
                "Rules picked for {$listing->name} differ from the ones its own query reads.",
            );
        }
    }

    private function countReads(): int
    {
        [$from, $to] = $this->window();
        $url = "/api/v1/calendar?from={$from->toDateString()}&to={$to->toDateString()}";

        // Once to warm what any request warms (the member's permissions).
        $this->actingAsUser($this->admin, $this->organization)->getJson($url)->assertOk();

        $this->app['auth']->forgetGuards();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAsUser($this->admin, $this->organization)->getJson($url)->assertOk();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function window(): array
    {
        $from = CarbonImmutable::today();

        return [$from, $from->addDays(30)];
    }

    /**
     * A house let whole: one stay, one owner block, one manual price, a
     * discount and a minimum nightly price that catches it.
     */
    private function wholeProperty(): void
    {
        $property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'currency' => 'EUR',
            'base_rate' => 12000,
        ]);
        $listing = $this->listing($property);

        $this->stay($listing, 3, 6);
        $this->block($property, null, 10, 12);
        $this->override($listing, 15, 20000);
        $this->rule($property, null, 'Quiet week', 2500);

        $pricing = PropertyPricing::for($property);
        $pricing->forceFill(['mode' => PropertyPricing::MODE_OFF, 'currency' => 'EUR', 'minimum_nightly_rate' => 9000])->save();
    }

    /**
     * A building of rooms: one listing sells a room type, another one room,
     * with a stay in a room and a block on the other.
     */
    private function multiUnitProperty(): void
    {
        $property = Property::factory()->active()->multiUnit(2)->create([
            'organization_id' => $this->organization->getKey(),
            'currency' => 'EUR',
            'base_rate' => 15000,
        ]);
        $type = UnitType::factory()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $property->getKey()]);
        $units = collect(range(1, 2))->map(fn (int $n): Unit => Unit::factory()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'unit_type_id' => $type->getKey(),
        ]));

        $byType = $this->listing($property, ['unit_type_id' => $type->getKey()]);
        $byRoom = $this->listing($property, ['unit_id' => $units[0]->getKey(), 'unit_type_id' => $type->getKey()]);

        $this->stay($byRoom, 2, 4, $units[0]);
        $this->block($property, $units[1], 7, 9);
        $this->rule($property, $byType, 'Room type promotion', 1000);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function listing(Property $property, array $attributes = []): Listing
    {
        return Listing::factory()->published()->create($attributes + [
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'EUR',
            'name' => 'Listing '.Str::upper(Str::random(5)),
        ]);
    }

    private function stay(Listing $listing, int $in, int $out, ?Unit $unit = null): void
    {
        $guest = Guest::query()->create(['organization_id' => $this->organization->getKey(), 'first_name' => 'Test', 'last_name' => 'Guest']);

        Reservation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $listing->property_id,
            'listing_id' => $listing->getKey(),
            'unit_id' => $unit?->getKey(),
            'guest_id' => $guest->getKey(),
            'source' => 'direct',
            'confirmation_code' => 'T-'.Str::upper(Str::random(8)),
            'status' => 'confirmed',
            'check_in_date' => CarbonImmutable::today()->addDays($in)->toDateString(),
            'check_out_date' => CarbonImmutable::today()->addDays($out)->toDateString(),
            'nights' => $out - $in,
            'adults' => 2,
            'currency' => 'EUR',
        ]);
    }

    private function block(Property $property, ?Unit $unit, int $start, int $end): void
    {
        CalendarBlock::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'unit_id' => $unit?->getKey(),
            'kind' => CalendarBlock::KIND_OWNER_STAY,
            'start_date' => CarbonImmutable::today()->addDays($start)->toDateString(),
            'end_date' => CarbonImmutable::today()->addDays($end)->toDateString(),
        ]);
    }

    private function override(Listing $listing, int $day, int $rate): void
    {
        CalendarDay::query()->create([
            'organization_id' => $this->organization->getKey(),
            'listing_id' => $listing->getKey(),
            'calendar_date' => CarbonImmutable::today()->addDays($day)->toDateString(),
            'rate_override' => $rate,
        ]);
    }

    private function rule(Property $property, ?Listing $listing, string $name, int $percentOff): void
    {
        PricingRule::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'listing_id' => $listing?->getKey(),
            'name' => $name,
            'kind' => PricingRule::KIND_CUSTOM,
            'adjustment_type' => PricingRule::ADJUST_DECREASE_PERCENT,
            'adjustment_value' => $percentOff,
            'priority' => 10,
        ]);
    }
}
