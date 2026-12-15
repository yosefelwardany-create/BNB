<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Manage > Pricing's table of nights past the next 30.
 *
 * The page moves through the year thirty nights at a time, with the same
 * columns and the same on-the-spot price changes as the first thirty. A later
 * window is the same plan cut further along, never one planned as if its
 * first night were today: the strategies count how far ahead a night is.
 * Nights past the strategies' horizon are shown as Automatic leaves them, at
 * the rules' price, and the page says so.
 */
class PricingLaterNightsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private Listing $listing;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        // A Tuesday, so the weekend premium below lands on known nights.
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'UTC'));

        $this->organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'UTC']);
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
            'minimum_nights' => 2,
        ]);
        $this->manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
    }

    public function test_the_table_starts_today_by_default_and_says_how_far_it_may_go(): void
    {
        $this->actingAsUser($this->manager, $this->organization)
            ->getJson($this->url())
            ->assertOk()
            ->assertJsonCount(30, 'data.nights')
            ->assertJsonPath('data.nights.0.date', '2026-12-15')
            ->assertJsonPath('data.nights.0.minimum_nights', 2)
            ->assertJsonPath('data.nights_from', '2026-12-15')
            ->assertJsonPath('data.nights_latest_from', '2027-11-15');
    }

    public function test_a_later_window_shows_its_nights_with_their_manual_prices(): void
    {
        CalendarDay::query()->create([
            'organization_id' => $this->organization->getKey(),
            'listing_id' => $this->listing->getKey(),
            'calendar_date' => '2027-02-20',
            'rate_override' => 15500,
            'minimum_nights' => 4,
        ]);

        $nights = $this->actingAsUser($this->manager, $this->organization)
            ->getJson($this->url('2027-02-13'))
            ->assertOk()
            ->assertJsonCount(30, 'data.nights')
            ->assertJsonPath('data.nights_from', '2027-02-13')
            ->assertJsonPath('data.nights.0.date', '2027-02-13')
            ->assertJsonPath('data.nights.29.date', '2027-03-14')
            ->json('data.nights');

        $night = collect($nights)->firstWhere('date', '2027-02-20');
        $this->assertSame(15500, $night['override']['amount']);
        $this->assertSame(15500, $night['final']['amount']);
        $this->assertSame(4, $night['minimum_nights']);
    }

    public function test_a_later_window_is_cut_from_the_plan_made_from_today(): void
    {
        $this->actingAsUser($this->manager, $this->organization)
            ->putJson("/api/v1/pricing/properties/{$this->property->getKey()}", [
                'mode' => 'suggest',
                'strategies' => [
                    'last_minute_decay' => ['window_days' => 10, 'steps_percent' => [4, 8, 12]],
                ],
            ])
            ->assertOk();

        $first = $this->actingAsUser($this->manager, $this->organization)->getJson($this->url())->json('data.nights');
        $later = $this->actingAsUser($this->manager, $this->organization)->getJson($this->url('2026-12-20'))->json('data.nights');

        // Five nights in, the decay for "five days ahead" still applies: the
        // window was not planned as if 20 December were today.
        $this->assertSame($first[5], $later[0]);
        $this->assertSame(array_slice($first, 5), array_slice($later, 0, 25));
        $this->assertLessThan(0, $later[0]['adjustment_basis_points']);
    }

    public function test_nights_past_the_horizon_keep_the_rules_price_and_the_page_says_so(): void
    {
        $this->actingAsUser($this->manager, $this->organization)
            ->putJson("/api/v1/pricing/properties/{$this->property->getKey()}", [
                'mode' => 'suggest',
                'strategies' => ['weekday_premiums' => ['enabled' => true, 'weekend_percent' => 15]],
            ])
            ->assertOk();

        $data = $this->actingAsUser($this->manager, $this->organization)
            ->getJson($this->url('2027-07-01'))
            ->assertOk()
            ->json('data');

        $this->assertSame([0], array_values(array_unique(array_column($data['nights'], 'adjustment_basis_points'))));
        $this->assertTrue(collect($data['notes'])->contains(fn (string $note): bool => str_contains($note, 'looks 180 days ahead')));
    }

    public function test_a_window_beyond_a_year_is_refused_and_one_before_today_starts_today(): void
    {
        $this->actingAsUser($this->manager, $this->organization)
            ->getJson($this->url('2027-12-01'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['from']);

        $this->actingAsUser($this->manager, $this->organization)
            ->getJson($this->url('2026-11-01'))
            ->assertOk()
            ->assertJsonPath('data.nights_from', '2026-12-15');

        $this->actingAsUser($this->manager, $this->organization)
            ->getJson($this->url('not-a-date'))
            ->assertStatus(422);
    }

    private function url(?string $from = null): string
    {
        $base = "/api/v1/pricing/properties/{$this->property->getKey()}";

        return $from === null ? $base : "{$base}?from={$from}";
    }
}
