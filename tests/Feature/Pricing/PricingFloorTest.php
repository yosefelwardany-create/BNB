<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Domain\Agents\Enums\AgentCapability;
use App\Domain\Agents\Jobs\PublishPropertyAction;
use App\Domain\Agents\Models\AgentAction;
use App\Domain\Agents\Services\AgentActions;
use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Channels\Services\ChannelSynchroniser;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\DataObjects\PricingContext;
use App\Domain\Pricing\Models\AutomaticNightRate;
use App\Domain\Pricing\Models\PricingRule;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\AutomaticPricing;
use App\Domain\Pricing\Services\PricingEngine;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Services\PropertyService;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The minimum nightly price is the last clamp, on every path.
 *
 * The default decay goes 5, 5, 5, 10, 15, 20, 25 and 30% down over the next
 * fourteen free nights. With a 100.00 base and an 80.00 minimum, nights six
 * onwards would cross it (75.00, 70.00): they must come out at 80.00 in the
 * channel push, in a quote and in the table, and a manual price below it is
 * refused at the calendar and at the agent.
 */
class PricingFloorTest extends TestCase
{
    use RefreshDatabase;

    private const RATE_PLAN = 'bbbb0000-0000-4000-8000-00000000f100';

    private Organization $organization;

    private User $admin;

    private Property $property;

    private Listing $listing;

