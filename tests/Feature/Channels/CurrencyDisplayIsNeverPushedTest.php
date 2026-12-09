<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Channels\Services\ChannelSynchroniser;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Showing prices in another currency changes nothing a channel is sent.
 *
 * The calendar's "Show prices in" converts for the screen only, at a stored
 * or manual rate, and labels the result "≈". The listing's own currency stays
 * the source of truth: it is what a price is typed in, what the calendar API
 * returns, and what Channex is sent. A rate being fetched, or typed, must not
 * make a single channel call or move a single minor unit.
 *
 * Channex is faked; nothing reaches it.
 */
class CurrencyDisplayIsNeverPushedTest extends TestCase
{
    use RefreshDatabase;

    private const PROPERTY = '716305c4-561a-4561-a187-7f5b8aeb5920';

    private const ROOM = 'aaaa0000-0000-4000-8000-000000000001';

    private const RATE_PLAN = 'bbbb0000-0000-4000-8000-000000000001';

    private Organization $organization;

    private User $admin;

    private ChannelAccount $account;

    private ChannelListing $mapping;

    private int $fullSyncCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'CAD']);
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);

        $this->account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'channex',
            'name' => 'Channex — staging',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['api_key' => 'test-key'],
            'sync_availability' => true,
            'sync_rates' => true,
        ]);

        $property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'currency' => 'CAD',
            'base_rate' => 12500,
            'cleaning_fee' => 0,
            'max_occupancy' => 2,
        ]);

        $listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'CAD',
            'minimum_nights' => 1,
        ]);

        $this->mapping = ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $this->account->getKey(),
            'listing_id' => $listing->getKey(),
            'property_id' => $property->getKey(),
            'external_listing_id' => self::ROOM,
            'external_name' => 'Harbour Loft',
            'is_active' => true,
            'metadata' => ['channex' => [
                'property_id' => self::PROPERTY,
                'rate_plan_id' => self::RATE_PLAN,
                'currency' => 'CAD',
            ]],
        ]);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $host = (string) parse_url($request->url(), PHP_URL_HOST);

            if ($host === 'www.bankofcanada.ca') {
                return Http::response(['observations' => [['d' => '2026-12-08', 'FXUSDCAD' => ['v' => '1.4256']]]]);
            }

            $kind = str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/availability') ? 'availability' : 'restrictions';

            return Http::response(['data' => [['id' => 'task-'.$kind, 'type' => 'task']], 'meta' => ['message' => 'Success', 'warnings' => []]]);
        });

        $this->app->make(ChannelSynchroniser::class)->fullSyncMany([$this->mapping]);
        $this->fullSyncCalls = count($this->channexCalls());
    }

    public function test_fetching_or_typing_a_rate_makes_no_channel_call_and_marks_nothing_to_push(): void
    {
        $this->artisan('currencies:fetch-rates')->assertSuccessful();
        $this->asAdmin()->putJson('/api/v1/currencies/overrides', ['base_currency' => 'USD', 'quote_currency' => 'CAD', 'rate' => '1.30'])->assertOk();
        $this->asAdmin()->patchJson('/api/v1/currencies/settings', ['rate_source' => 'ecb'])->assertOk();

        $this->assertCount($this->fullSyncCalls, $this->channexCalls());
        $this->assertFalse((bool) $this->mapping->fresh()->rates_dirty);

        $this->app->make(ChannelSynchroniser::class)->pushPending($this->account);
        $this->assertCount($this->fullSyncCalls, $this->channexCalls(), 'Nothing is pending because of a rate.');
    }

    public function test_a_price_is_pushed_in_the_listings_own_currency_whatever_the_display_rates(): void
    {
        $this->artisan('currencies:fetch-rates')->assertSuccessful();
        $this->asAdmin()->putJson('/api/v1/currencies/overrides', ['base_currency' => 'USD', 'quote_currency' => 'CAD', 'rate' => '1.30'])->assertOk();

        // There is a rate to show this listing in US dollars at.
        $this->asAdmin()->getJson('/api/v1/currencies')
            ->assertOk()
            ->assertJsonPath('meta.rates', fn (array $rates): bool => collect($rates)->contains(
                fn (array $rate): bool => $rate['from'] === 'CAD' && $rate['to'] === 'USD' && $rate['known'] === true,
            ));

        $night = CarbonImmutable::today()->addDays(30);

        $this->asAdmin()->patchJson("/api/v1/calendar/listings/{$this->mapping->listing_id}/days", [
            'from' => $night->toDateString(),
            'to' => $night->toDateString(),
            'rate_override' => 15000,
        ])->assertOk();

        // The calendar still reports the listing's own currency and amount.
        $this->asAdmin()->getJson('/api/v1/calendar?'.http_build_query(['from' => $night->toDateString(), 'to' => $night->addDay()->toDateString()]))
            ->assertOk()
            ->assertJsonPath('listings.0.currency', 'CAD')
            ->assertJsonPath('listings.0.days.0.rate', 15000);

        $this->app->make(ChannelSynchroniser::class)->pushPending($this->account);

        $sent = collect($this->channexCalls())->slice($this->fullSyncCalls)
            ->filter(fn (array $call): bool => str_ends_with($call['path'], '/restrictions'))
            ->values();

        $this->assertCount(1, $sent);
        $this->assertEquals(
            [['property_id' => self::PROPERTY, 'rate_plan_id' => self::RATE_PLAN, 'date' => $night->toDateString(), 'rate' => 15000]],
            $sent[0]['body']['values'],
        );
        // In CAD, as the rate plan is: had it been converted, the plan's
        // currency check would have refused it rather than sent it.
        $this->assertFalse((bool) $this->mapping->fresh()->rates_dirty);
    }

    // ------------------------------------------------------------------

    private function asAdmin(): static
    {
        return $this->actingAsUser($this->admin, $this->organization);
    }

    /**
     * @return list<array{path: string, body: array<string, mixed>}>
     */
    private function channexCalls(): array
    {
        return Http::recorded()
            ->filter(fn (array $pair): bool => ! str_contains($pair[0]->url(), 'bankofcanada.ca'))
            ->map(fn (array $pair): array => [
                'path' => (string) parse_url($pair[0]->url(), PHP_URL_PATH),
                'body' => (array) $pair[0]->data(),
            ])
            ->values()
            ->all();
    }
}
