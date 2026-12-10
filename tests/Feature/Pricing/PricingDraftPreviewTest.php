<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\Models\AutomaticNightRate;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\AutomaticPricing;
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
 * The Pricing page's live preview of settings nobody has saved yet.
 *
 * It must price the nights exactly as the page's table does once the same
 * settings are saved, and it must change nothing on the way: no settings
 * row, no stored adjustment, no change logged, no channel marked and no push
 * queued, whatever the mode.
 */
class PricingDraftPreviewTest extends TestCase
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

        // Nothing reaches a channel: any HTTP call fails the test.
        Http::preventStrayRequests();
        Http::fake();

        // A real queue, faked, so a push asked for would be seen.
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

    public function test_it_prices_unsaved_settings_exactly_as_the_table_does_once_they_are_saved(): void
    {
        // Nights 4, 6 and 7 booked, so night 5 is an orphan between them and
        // the first unbooked run is nights 0 to 3; a manual price on night 9.
        $this->book(4, 5);
        $this->book(6, 8);
        CalendarDay::query()->create([
            'organization_id' => $this->organization->getKey(),
            'listing_id' => $this->listing->getKey(),
            'calendar_date' => $this->day(9),
            'rate_override' => 15000,
        ]);
        $this->clearDirty();
        Queue::fake();

        // The "weekend" is night 5's weekday only, so nights 0 to 3 carry
        // the decay alone whatever day the test runs on.
        $weekend = $this->today()->addDays(5)->dayOfWeek;

        $settings = [
            'minimum_nightly_rate' => 9000,
            'fixed_costs_per_night' => 6000,
            'strategies' => [
                'weekday_premiums' => ['enabled' => true, 'weekend_days' => [$weekend], 'weekend_percent' => 20],
                'gap_fill' => ['enabled' => true, 'orphan_percent' => 25],
                'last_minute_decay' => ['steps_percent' => [5, 10, 15]],
            ],
        ];

        $this->actingAsUser($this->manager, $this->organization);
        $before = $this->snapshot();

        $preview = $this->getJson($this->url($settings))->assertOk()->json('data');

        $this->assertSame($before, $this->snapshot(), 'The preview wrote nothing.');
        $this->assertSame(0, PropertyPricing::query()->count(), 'No settings row was created.');
        $this->assertFalse($this->mapping->fresh()->rates_dirty);
        Queue::assertNothingPushed();
        Http::assertNothingSent();

        $this->assertCount(30, $preview['nights']);
        $this->assertSame(9000, $preview['floor']['amount']);

        $nights = collect($preview['nights'])->keyBy('date');
        // The first unbooked night drops 5%; the third drops 15% and the
        // floor lifts it back to 90.
        $this->assertSame(-500, $nights[$this->day(0)]['adjustment_basis_points']);
        $this->assertSame(9500, $nights[$this->day(0)]['final']['amount']);
        $this->assertFalse($nights[$this->day(0)]['floor_applied']);
        $this->assertSame(-1500, $nights[$this->day(2)]['adjustment_basis_points']);
        $this->assertSame(9000, $nights[$this->day(2)]['final']['amount']);
        $this->assertTrue($nights[$this->day(2)]['floor_applied']);
        // Booked and manual nights are marked and left alone.
        $this->assertFalse($nights[$this->day(6)]['available']);
        $this->assertSame(15000, $nights[$this->day(9)]['override']['amount']);
        $this->assertSame(15000, $nights[$this->day(9)]['final']['amount']);
        // The orphan night between the bookings, with its own discount, and
        // the "weekend" a week later.
        $this->assertSame('Orphan night', collect($nights[$this->day(5)]['strategies'])->firstWhere('key', 'gap_fill')['label'] ?? null);
        $this->assertSame(2000, $nights[$this->day(12)]['adjustment_basis_points']);
        $this->assertSame(12000, $nights[$this->day(12)]['final']['amount']);

        // The same settings saved: the page's own table gives the same nights.
        $this->putJson("/api/v1/pricing/properties/{$this->property->getKey()}", $settings + ['mode' => 'suggest'])->assertOk();
        $table = $this->getJson("/api/v1/pricing/properties/{$this->property->getKey()}")->assertOk()->json('data.nights');

        $this->assertSame($table, $preview['nights']);
    }

    public function test_it_writes_and_pushes_nothing_while_automatic_is_on(): void
    {
        $this->settings(['mode' => PropertyPricing::MODE_AUTOMATIC]);
        $this->app->make(AutomaticPricing::class)->apply($this->property, AutomaticPricing::TRIGGER_MIDNIGHT);
        $this->clearDirty();
        Queue::fake();

        $this->assertSame(14, AutomaticNightRate::query()->count());
        $saved = PropertyPricing::query()->sole()->getAttributes();
        $before = $this->snapshot();

        $this->actingAsUser($this->manager, $this->organization);

        $preview = $this->getJson($this->url([
            'strategies' => [
                'last_minute_decay' => ['enabled' => false],
                'early_booking' => ['enabled' => true, 'days_ahead' => 20, 'percent' => 15],
            ],
        ]))->assertOk()->json('data');

        // What the draft would do: no decay, a far-out surcharge from day 20.
        $nights = collect($preview['nights'])->keyBy('date');
        $this->assertSame(0, $nights[$this->day(0)]['adjustment_basis_points']);
        $this->assertSame(10000, $nights[$this->day(0)]['final']['amount']);
        $this->assertSame(1500, $nights[$this->day(20)]['adjustment_basis_points']);
        $this->assertSame(11500, $nights[$this->day(20)]['final']['amount']);
        // And what is charged now is still the stored decay.
        $this->assertSame(9500, $nights[$this->day(0)]['current']['amount']);

        $this->assertSame($before, $this->snapshot(), 'The preview wrote nothing.');
        $this->assertSame($saved, PropertyPricing::query()->sole()->getAttributes(), 'The saved settings are untouched.');
        $this->assertFalse($this->mapping->fresh()->rates_dirty);
        $this->assertNull($this->mapping->fresh()->dirty_ranges);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_each_strategy_gets_a_worked_example_from_the_calendar_on_or_off(): void
    {
        $this->actingAsUser($this->manager, $this->organization);

        $examples = $this->getJson($this->url([
            'strategies' => [
                'seasonal' => ['enabled' => false, 'windows' => [[
                    'name' => 'Festival', 'from' => $this->day(40), 'to' => $this->day(42), 'percent' => 30,
                ]]],
                'weekday_premiums' => ['enabled' => false, 'weekend_percent' => 15],
            ],
        ]))->assertOk()->json('data.examples');

        $friday = collect(range(0, 6))->map(fn (int $offset): CarbonImmutable => $this->today()->addDays($offset))
            ->first(fn (CarbonImmutable $day): bool => in_array($day->dayOfWeek, [5, 6], true));

        // Off, and still worked out from the real calendar.
        $this->assertSame($friday->toDateString(), $examples['weekday_premiums']['night']['date']);
        $this->assertSame(10000, $examples['weekday_premiums']['night']['base']['amount']);
        $this->assertSame(11500, $examples['weekday_premiums']['night']['price']['amount']);

        $this->assertSame($this->day(40), $examples['seasonal']['night']['date']);
        $this->assertSame(13000, $examples['seasonal']['night']['price']['amount']);

        // Sixty days ahead by default.
        $this->assertSame($this->day(60), $examples['early_booking']['night']['date']);
        $this->assertSame(11000, $examples['early_booking']['night']['price']['amount']);

        $this->assertSame($this->day(0), $examples['last_minute_decay']['night']['date']);
        $this->assertSame(9500, $examples['last_minute_decay']['night']['price']['amount']);

        // Nothing booked, so no gap to fill: no example to make up.
        $this->assertNull($examples['gap_fill']['night']);
    }

    public function test_who_may_preview(): void
    {
        $url = $this->url(['minimum_nightly_rate' => 9000]);

        // Reading is enough: the preview changes nothing.
        $viewer = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $this->actingAsUser($viewer, $this->organization)->getJson($url)->assertOk();

        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $this->actingAsUser($agent, $this->organization)->getJson($url)->assertForbidden();

        // Somebody kept to other properties.
        $other = Property::factory()->active()->inTimezone('UTC', 'EUR')->create(['organization_id' => $this->organization->getKey()]);
        $restricted = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $restricted->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($other->getKey());
        $this->actingAsUser($restricted, $this->organization)->getJson($url)->assertForbidden();

        // Another organization's property is not found.
        $elsewhere = $this->createOrganization(['base_currency' => 'EUR']);
        $admin = $this->createUser($elsewhere, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->actingAsUser($admin, $elsewhere)->getJson($url)->assertNotFound();

        $this->assertSame(0, PropertyPricing::query()->count());
    }

    public function test_settings_that_would_not_save_are_refused_with_the_same_messages(): void
    {
        $this->actingAsUser($this->manager, $this->organization);

        $this->getJson($this->url(['strategies' => ['last_minute_decay' => ['steps_percent' => [120]]]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['strategies.last_minute_decay.steps_percent.0']);

        $this->getJson($this->url(['minimum_nightly_rate' => -5]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['minimum_nightly_rate']);

        $this->getJson("/api/v1/pricing/properties/{$this->property->getKey()}/draft-preview?settings=".rawurlencode('not json'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['settings']);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function url(array $settings): string
    {
        return "/api/v1/pricing/properties/{$this->property->getKey()}/draft-preview?settings=".rawurlencode((string) json_encode($settings));
    }

    /**
     * Every table a preview could conceivably write to, by row count and
     * content.
     *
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

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function settings(array $attributes): PropertyPricing
    {
        $settings = PropertyPricing::for($this->property);
        $settings->forceFill($attributes)->save();

        return $settings->fresh();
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
            'external_listing_id' => 'aaaa0000-0000-4000-8000-000000000019',
            'external_name' => 'Test room',
            'is_active' => true,
            'metadata' => ['channex' => [
                'property_id' => 'cccc0000-0000-4000-8000-000000000019',
                'rate_plan_id' => 'bbbb0000-0000-4000-8000-000000000019',
                'currency' => 'EUR',
            ]],
        ]);
    }

    private function clearDirty(): void
    {
        // Fresh first: the run marked the row behind this model's back.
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
