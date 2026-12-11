<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\DataObjects\PlannedNight;
use App\Domain\Pricing\Models\AutomaticNightRate;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\AutomaticPricing;
use App\Domain\Pricing\Strategies\StrategyCatalogue;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Each strategy card's calendar strip: the next fourteen nights with that
 * strategy alone, on or off, as the live preview's same request returns it.
 *
 * The strip has to show exactly what saving that strategy on its own would
 * charge, so it is checked against {@see AutomaticPricing::plan()} given
 * settings with only that strategy switched on: the floor clamp, booked
 * nights and manual prices included. And it is still a preview: nothing is
 * written, logged, marked or queued.
 */
class StrategyNightsPreviewTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private Listing $listing;

    private ChannelListing $mapping;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        config(['queue.default' => 'database', 'pms.channels.push_delay_seconds' => 5]);

        $this->organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'UTC']);
        $this->manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);

        $this->property = Property::factory()->active()->inTimezone('UTC', 'EUR')->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Harbour Flat',
            'base_rate' => 10000,
            'cleaning_fee' => 0,
            'max_occupancy' => 4,
        ]);

        $this->listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'currency' => 'EUR',
            'minimum_nights' => 1,
        ]);

        $this->mapping = $this->mappingFor($this->listing);
    }

    public function test_each_card_gets_fourteen_nights_with_its_strategy_alone_on_or_off(): void
    {
        $this->calendar();
        $this->actingAsUser($this->manager, $this->organization);

        $strips = $this->getJson($this->url($this->typed()))->assertOk()->json('data.strategies');

        $this->assertSame(StrategyCatalogue::ORDER, array_keys($strips));

        foreach ($strips as $key => $strip) {
            $this->assertCount(14, $strip['nights'], $key);
            $this->assertSame($this->day(0), $strip['nights'][0]['date'], $key);
        }

        // As typed: on or off is reported, and an off strategy still shows
        // what it would do.
        $this->assertTrue($strips['last_minute_decay']['enabled']);
        $this->assertTrue($strips['gap_fill']['enabled']);
        $this->assertFalse($strips['seasonal']['enabled']);
        $this->assertFalse($strips['early_booking']['enabled']);

        $decay = collect($strips['last_minute_decay']['nights'])->keyBy('date');
        // Night 0 drops 5% on its own.
        $this->assertSame(9500, $decay[$this->day(0)]['price']['amount']);
        $this->assertSame(10000, $decay[$this->day(0)]['base']['amount']);
        $this->assertSame(-500, $decay[$this->day(0)]['change']['amount']);
        $this->assertSame(-500, $decay[$this->day(0)]['change_basis_points']);
        $this->assertSame(-500, $decay[$this->day(0)]['basis_points']);
        $this->assertSame('Last-minute decay', $decay[$this->day(0)]['label']);
        // Night 2 would drop 15% and the floor holds it at 90.
        $this->assertSame(9000, $decay[$this->day(2)]['price']['amount']);
        $this->assertTrue($decay[$this->day(2)]['floor_applied']);
        $this->assertSame(-1000, $decay[$this->day(2)]['change']['amount']);
        $this->assertSame(-1000, $decay[$this->day(2)]['change_basis_points']);
        // Booked: marked, and no change.
        $this->assertFalse($decay[$this->day(4)]['available']);
        $this->assertSame(0, $decay[$this->day(4)]['change']['amount']);
        // The run ended at the booking, so the orphan night is left alone.
        $this->assertSame(10000, $decay[$this->day(5)]['price']['amount']);
        // The manual price is the price, marked, with no change.
        $this->assertTrue($decay[$this->day(9)]['manual']);
        $this->assertSame(15000, $decay[$this->day(9)]['price']['amount']);
        $this->assertSame(0, $decay[$this->day(9)]['change']['amount']);
        $this->assertNull($decay[$this->day(9)]['label']);

        $gap = collect($strips['gap_fill']['nights'])->keyBy('date');
        // The orphan night: 25% off, held at the floor.
        $this->assertSame(9000, $gap[$this->day(5)]['price']['amount']);
        $this->assertTrue($gap[$this->day(5)]['floor_applied']);
        $this->assertSame('Orphan night', $gap[$this->day(5)]['label']);
        // Tonight's stretch is not a gap.
        $this->assertSame(10000, $gap[$this->day(0)]['price']['amount']);
        $this->assertSame(0, $gap[$this->day(0)]['change']['amount']);

        $weekend = collect($strips['weekday_premiums']['nights'])->keyBy('date');
        $this->assertSame(12000, $weekend[$this->day(2)]['price']['amount']);
        $this->assertSame(2000, $weekend[$this->day(2)]['change_basis_points']);
        // A week later the same weekday has a manual price, which wins.
        $this->assertSame(15000, $weekend[$this->day(9)]['price']['amount']);

        // Switched off, and still worked out: what it would do.
        $seasonal = collect($strips['seasonal']['nights'])->keyBy('date');
        $this->assertSame(13000, $seasonal[$this->day(10)]['price']['amount']);
        $this->assertSame(10000, $seasonal[$this->day(0)]['price']['amount']);

        $early = collect($strips['early_booking']['nights'])->keyBy('date');
        $this->assertSame(10000, $early[$this->day(11)]['price']['amount']);
        $this->assertSame(11000, $early[$this->day(12)]['price']['amount']);
    }

    public function test_every_strip_is_what_the_plan_gives_with_only_that_strategy_on(): void
    {
        $this->calendar();
        $this->actingAsUser($this->manager, $this->organization);

        $typed = $this->typed();
        $strips = $this->getJson($this->url($typed))->assertOk()->json('data.strategies');

        $pricing = $this->app->make(AutomaticPricing::class);
        $config = StrategyCatalogue::normalise($typed['strategies']);

        foreach (StrategyCatalogue::ORDER as $key) {
            // Built here, apart from the preview: the same floor, and every
            // strategy off but this one.
            $alone = new PropertyPricing([
                'organization_id' => $this->organization->getKey(),
                'property_id' => $this->property->getKey(),
                'currency' => 'EUR',
                'mode' => PropertyPricing::MODE_OFF,
                'minimum_nightly_rate' => $typed['minimum_nightly_rate'],
                'strategies' => array_map(fn (array $strategy): array => ['enabled' => false] + $strategy, $config),
            ]);
            $alone->strategies = array_replace($alone->strategies, [$key => ['enabled' => true] + $config[$key]]);

            $plan = $pricing->plan($this->property, $alone, $this->listing, $this->today(), AutomaticPricing::TABLE_NIGHTS)['nights'];

            $expected = array_map(fn (PlannedNight $night): array => [
                'date' => $night->date,
                'available' => $night->available,
                'manual' => $night->override !== null,
                'base' => $night->base->minorUnits,
                'price' => $night->proposed->minorUnits,
                'floor_applied' => $night->floorApplies(),
                'basis_points' => $night->targetBasisPoints(),
            ], array_slice($plan, 0, 14));

            $actual = array_map(fn (array $night): array => [
                'date' => $night['date'],
                'available' => $night['available'],
                'manual' => $night['manual'],
                'base' => $night['base']['amount'],
                'price' => $night['price']['amount'],
                'floor_applied' => $night['floor_applied'],
                'basis_points' => $night['basis_points'],
            ], $strips[$key]['nights']);

            $this->assertSame($expected, $actual, $key);
        }
    }

    public function test_a_strip_is_what_the_table_shows_once_that_strategy_alone_is_saved(): void
    {
        $this->calendar();
        $this->actingAsUser($this->manager, $this->organization);

        $typed = $this->typed();
        $strip = $this->getJson($this->url($typed))->assertOk()->json('data.strategies.gap_fill.nights');

        // Gap fill alone, saved, in Suggest only.
        $alone = $typed;
        foreach (StrategyCatalogue::ORDER as $key) {
            $alone['strategies'][$key]['enabled'] = $key === 'gap_fill';
        }
        $this->putJson("/api/v1/pricing/properties/{$this->property->getKey()}", $alone + ['mode' => 'suggest'])->assertOk();

        $table = array_slice($this->getJson("/api/v1/pricing/properties/{$this->property->getKey()}")->assertOk()->json('data.nights'), 0, 14);

        $this->assertSame(
            array_map(fn (array $night): array => [$night['date'], $night['final']['amount']], $table),
            array_map(fn (array $night): array => [$night['date'], $night['price']['amount']], $strip),
        );
    }

    public function test_the_strips_write_and_push_nothing_while_automatic_is_on(): void
    {
        $this->calendar();
        $settings = PropertyPricing::for($this->property);
        $settings->forceFill(['mode' => PropertyPricing::MODE_AUTOMATIC, 'minimum_nightly_rate' => 9000])->save();
        $this->app->make(AutomaticPricing::class)->apply($this->property, AutomaticPricing::TRIGGER_MIDNIGHT);
        $this->clearDirty();
        Queue::fake();

        $this->assertGreaterThan(0, AutomaticNightRate::query()->count());
        $saved = PropertyPricing::query()->sole()->getAttributes();
        $before = $this->snapshot();

        $this->actingAsUser($this->manager, $this->organization);
        $strips = $this->getJson($this->url($this->typed()))->assertOk()->json('data.strategies');

        $this->assertCount(14, $strips['occupancy_pacing']['nights']);
        $this->assertSame($before, $this->snapshot(), 'The preview wrote nothing.');
        $this->assertSame($saved, PropertyPricing::query()->sole()->getAttributes(), 'The saved settings are untouched.');
        $this->assertFalse($this->mapping->fresh()->rates_dirty);
        $this->assertNull($this->mapping->fresh()->dirty_ranges);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_a_property_with_no_listing_to_price_has_no_strips(): void
    {
        $this->listing->forceFill(['currency' => 'USD'])->save();
        $this->actingAsUser($this->manager, $this->organization);

        $this->getJson($this->url($this->typed()))
            ->assertOk()
            ->assertJsonPath('data.strategies', []);
    }

    /**
     * Nights 4, 6 and 7 booked, so night 5 is an orphan between them and
     * the first unbooked run is nights 0 to 3; a manual price on night 9.
     */
    private function calendar(): void
    {
        $this->book(4, 5);
        $this->book(6, 8);
        CalendarDay::query()->create([
            'organization_id' => $this->organization->getKey(),
            'listing_id' => $this->listing->getKey(),
            'calendar_date' => $this->day(9),
            'rate_override' => 15000,
        ]);
        $this->clearDirty();
    }

    /**
     * Settings as a person might have them typed: a 90.00 minimum, decay
     * and gap fill on, a weekend premium on night 2's weekday, and a season
     * and a far-out surcharge switched off.
     *
     * @return array<string, mixed>
     */
    private function typed(): array
    {
        return [
            'minimum_nightly_rate' => 9000,
            'strategies' => [
                'seasonal' => ['enabled' => false, 'windows' => [[
                    'name' => 'Festival', 'from' => $this->day(10), 'to' => $this->day(11), 'percent' => 30,
                ]]],
                'weekday_premiums' => ['enabled' => true, 'weekend_days' => [$this->today()->addDays(2)->dayOfWeek], 'weekend_percent' => 20, 'weekday_percent' => 0],
                'early_booking' => ['enabled' => false, 'days_ahead' => 12, 'percent' => 10],
                'occupancy_pacing' => ['enabled' => false],
                'gap_fill' => ['enabled' => true, 'orphan_percent' => 25],
                'last_minute_decay' => ['enabled' => true, 'steps_percent' => [5, 10, 15]],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function url(array $settings): string
    {
        return "/api/v1/pricing/properties/{$this->property->getKey()}/draft-preview?settings=".rawurlencode((string) json_encode($settings));
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            'settings' => DB::table('property_pricing_settings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'night_rates' => DB::table('automatic_night_rates')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'changes' => DB::table('automatic_pricing_changes')->count(),
            'calendar' => DB::table('calendar_days')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'mappings' => DB::table('channel_listings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'jobs' => DB::table('jobs')->count(),
        ];
    }

    private function mappingFor(Listing $listing): ChannelListing
    {
        $account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'channex',
            'name' => 'Channex test',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['api_key' => 'test-key'],
            'sync_availability' => true,
            'sync_rates' => true,
        ]);

        return ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $account->getKey(),
            'listing_id' => $listing->getKey(),
            'property_id' => $listing->property_id,
            'external_listing_id' => 'aaaa0000-0000-4000-8000-000000000041',
            'external_name' => 'Test room',
            'is_active' => true,
            'metadata' => ['channex' => [
                'property_id' => 'cccc0000-0000-4000-8000-000000000041',
                'rate_plan_id' => 'bbbb0000-0000-4000-8000-000000000041',
                'currency' => 'EUR',
            ]],
        ]);
    }

    private function clearDirty(): void
    {
        $this->mapping->refresh()->forceFill([
            'rates_dirty' => false,
            'availability_dirty' => false,
            'dirty_from' => null,
            'dirty_to' => null,
            'dirty_ranges' => null,
        ])->save();
    }

    private function today(): CarbonImmutable
    {
        return $this->app->make(AutomaticPricing::class)->localToday($this->property);
    }

    private function day(int $offset): string
    {
        return $this->today()->addDays($offset)->toDateString();
    }

    private function book(int $inDays, int $outDays): void
    {
        $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $this->listing,
            checkIn: $this->today()->addDays($inDays),
            checkOut: $this->today()->addDays($outDays),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: [
                'first_name' => 'Marta',
                'last_name' => 'Example',
                'email' => 'marta-'.uniqid().'@example.com',
            ],
            bookedAt: $this->today(),
        ));
    }
}
