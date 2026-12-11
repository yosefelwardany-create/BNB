<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Channels\Jobs\PushChannelChanges;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\AutomaticPricing;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Changing or removing one night's manual price on the spot, from the
 * Pricing page or the calendar.
 *
 * Both screens use the calendar's existing endpoint for one night
 * (`PATCH calendar/listings/{listing}/days` with the same date twice), so a
 * night changed this way is marked for the channels and pushed exactly like
 * any other manual edit, a price below the floor is refused as before, and
 * the same people may do it. Removing the price puts the night back on the
 * pricing rules, which the Pricing page then shows.
 */
class ManualPriceInlineTest extends TestCase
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

        // A real queue, faked per test, so the push is seen being asked for.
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

    public function test_changing_one_nights_manual_price_marks_that_night_for_the_channels(): void
    {
        $this->manual(5, 15000);
        Queue::fake();

        $this->actingAsUser($this->manager, $this->organization)
            ->patchJson($this->url(), ['from' => $this->day(5), 'to' => $this->day(5), 'rate_override' => 14000])
            ->assertOk()
            ->assertJsonPath('updated', 1);

        $this->assertSame([14000], CalendarDay::query()->pluck('rate_override')->map(fn ($v) => (int) $v)->all());

        // Marked as a price change for that night only, and the push asked for.
        $this->mapping->refresh();
        $this->assertTrue($this->mapping->rates_dirty);
        $this->assertFalse($this->mapping->availability_dirty);
        $this->assertSame($this->day(5), $this->mapping->dirty_from->toDateString());
        $this->assertSame($this->day(5), $this->mapping->dirty_to->toDateString());
        Queue::assertPushed(PushChannelChanges::class);

        // The Pricing page's table shows the new manual price as the price.
        $night = $this->tableNight(5);
        $this->assertSame(14000, $night['override']['amount']);
        $this->assertSame(14000, $night['final']['amount']);
        $this->assertSame(14000, $night['current']['amount']);
    }

    public function test_removing_a_manual_price_puts_the_night_back_on_the_rules(): void
    {
        // Suggest only with the default decay: night 5 is the sixth night of
        // the first unbooked run, 20% down, once nothing is set by hand.
        $this->settings(PropertyPricing::MODE_SUGGEST);
        $this->manual(5, 15000);
        Queue::fake();

        $this->assertSame(15000, $this->tableNight(5)['final']['amount']);

        $this->actingAsUser($this->manager, $this->organization)
            ->patchJson($this->url(), ['from' => $this->day(5), 'to' => $this->day(5), 'rate_override' => null])
            ->assertOk();

        // Nothing else was set on the night, so no row is left behind.
        $this->assertSame(0, CalendarDay::query()->count());

        $this->mapping->refresh();
        $this->assertTrue($this->mapping->rates_dirty);
        $this->assertSame($this->day(5), $this->mapping->dirty_from->toDateString());
        $this->assertSame($this->day(5), $this->mapping->dirty_to->toDateString());
        Queue::assertPushed(PushChannelChanges::class);

        $night = $this->tableNight(5);
        $this->assertNull($night['override']);
        $this->assertSame(10000, $night['current']['amount']);
        $this->assertSame(8000, $night['final']['amount']);
        $this->assertSame(-2000, $night['adjustment_basis_points']);

        // The live preview agrees.
        $preview = collect($this->getJson("/api/v1/pricing/properties/{$this->property->getKey()}/draft-preview")->assertOk()->json('data.nights'))
            ->firstWhere('date', $this->day(5));
        $this->assertNull($preview['override']);
        $this->assertSame(8000, $preview['final']['amount']);
    }

    public function test_removing_the_price_keeps_the_nights_other_settings(): void
    {
        $this->manual(5, 15000, ['minimum_nights' => 3, 'note' => 'Festival']);

        $this->actingAsUser($this->manager, $this->organization)
            ->patchJson($this->url(), ['from' => $this->day(5), 'to' => $this->day(5), 'rate_override' => null])
            ->assertOk();

        $day = CalendarDay::query()->sole();
        $this->assertNull($day->rate_override);
        $this->assertSame(3, (int) $day->minimum_nights);
        $this->assertSame('Festival', $day->note);
    }

    public function test_a_manual_price_below_the_floor_is_refused_and_nothing_is_marked(): void
    {
        $this->settings(PropertyPricing::MODE_OFF, minimum: 9000);
        $this->manual(5, 15000);
        Queue::fake();

        $this->actingAsUser($this->manager, $this->organization)
            ->patchJson($this->url(), ['from' => $this->day(5), 'to' => $this->day(5), 'rate_override' => 8500])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['rate_override'])
            ->assertJsonPath('errors.rate_override.0', 'That is below this property\'s minimum nightly price of 90.00 EUR. Lower the minimum on the Pricing page first if you mean it. Nothing was changed.');

        $this->assertSame([15000], CalendarDay::query()->pluck('rate_override')->map(fn ($v) => (int) $v)->all());
        $this->assertFalse($this->mapping->fresh()->rates_dirty);
        Queue::assertNotPushed(PushChannelChanges::class);
    }

    public function test_a_manual_price_that_predates_the_floor_can_still_be_removed(): void
    {
        // Set before the minimum existed, so below it.
        $this->manual(5, 7000);
        $this->settings(PropertyPricing::MODE_OFF, minimum: 9000);

        $this->actingAsUser($this->manager, $this->organization)
            ->patchJson($this->url(), ['from' => $this->day(5), 'to' => $this->day(5), 'rate_override' => null])
            ->assertOk();

        $this->assertSame(0, CalendarDay::query()->count());
        // Back on the rules, the floor applies again.
        $this->assertSame(10000, $this->tableNight(5)['final']['amount']);
    }

    public function test_who_may_change_or_remove_a_manual_price(): void
    {
        $this->manual(5, 15000);
        $body = ['from' => $this->day(5), 'to' => $this->day(5), 'rate_override' => null];

        // Reading the calendar and the Pricing page is not enough.
        $viewer = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $this->actingAsUser($viewer, $this->organization)->patchJson($this->url(), $body)->assertForbidden();

        // Nor is changing the calendar without changing listings, as before.
        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $this->actingAsUser($agent, $this->organization)->patchJson($this->url(), $body)->assertForbidden();

        // Somebody kept to other properties.
        $other = Property::factory()->active()->inTimezone('UTC', 'EUR')->create(['organization_id' => $this->organization->getKey()]);
        $restricted = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $restricted->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($other->getKey());
        $this->actingAsUser($restricted, $this->organization)->patchJson($this->url(), $body)->assertForbidden();

        // Another organization's listing is not found.
        $elsewhere = $this->createOrganization(['base_currency' => 'EUR']);
        $admin = $this->createUser($elsewhere, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->actingAsUser($admin, $elsewhere)->patchJson($this->url(), $body)->assertNotFound();

        // Read back as this organization again (the models are tenant scoped).
        $this->actingAsUser($this->manager, $this->organization);
        $this->assertSame([15000], CalendarDay::query()->pluck('rate_override')->map(fn ($v) => (int) $v)->all());
        $this->assertFalse($this->mapping->fresh()->rates_dirty);

        $this->actingAsUser($this->manager, $this->organization)->patchJson($this->url(), $body)->assertOk();
        $this->assertSame(0, CalendarDay::query()->count());
    }

    public function test_the_calendar_says_each_listings_floor_and_whether_automatic_pricing_is_on(): void
    {
        $from = $this->today();
        $calendar = fn (): array => $this->actingAsUser($this->manager, $this->organization)
            ->getJson(sprintf('/api/v1/calendar?from=%s&to=%s', $from->toDateString(), $from->addDays(7)->toDateString()))
            ->assertOk()
            ->json('listings.0');

        $row = $calendar();
        $this->assertNull($row['floor']);
        $this->assertFalse($row['automatic_pricing']);

        $this->settings(PropertyPricing::MODE_AUTOMATIC, minimum: 9000);

        $row = $calendar();
        $this->assertSame(9000, $row['floor']);
        $this->assertTrue($row['automatic_pricing']);

        // A listing sold in another currency is not clamped, so it has none.
        $this->listing->forceFill(['currency' => 'USD'])->save();
        $this->assertNull($calendar()['floor']);
    }

    private function url(): string
    {
        return "/api/v1/calendar/listings/{$this->listing->getKey()}/days";
    }

    /**
     * @return array<string, mixed>
     */
    private function tableNight(int $offset): array
    {
        $nights = $this->actingAsUser($this->manager, $this->organization)
            ->getJson("/api/v1/pricing/properties/{$this->property->getKey()}")
            ->assertOk()
            ->json('data.nights');

        return collect($nights)->firstWhere('date', $this->day($offset));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function manual(int $offset, int $amount, array $attributes = []): void
    {
        CalendarDay::query()->create([
            'organization_id' => $this->organization->getKey(),
            'listing_id' => $this->listing->getKey(),
            'calendar_date' => $this->day($offset),
            'rate_override' => $amount,
        ] + $attributes);
    }

    private function settings(string $mode, ?int $minimum = null): void
    {
        $settings = PropertyPricing::for($this->property);
        $settings->forceFill(['mode' => $mode, 'minimum_nightly_rate' => $minimum])->save();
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
            'external_listing_id' => 'aaaa0000-0000-4000-8000-000000000042',
            'external_name' => 'Test room',
            'is_active' => true,
            'metadata' => ['channex' => [
                'property_id' => 'cccc0000-0000-4000-8000-000000000042',
                'rate_plan_id' => 'bbbb0000-0000-4000-8000-000000000042',
                'currency' => 'EUR',
            ]],
        ]);
    }

    private function today(): CarbonImmutable
    {
        return $this->app->make(AutomaticPricing::class)->localToday($this->property);
    }

    private function day(int $offset): string
    {
        return $this->today()->addDays($offset)->toDateString();
    }
}
