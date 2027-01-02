<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Domain\Accounting\Models\ExchangeRate;
use App\Domain\Home\Support\Periods;
use App\Domain\Listings\Models\Listing;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Services\ReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Home\Concerns\BuildsHome;
use Tests\TestCase;

/**
 * Revenue and occupancy in the conversation are the Revenue screen's own, for
 * the dates that were asked about, on every day of the month.
 */
class HomeFiguresTest extends TestCase
{
    use BuildsHome, RefreshDatabase;

    public function test_last_month_and_the_month_before_are_whole_months_on_the_31st(): void
    {
        // A month has no 31st to go back to: "last month" must not become
        // this one, which is what adding months to a date does.
        $this->assertSame(['2026-11-01', '2026-11-30', '2026-10-01', '2026-10-31'], $this->period('last month’s revenue with the month before', '2026-12-31'));
        $this->assertSame(['2027-02-01', '2027-02-28', '2027-01-01', '2027-01-31'], $this->period('last month with the month before', '2027-03-31'));
        $this->assertSame(['2026-12-01', '2026-12-31', '2026-11-01', '2026-11-30'], $this->period('last month with the month before', '2027-01-01'));
        $this->assertSame(['2028-02-01', '2028-02-29', '2028-01-01', '2028-01-31'], $this->period('last month with the month before', '2028-03-30'));
    }

    public function test_last_month_against_the_month_before_matches_the_revenue_screen(): void
    {
        $this->buildHome('2027-01-31 09:00:00');
        $this->book($this->loft, '2026-12-05', '2026-12-09');
        $this->book($this->loft, '2026-11-10', '2026-11-12');

        [$answer] = $this->answers($this->say('Compare last month’s revenue and occupancy with the month before.', [$this->loft]));

        $this->assertStringStartsWith('1–31 Dec 2026 against 1–30 Nov 2026: room revenue was EUR ', $answer['body']);
        $table = $this->block($answer, 'table');
        $row = $table['rows'][0];
        $this->assertSame([4, 2], [$row['nights'], $row['nights_before']]);

        // The screen's own numbers for the same dates.
        $screen = fn (string $from, string $to): array => $this->getJson('/api/v1/revenue/by-property?'.http_build_query(['from' => $from, 'to' => $to, 'property_ids' => [$this->loft->getKey()]]))->assertOk()->json('data.0');
        $december = $screen('2026-12-01', '2026-12-31');
        $this->assertGreaterThan(0, $december['accommodation_revenue']['amount']);
        $this->assertSame($december['accommodation_revenue']['amount'], $row['revenue']['amount']);
        $this->assertEqualsWithDelta($december['occupancy_rate'], $row['occupancy'], 0.05);
        $this->assertSame('EUR', $row['revenue']['currency']);

        // Both periods can be downloaded, with exactly these dates.
        $this->assertStringContainsString('from=2026-12-01&to=2026-12-31', $table['exports'][0]['path']);
        $this->assertStringContainsString('from=2026-11-01&to=2026-11-30', $table['exports'][1]['path']);
        $this->get('/api/v1/'.$table['exports'][0]['path'])->assertOk();
    }

    public function test_currencies_are_kept_apart(): void
    {
        $this->buildHome('2027-01-31 09:00:00');
        $this->villa->forceFill(['currency' => 'GBP'])->save();
        ExchangeRate::query()->create(['base_currency' => 'GBP', 'quote_currency' => 'EUR', 'rate' => '1.15', 'rate_date' => '2026-01-01', 'source' => 'test']);
        $this->book($this->loft, '2026-12-05', '2026-12-09');
        $this->book($this->villa, '2026-12-05', '2026-12-07');

        [$answer] = $this->answers($this->say('Compare last month’s revenue with the month before.'));

        $currencies = array_unique(array_map(static fn (array $row): string => $row['revenue']['currency'], $this->block($answer, 'table')['rows']));
        $this->assertEqualsCanonicalizing(['EUR', 'GBP'], array_values($currencies));
        $labels = array_column($this->block($answer, 'figures')['items'], 'label');
        $this->assertContains('Room revenue (EUR)', $labels);
        $this->assertContains('Room revenue (GBP)', $labels);
    }

    public function test_figures_are_closed_to_a_role_without_them(): void
    {
        $this->buildHome();
        $this->deny($this->nora, 'revenue.view');

        [$answer] = $this->answers($this->say('Compare last month’s revenue with the month before.', [$this->loft]));
        $this->assertSame([], $answer['blocks']);
        $this->assertStringContainsString('You do not have access to that', $answer['body']);

        // The day's summary leaves them out, and says so.
        [$today] = $this->answers($this->say('How are we doing today?'));
        $this->assertNotContains('Booked, next 7 nights', array_column($this->block($today, 'figures')['items'], 'label'));
        $this->assertContains('Occupancy', array_column($this->block($today, 'coverage')['missing'], 'name'));
    }

    /** @return list<string> */
    private function period(string $text, string $today): array
    {
        return array_values(array_map(static fn (CarbonImmutable $date): string => $date->toDateString(), Periods::read($text, CarbonImmutable::parse($today))));
    }

    private function book(Property $property, string $in, string $out): void
    {
        $listing = Listing::query()->where('property_id', $property->getKey())->first() ?? Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(), 'property_id' => $property->getKey(), 'currency' => $property->currency, 'minimum_nights' => 1,
        ]);

        $this->actingForOrganization($this->organization);
        $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing,
            checkIn: CarbonImmutable::parse($in),
            checkOut: CarbonImmutable::parse($out),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: ['first_name' => 'Marta', 'last_name' => 'Example', 'email' => 'guest-'.uniqid().'@example.com'],
            bookedAt: CarbonImmutable::parse('2026-10-01'),
            recordsExistingStay: true,
        ));
    }
}