    private AutomaticPricing $pricing;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'UTC']);
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->pricing = $this->app->make(AutomaticPricing::class);
    }

    public function test_a_decay_that_would_cross_the_floor_is_clamped_in_the_channel_push(): void
    {
        $this->factoryProperty();
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => Http::response([
            'data' => [['id' => 'task-1', 'type' => 'task']],
            'meta' => ['message' => 'Success', 'warnings' => []],
        ]));

        [$account, $mapping] = $this->channexMapping();
        $sync = $this->app->make(ChannelSynchroniser::class);
        $sync->fullSyncMany([$mapping]);
        $before = Http::recorded()->count();

        $this->settings(PropertyPricing::MODE_AUTOMATIC, minimum: 8000);
        $this->pricing->apply($this->property, AutomaticPricing::TRIGGER_MIDNIGHT);
        $sync->pushPending($account);

        $sent = $this->ratesSent($before);

        $this->assertSame(9500, $sent[$this->day(0)]);
        $this->assertSame(9000, $sent[$this->day(3)]);
        $this->assertSame(8000, $sent[$this->day(5)]);
        foreach (range(6, 13) as $offset) {
            $this->assertSame(8000, $sent[$this->day($offset)], 'Night '.$offset.' must not go below the floor.');
        }
        $this->assertGreaterThanOrEqual(8000, min($sent));

        // A full sync says the same.
        $before = Http::recorded()->count();
        $sync->fullSyncMany([$mapping->fresh()]);
        $this->assertGreaterThanOrEqual(8000, min($this->ratesSent($before)));
    }

    public function test_a_channels_discount_cannot_take_a_night_below_the_floor(): void
    {
        $this->factoryProperty();
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => Http::response([
            'data' => [['id' => 'task-1', 'type' => 'task']],
            'meta' => ['message' => 'Success', 'warnings' => []],
        ]));

        // Pricing off: the rules alone price every night at 100.00. The
        // channel is sold 30% cheaper, which would be 70.00.
        $this->settings(PropertyPricing::MODE_OFF, minimum: 8000);
        [, $mapping] = $this->channexMapping();
        $mapping->forceFill(['rate_adjustment_basis_points' => -3000])->save();

        $before = Http::recorded()->count();
        $this->app->make(ChannelSynchroniser::class)->fullSyncMany([$mapping->fresh()]);
        $sent = $this->ratesSent($before);

        $this->assertSame([8000], array_values(array_unique($sent)));
    }

    public function test_a_decay_that_would_cross_the_floor_is_clamped_in_a_quote(): void
    {
        $this->factoryProperty();
        $this->settings(PropertyPricing::MODE_AUTOMATIC, minimum: 8000);
        $this->pricing->apply($this->property, AutomaticPricing::TRIGGER_MIDNIGHT);

        // The automatic layer really is below the floor on these nights.
        $this->assertSame(-3000, AutomaticNightRate::query()->where('night', $this->day(10))->value('adjustment_basis_points'));

        $quote = $this->app->make(PricingEngine::class)->quote(new PricingContext(
            listing: $this->listing->fresh(),
            checkIn: $this->today()->addDays(4),
            checkOut: $this->today()->addDays(12),
            adults: 2,
            bookingDate: $this->today(),
        ));

        $rates = array_map(fn ($night) => $night->rate->minorUnits, $quote->nights);
        $this->assertSame([8500, 8000, 8000, 8000, 8000, 8000, 8000, 8000], $rates);

        $steps = array_map(fn ($step) => $step->source, $quote->nights[3]->steps);
        $this->assertSame(['automatic', 'floor'], array_slice($steps, -2), 'The floor is the last step, after automation.');

        // The table on the Pricing page agrees.
        $table = $this->pricing->table($this->property, PropertyPricing::for($this->property), $this->listing->fresh(['property', 'unitType', 'unit']));
        $night = $table['nights'][10];
        $this->assertSame(7000 - 10000, $night['adjustment']['amount']);
        $this->assertTrue($night['floor_applied']);
        $this->assertSame(8000, $night['final']['amount']);
    }

    public function test_the_floor_also_holds_for_rules_while_automation_is_off(): void
    {
        $this->factoryProperty();

        PricingRule::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'name' => 'Deep discount',
            'kind' => PricingRule::KIND_CUSTOM,
            'adjustment_type' => PricingRule::ADJUST_DECREASE_PERCENT,
            'adjustment_value' => 5000,
            'priority' => 10,
        ]);

        $engine = $this->app->make(PricingEngine::class);
        $this->assertSame(5000, $engine->rateCalendar($this->listing->fresh(), $this->today(), $this->today()->addDay())[$this->day(0)]->minorUnits);

        // Fixed costs alone make a floor: the higher of the two counts.
        $this->settings(PropertyPricing::MODE_OFF, minimum: 6000, fixedCosts: 7000);
        $this->assertSame(7000, $engine->rateCalendar($this->listing->fresh(), $this->today(), $this->today()->addDay())[$this->day(0)]->minorUnits);
        $this->assertSame(0, AutomaticNightRate::query()->count());
    }

    public function test_the_calendar_refuses_a_manual_price_below_the_floor(): void
    {
        $this->factoryProperty();
        $this->settings(PropertyPricing::MODE_OFF, minimum: 8000);

        $this->actingAsUser($this->admin, $this->organization)
            ->patchJson("/api/v1/calendar/listings/{$this->listing->getKey()}/days", [
                'from' => $this->day(3),
                'to' => $this->day(4),
                'rate_override' => 7900,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['rate_override']);

        $this->assertSame(0, CalendarDay::query()->count());

        $this->actingAsUser($this->admin, $this->organization)
            ->patchJson("/api/v1/calendar/listings/{$this->listing->getKey()}/days", [
                'from' => $this->day(3),
                'to' => $this->day(4),
                'rate_override' => 8000,
            ])
            ->assertOk();

        $this->assertSame([8000, 8000], CalendarDay::query()->orderBy('calendar_date')->pluck('rate_override')->map(fn ($v) => (int) $v)->all());
    }

    public function test_the_agent_set_rate_path_refuses_below_the_floor_and_automation_leaves_its_price_alone(): void
    {
        $this->agentProperty(['may_do' => [AgentCapability::SetRate->value], 'may_do_alone' => [AgentCapability::SetRate->value]]);
        $this->settings(PropertyPricing::MODE_AUTOMATIC, minimum: 8000);
        $this->pricing->apply($this->property, AutomaticPricing::TRIGGER_MIDNIGHT);

        $actions = $this->app->make(AgentActions::class);

        $refused = $actions->propose($this->property->fresh(), AgentCapability::SetRate, [
            'from' => $this->day(8), 'to' => $this->day(9), 'amount_minor_units' => 6500,
        ], 'Drop the price to fill the gap.');

        $this->assertSame(AgentAction::STATUS_FAILED, $refused->status);
        $this->assertStringContainsString('minimum nightly price of 80.00 EUR', (string) $refused->outcome);
        $this->assertSame(0, CalendarDay::query()->whereNotNull('rate_override')->count());

        $rates = $this->app->make(PricingEngine::class)->rateCalendar($this->listing->fresh(), $this->today(), $this->today()->addDays(14));
        $this->assertSame(8000, $rates[$this->day(8)]->minorUnits);

        $accepted = $actions->propose($this->property->fresh(), AgentCapability::SetRate, [
            'from' => $this->day(8), 'to' => $this->day(8), 'amount_minor_units' => 8200,
        ], 'A little above the minimum.');
        $this->assertSame(AgentAction::STATUS_EXECUTED, $accepted->status, (string) $accepted->outcome);

        // A manual price now: the next run removes automation from that night
        // and the price is the agent's, exactly.
        $this->pricing->apply($this->property, AutomaticPricing::TRIGGER_MIDNIGHT);
        $this->assertFalse(AutomaticNightRate::query()->where('night', $this->day(8))->exists());
        $rates = $this->app->make(PricingEngine::class)->rateCalendar($this->listing->fresh(), $this->today(), $this->today()->addDays(14));
        $this->assertSame(8200, $rates[$this->day(8)]->minorUnits);
    }

    public function test_a_live_airbnb_price_below_the_floor_is_refused_before_anything_is_sent(): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake();

        $this->agentProperty(['may_do' => ['live_set_rate'], 'may_do_alone' => ['live_set_rate']]);
        $this->settings(PropertyPricing::MODE_OFF, minimum: 8000);

        $account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'hostex',
            'name' => 'Hostex',
            'status' => 'connected',
            'credentials' => ['access_token' => 'token-for-tests'],
        ]);
        ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $account->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'external_listing_id' => '12813108',
            'status' => 'listed',
            'metadata' => ['hostex_channels' => [['listing_id' => 'airbnb-1', 'channel_type' => 'airbnb']]],
        ]);

        $action = $this->app->make(AgentActions::class)->propose($this->property->fresh(), AgentCapability::LiveRate, [
            'from' => $this->day(10), 'to' => $this->day(10), 'amount_minor_units' => 6000, 'currency' => 'EUR',
        ], 'Lower Airbnb for one night', $this->admin);
        $this->app->call([new PublishPropertyAction($action->id, $this->organization->getKey()), 'handle']);

        $this->assertSame(AgentAction::STATUS_FAILED, $action->fresh()->status);
        $this->assertStringContainsString('minimum nightly price', (string) $action->fresh()->outcome);
        Http::assertNothingSent();
    }

    private function factoryProperty(): void
    {
        $this->property = Property::factory()->active()->inTimezone('UTC', 'EUR')->create([
            'organization_id' => $this->organization->getKey(),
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
    }

    private function agentProperty(array $brief): void
    {
        $this->actingAsUser($this->admin, $this->organization);

        $property = $this->app->make(PropertyService::class)->create([
            'name' => 'Floor Test Flat',
            'property_type' => 'apartment',
            'address_line_1' => 'Example Street 1',
            'postal_code' => '1100-001',
            'city' => 'Lisbon',
            'country_code' => 'PT',
            'max_occupancy' => 2,
            'base_rate' => 10000,
            'timezone' => 'UTC',
        ]);
        $this->app->make(PropertyService::class)->activate($property);
        $this->app->make(AgentBriefStore::class)->save($property, $brief + ['enabled' => true, 'bot_name' => 'Alex']);

        $this->property = $property->fresh();
        $this->listing = $this->property->listings()->where('is_primary', true)->sole();
    }

    /**
     * @return array{0: ChannelAccount, 1: ChannelListing}
     */
    private function channexMapping(): array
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

        $mapping = ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $account->getKey(),
            'listing_id' => $this->listing->getKey(),
            'property_id' => $this->property->getKey(),
            'external_listing_id' => 'aaaa0000-0000-4000-8000-00000000f100',
            'external_name' => 'Floor room',
            'is_active' => true,
            'metadata' => ['channex' => [
                'property_id' => 'cccc0000-0000-4000-8000-00000000f100',
                'rate_plan_id' => self::RATE_PLAN,
                'currency' => 'EUR',
            ]],
        ]);

        return [$account, $mapping];
    }

    /**
     * The rate sent for each night after the first `$skip` requests, the
     * latest value winning.
     *
     * @return array<string, int>
     */
    private function ratesSent(int $skip): array
    {
        $rates = [];

        foreach (Http::recorded()->slice($skip) as [$request]) {
            if ($request->method() !== 'POST' || ! str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/restrictions')) {
                continue;
            }

            foreach ($request->data()['values'] ?? [] as $value) {
                if (! array_key_exists('rate', $value) || ($value['rate_plan_id'] ?? null) !== self::RATE_PLAN) {
                    continue;
                }

                $from = CarbonImmutable::parse($value['date'] ?? $value['date_from']);
                $to = CarbonImmutable::parse($value['date'] ?? $value['date_to']);

                for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
                    $rates[$day->toDateString()] = (int) $value['rate'];
                }
            }
        }

        $this->assertNotSame([], $rates, 'No rate was sent.');

        return $rates;
    }

    private function settings(string $mode, ?int $minimum = null, ?int $fixedCosts = null): PropertyPricing
    {
        $settings = PropertyPricing::for($this->property);
        $settings->forceFill([
            'mode' => $mode,
            'currency' => 'EUR',
            'minimum_nightly_rate' => $minimum,
            'fixed_costs_per_night' => $fixedCosts,
        ])->save();

        return $settings->fresh();
    }

    private function today(): CarbonImmutable
    {
        return $this->pricing->localToday($this->property);
    }

    private function day(int $offset): string
    {
        return $this->today()->addDays($offset)->toDateString();
    }
}
