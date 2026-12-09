<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Channels\Jobs\PushChannelChanges;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\Models\AutomaticNightRate;
use App\Domain\Pricing\Models\AutomaticPricingChange;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\AutomaticPricing;
use App\Domain\Pricing\Services\PricingEngine;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Who writes, when, and what is left behind.
 *
 * Off and Suggest only never write a price and never mark a channel.
 * Automatic writes through one path: the stored adjustment, a logged change
 * and the channel mappings marked dirty for the nights that moved, so the
 * existing push sends them. No channel is ever called from here.
 */
class AutomaticPricingRunTest extends TestCase
{
    use RefreshDatabase;

    private AutomaticPricing $pricing;

    private Organization $organization;

    private Property $property;

    private Listing $listing;

    private ChannelListing $mapping;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // Nothing reaches a channel: any HTTP call fails the test.
        Http::preventStrayRequests();
        Http::fake();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'UTC']);
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        [$this->property, $this->listing] = $this->propertyWithListing('UTC');
        $this->mapping = $this->mappingFor($this->listing);
        $this->pricing = $this->app->make(AutomaticPricing::class);
    }

    public function test_off_and_suggest_never_write_a_price_or_mark_a_channel(): void
    {
        foreach ([PropertyPricing::MODE_OFF => 5, PropertyPricing::MODE_SUGGEST => 8] as $mode => $night) {
            $this->settings(['mode' => $mode, 'minimum_nightly_rate' => null]);

            $result = $this->pricing->apply($this->property, AutomaticPricing::TRIGGER_MIDNIGHT);
            $this->book($night, $night + 1);

            $this->assertSame(0, $result['nights'], $mode);
            $this->assertNull($result['run_id'], $mode);
        }

        $this->artisan('pricing:recompute-automatic')->assertSuccessful();

        $this->assertSame(0, AutomaticNightRate::query()->count());
        $this->assertSame(0, AutomaticPricingChange::query()->count());
        $this->assertSame(0, CalendarDay::query()->whereNotNull('rate_override')->count());

        $mapping = $this->mapping->fresh();
        // The bookings marked their own availability; no price was marked.
        $this->assertFalse($mapping->rates_dirty);
        $this->assertSame([], array_values(array_filter($mapping->dirty_ranges ?? [], fn (array $range): bool => $range['kind'] === 'rates')));

        // And the price a guest is charged is the price without automation.
        $rates = $this->app->make(PricingEngine::class)->rateCalendar($this->listing->fresh(), $this->today(), $this->today()->addDays(14));
        $this->assertSame([10000], array_values(array_unique(array_map(fn ($rate) => $rate->minorUnits, $rates))));
        Http::assertNothingSent();
    }

    public function test_automatic_writes_logs_and_marks_the_nights_for_the_existing_push(): void
    {
        // A real queue, faked, so the push the change asks for can be seen.
        config(['queue.default' => 'database', 'pms.channels.push_delay_seconds' => 5]);
        Queue::fake();

        $this->settings(['mode' => PropertyPricing::MODE_AUTOMATIC]);

        $result = $this->pricing->apply($this->property, AutomaticPricing::TRIGGER_MIDNIGHT);

        // The default decay over the next 14 free nights.
        $this->assertSame(14, $result['nights']);
        $this->assertSame(-(500 * 3 + 1000 + 1500 + 2000 + 2500 + 3000 * 7), $result['total_change']);
        $this->assertSame(14, AutomaticNightRate::query()->count());

        $change = AutomaticPricingChange::query()->where('night', $this->day(3))->sole();
        $this->assertSame(AutomaticPricingChange::KIND_AUTOMATIC, $change->kind);
        $this->assertSame(AutomaticPricing::TRIGGER_MIDNIGHT, $change->trigger);
        $this->assertSame(10000, $change->old_rate);
        $this->assertSame(9000, $change->new_rate);
        $this->assertSame($result['run_id'], $change->run_id);
        $this->assertStringContainsString('Last-minute decay', $change->reason);

        // The engine now charges what was logged, on every path.
        $rates = $this->app->make(PricingEngine::class)->rateCalendar($this->listing->fresh(), $this->today(), $this->today()->addDays(15));
        $this->assertSame(9500, $rates[$this->day(0)]->minorUnits);
        $this->assertSame(9000, $rates[$this->day(3)]->minorUnits);
        $this->assertSame(7000, $rates[$this->day(13)]->minorUnits);
        $this->assertSame(10000, $rates[$this->day(14)]->minorUnits);

        // Marked as a price change over exactly those nights.
        $mapping = $this->mapping->fresh();
        $this->assertTrue($mapping->rates_dirty);
        $this->assertFalse($mapping->availability_dirty);
        $this->assertSame($this->day(0), $mapping->dirty_from->toDateString());
        $this->assertSame($this->day(13), $mapping->dirty_to->toDateString());
        Queue::assertPushed(PushChannelChanges::class);
        Http::assertNothingSent();

        // Running again changes nothing and logs nothing.
        $again = $this->pricing->apply($this->property, AutomaticPricing::TRIGGER_MIDNIGHT);
        $this->assertSame(0, $again['nights']);
        $this->assertSame(14, AutomaticPricingChange::query()->count());
    }

    public function test_a_manual_price_is_never_touched_by_an_automatic_run(): void
    {
        CalendarDay::query()->create([
            'organization_id' => $this->organization->getKey(),
            'listing_id' => $this->listing->getKey(),
            'calendar_date' => $this->day(2),
            'rate_override' => 4000,
        ]);

        $this->settings(['mode' => PropertyPricing::MODE_AUTOMATIC, 'minimum_nightly_rate' => 8000]);
        $this->pricing->apply($this->property, AutomaticPricing::TRIGGER_MIDNIGHT);

        $this->assertFalse(AutomaticNightRate::query()->where('night', $this->day(2))->exists());
        $this->assertFalse(AutomaticPricingChange::query()->where('night', $this->day(2))->exists());
        $this->assertSame(4000, (int) CalendarDay::query()->where('calendar_date', $this->day(2))->value('rate_override'));

        $rates = $this->app->make(PricingEngine::class)->rateCalendar($this->listing->fresh(), $this->today(), $this->today()->addDays(4));
        $this->assertSame(4000, $rates[$this->day(2)]->minorUnits, 'A person\'s price stands, even below the floor.');
    }

    public function test_a_booking_recomputes_an_automatic_property_and_restores_the_booked_nights(): void
    {
        $this->settings(['mode' => PropertyPricing::MODE_AUTOMATIC]);
        $this->pricing->apply($this->property, AutomaticPricing::TRIGGER_MIDNIGHT);

        // Nights 3 and 4 are booked: they and the nights after the run go
        // back to their price without automation.
        $this->book(3, 5);

        $this->assertSame(
            [$this->day(0), $this->day(1), $this->day(2)],
            AutomaticNightRate::query()->orderBy('night')->get()->map(fn ($row) => $row->night->toDateString())->all(),
        );

        $restored = AutomaticPricingChange::query()->where('trigger', AutomaticPricing::TRIGGER_BOOKING)->get();
        $this->assertCount(11, $restored);
        $this->assertSame([10000], $restored->pluck('new_rate')->unique()->values()->all());
    }

    public function test_cancelling_a_booking_recomputes_too(): void
    {
        $this->settings(['mode' => PropertyPricing::MODE_AUTOMATIC]);
        $reservation = $this->book(3, 5);
        $this->pricing->apply($this->property, AutomaticPricing::TRIGGER_MIDNIGHT);
        $this->assertSame(3, AutomaticNightRate::query()->count());

        $this->app->make(ReservationService::class)->cancel($reservation->fresh(), 'Guest changed plans');

        $this->assertSame(14, AutomaticNightRate::query()->count());
    }

    public function test_revert_restores_the_old_price_holds_the_night_logs_it_and_marks_it(): void
    {
        $this->settings(['mode' => PropertyPricing::MODE_AUTOMATIC]);
        $this->pricing->apply($this->property, AutomaticPricing::TRIGGER_MIDNIGHT);
        $this->clearDirty();

        $change = AutomaticPricingChange::query()->where('night', $this->day(5))->sole();
        $revert = $this->pricing->revert($change, $this->admin);

        $this->assertSame(AutomaticPricingChange::KIND_REVERT, $revert->kind);
        $this->assertSame($change->getKey(), $revert->reverts_change_id);
        $this->assertSame(8000, $revert->old_rate);
        $this->assertSame(10000, $revert->new_rate);
        $this->assertNotNull($change->fresh()->reverted_at);
        $this->assertSame($this->admin->getKey(), $change->fresh()->reverted_by_id);

        $rates = $this->app->make(PricingEngine::class)->rateCalendar($this->listing->fresh(), $this->today(), $this->today()->addDays(7));
        $this->assertSame(10000, $rates[$this->day(5)]->minorUnits);

        $mapping = $this->mapping->fresh();
        $this->assertTrue($mapping->rates_dirty);
        $this->assertSame($this->day(5), $mapping->dirty_from->toDateString());
        $this->assertSame($this->day(5), $mapping->dirty_to->toDateString());

        // The next run leaves the reverted night alone.
        $this->pricing->apply($this->property, AutomaticPricing::TRIGGER_MIDNIGHT);
        $this->assertSame(10000, $this->app->make(PricingEngine::class)->rateCalendar($this->listing->fresh(), $this->today(), $this->today()->addDays(7))[$this->day(5)]->minorUnits);

        // And a change can be reverted once.
        $this->expectException(ValidationException::class);
        $this->pricing->revert($change->fresh(), $this->admin);
    }

    public function test_activation_needs_the_numbers_the_person_saw_and_records_who(): void
    {
        $settings = $this->settings(['mode' => PropertyPricing::MODE_SUGGEST]);
        $preview = $this->pricing->preview($this->property, $settings);

        $this->assertSame(14, $preview['nights']);

        try {
            $this->pricing->activate($this->property, $this->admin, $preview['nights'] + 1, $preview['total_change']['amount']);
            $this->fail('A confirmation with other numbers must be refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(409, $exception->status);
        }

        $this->assertSame(PropertyPricing::MODE_SUGGEST, $settings->fresh()->mode);
        $this->assertSame(0, AutomaticNightRate::query()->count());

        $result = $this->pricing->activate($this->property, $this->admin, $preview['nights'], $preview['total_change']['amount']);

        $settings = $settings->fresh();
        $this->assertSame(PropertyPricing::MODE_AUTOMATIC, $settings->mode);
        $this->assertSame($this->admin->getKey(), $settings->activated_by_id);
        $this->assertNotNull($settings->activated_at);
        $this->assertSame($preview['nights'], $result['nights']);
        $this->assertSame($preview['total_change']['amount'], $result['total_change']);
        $this->assertSame(
            [AutomaticPricing::TRIGGER_ACTIVATION],
            AutomaticPricingChange::query()->pluck('trigger')->unique()->values()->all(),
        );
    }

    public function test_switching_automatic_off_restores_every_night_and_logs_it(): void
    {
        $settings = $this->settings(['mode' => PropertyPricing::MODE_AUTOMATIC]);
        $this->pricing->apply($this->property, AutomaticPricing::TRIGGER_MIDNIGHT);
        $this->clearDirty();

        $count = $this->pricing->deactivate($this->property, $settings, PropertyPricing::MODE_SUGGEST, $this->admin);

        $this->assertSame(14, $count);
        $this->assertSame(PropertyPricing::MODE_SUGGEST, $settings->fresh()->mode);
        $this->assertSame(0, AutomaticNightRate::query()->count());
        $this->assertSame(14, AutomaticPricingChange::query()->where('kind', AutomaticPricingChange::KIND_SWITCHED_OFF)->count());
        $this->assertTrue($this->mapping->fresh()->rates_dirty);

        $rates = $this->app->make(PricingEngine::class)->rateCalendar($this->listing->fresh(), $this->today(), $this->today()->addDays(14));
        $this->assertSame([10000], array_values(array_unique(array_map(fn ($rate) => $rate->minorUnits, $rates))));
    }

    public function test_the_midnight_recompute_picks_only_properties_whose_local_midnight_passed_and_runs_once(): void
    {
        // 10:50 UTC on 10 December: 23:50 in Auckland, 02:50 in Los Angeles.
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:50:00', 'UTC'));

        [$auckland] = $this->propertyWithListing('Pacific/Auckland');
        [$losAngeles] = $this->propertyWithListing('America/Los_Angeles');
        [$suggest] = $this->propertyWithListing('Pacific/Auckland');

        $this->settings(['mode' => PropertyPricing::MODE_AUTOMATIC, 'last_midnight_run_on' => '2026-12-10'], $auckland);
        $this->settings(['mode' => PropertyPricing::MODE_AUTOMATIC, 'last_midnight_run_on' => '2026-12-10'], $losAngeles);
        $this->settings(['mode' => PropertyPricing::MODE_SUGGEST, 'last_midnight_run_on' => '2026-12-01'], $suggest);

        $this->artisan('pricing:recompute-automatic')->assertSuccessful();
        $this->assertSame(0, AutomaticPricingChange::query()->count(), 'No local midnight has passed yet.');

        // 11:05 UTC: just past midnight in Auckland, still the 10th in Los Angeles.
        $this->travelTo(CarbonImmutable::parse('2026-12-10 11:05:00', 'UTC'));
        $this->artisan('pricing:recompute-automatic')->assertSuccessful();

        $this->assertSame([$auckland->getKey()], AutomaticPricingChange::query()->distinct()->pluck('property_id')->all());
        $this->assertSame('2026-12-11', PropertyPricing::for($auckland)->last_midnight_run_on->toDateString());
        $this->assertSame('2026-12-10', PropertyPricing::for($losAngeles)->last_midnight_run_on->toDateString());
        $this->assertSame(PropertyPricing::MODE_SUGGEST, PropertyPricing::for($suggest)->mode);
        $this->assertNull(PropertyPricing::for($suggest)->last_run_at);
        $runs = AutomaticPricingChange::query()->distinct()->count('run_id');
        $changes = AutomaticPricingChange::query()->count();

        // Fifteen minutes later: already done today, nothing more.
        $this->travelTo(CarbonImmutable::parse('2026-12-10 11:20:00', 'UTC'));
        $this->artisan('pricing:recompute-automatic')->assertSuccessful();
        $this->assertSame($runs, AutomaticPricingChange::query()->distinct()->count('run_id'));
        $this->assertSame($changes, AutomaticPricingChange::query()->count());

        // Los Angeles's midnight is 08:00 UTC on the 11th.
        $this->travelTo(CarbonImmutable::parse('2026-12-11 08:10:00', 'UTC'));
        $this->artisan('pricing:recompute-automatic')->assertSuccessful();
        $this->assertTrue(AutomaticPricingChange::query()->where('property_id', $losAngeles->getKey())->exists());
        $this->assertSame(0, AutomaticPricingChange::query()->where('property_id', $suggest->getKey())->count());
    }

    /**
     * @return array{0: Property, 1: Listing}
     */
    private function propertyWithListing(string $timezone): array
    {
        $property = Property::factory()->active()->inTimezone($timezone, 'EUR')->create([
            'organization_id' => $this->organization->getKey(),
            'base_rate' => 10000,
            'cleaning_fee' => 0,
            'max_occupancy' => 4,
        ]);

        $listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'EUR',
            'minimum_nights' => 1,
        ]);

        return [$property, $listing];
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
            'external_listing_id' => 'aaaa0000-0000-4000-8000-000000000009',
            'external_name' => 'Test room',
            'is_active' => true,
            'metadata' => ['channex' => [
                'property_id' => 'cccc0000-0000-4000-8000-000000000009',
                'rate_plan_id' => 'bbbb0000-0000-4000-8000-000000000009',
                'currency' => 'EUR',
            ]],
        ]);
    }

    private function settings(array $attributes, ?Property $property = null): PropertyPricing
    {
        $settings = PropertyPricing::for($property ?? $this->property);
        $settings->forceFill($attributes)->save();

        return $settings->fresh();
    }

    private function clearDirty(): void
    {
        $this->mapping->forceFill([
            'rates_dirty' => false,
            'availability_dirty' => false,
            'dirty_from' => null,
            'dirty_to' => null,
            'dirty_ranges' => null,
        ])->save();
    }

    private function today(): CarbonImmutable
    {
        return $this->pricing->localToday($this->property);
    }

    private function day(int $offset): string
    {
        return $this->today()->addDays($offset)->toDateString();
    }

    private function book(int $inDays, int $outDays)
    {
        return $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $this->listing,
            checkIn: $this->today()->addDays($inDays),
            checkOut: $this->today()->addDays($outDays),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: [
                'first_name' => 'Test',
                'last_name' => 'Guest',
                'email' => 'guest-'.uniqid().'@example.test',
            ],
            bookedAt: $this->today(),
        ));
    }
}
