<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reports\DataObjects\ReportParameters;
use App\Domain\Reports\Services\ReportExporter;
use App\Domain\Reports\Services\ReportRegistry;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Comparing a report with another period.
 *
 * Two things are worth protecting. The comparison range is the one a person
 * means — last month against the month before it, a leap day against the
 * 28th — and the comparison figures come from the same report code run a
 * second time, never from a second implementation of the maths. A comparison
 * computed differently from the report beside it would show a change that is
 * only the difference between two formulas.
 *
 * And the CSV export stays what it was: a spreadsheet somebody built a
 * workbook around must not grow columns because the screen learned a trick.
 */
class ReportComparisonTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private Listing $listing;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);

        $this->property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'currency' => 'EUR',
            'base_rate' => 10000,
            'cleaning_fee' => 5000,
            'max_occupancy' => 4,
            'name' => 'Casa Example',
            'activated_at' => CarbonImmutable::today()->subYears(2),
        ]);

        $this->listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'currency' => 'EUR',
            'minimum_nights' => 1,
        ]);

        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
    }

    // ------------------------------------------------------------------
    // The comparison range
    // ------------------------------------------------------------------

    public function test_the_previous_period_is_the_same_number_of_days_immediately_before(): void
    {
        $this->assertRange('2026-03-10', '2026-03-16', 'previous_period', '2026-03-03', '2026-03-09');

        // Thirty days ending today against the thirty before them.
        $this->assertRange('2026-11-12', '2026-12-11', 'previous_period', '2026-10-13', '2026-11-11');

        // A single day against the day before it, across a month end.
        $this->assertRange('2026-03-01', '2026-03-01', 'previous_period', '2026-02-28', '2026-02-28');
    }

    public function test_a_whole_month_is_compared_with_the_whole_month_before(): void
    {
        // Not the 31 days before March, which would start on the 29th of
        // January in a leap year: the month before it.
        $this->assertRange('2024-03-01', '2024-03-31', 'previous_period', '2024-02-01', '2024-02-29');
        $this->assertRange('2025-03-01', '2025-03-31', 'previous_period', '2025-02-01', '2025-02-28');
        $this->assertRange('2026-01-01', '2026-01-31', 'previous_period', '2025-12-01', '2025-12-31');

        // A short month against a long one, and two months against two.
        $this->assertRange('2024-02-01', '2024-02-29', 'previous_period', '2024-01-01', '2024-01-31');
        $this->assertRange('2026-02-01', '2026-03-31', 'previous_period', '2025-12-01', '2026-01-31');

        // A whole year against the year before it, leap year or not.
        $this->assertRange('2025-01-01', '2025-12-31', 'previous_period', '2024-01-01', '2024-12-31');
    }

    public function test_the_same_period_last_year_keeps_month_ends_and_leap_days(): void
    {
        $this->assertRange('2026-03-10', '2026-03-16', 'same_period_last_year', '2025-03-10', '2025-03-16');

        // The 29th of February has no twin; the 28th stands in for it.
        $this->assertRange('2024-02-29', '2024-03-06', 'same_period_last_year', '2023-02-28', '2023-03-06');

        // A month that ends on its last day is compared with the whole of the
        // same month, however many days that has.
        $this->assertRange('2025-02-01', '2025-02-28', 'same_period_last_year', '2024-02-01', '2024-02-29');
        $this->assertRange('2024-02-01', '2024-02-29', 'same_period_last_year', '2023-02-01', '2023-02-28');
        $this->assertRange('2026-04-01', '2026-04-30', 'same_period_last_year', '2025-04-01', '2025-04-30');

        // The filters travel with the dates: the comparison is the same
        // report, for the same properties, over another period.
        $parameters = new ReportParameters(
            CarbonImmutable::parse('2026-01-01'),
            CarbonImmutable::parse('2026-01-31'),
            ['property_ids' => ['01HZZZZZZZZZZZZZZZZZZZZZZZ']],
        );

        $this->assertSame(['01HZZZZZZZZZZZZZZZZZZZZZZZ'], $parameters->comparedWith('same_period_last_year')->propertyIds());
    }

    // ------------------------------------------------------------------
    // The comparison figures
    // ------------------------------------------------------------------

    public function test_every_report_compares_with_a_separate_run_of_itself(): void
    {
        $today = CarbonImmutable::today();

        $this->book(-20, -17);
        $this->book(-50, -45);
        $this->book(3, 6);

        $from = $today->subDays(29)->toDateString();
        $to = $today->toDateString();

        $registry = $this->app->make(ReportRegistry::class);
        $exporter = $this->app->make(ReportExporter::class);

        foreach ($registry->keys() as $key) {
            $response = $this->actingAsUser($this->admin, $this->organization)
                ->getJson("/api/v1/reports/{$key}?from={$from}&to={$to}&compare=previous_period")
                ->assertOk();

            $expected = ReportParameters::fromArray(['from' => $from, 'to' => $to])->comparedWith('previous_period');
            $report = $registry->make($key);
            $separate = $exporter->toArray($report, $report->run($expected));

            $this->assertSame('previous_period', $response->json('comparison.mode'), $key);
            $this->assertSame($expected->from->toDateString(), $response->json('comparison.from'), $key);
            $this->assertSame($expected->to->toDateString(), $response->json('comparison.to'), $key);

            // The same code, the same rules, the same numbers.
            $this->assertEquals($separate['rows'], $response->json('comparison.rows'), $key);
            $this->assertEquals($separate['totals'], $response->json('comparison.totals'), $key);

            // And the main period is untouched by being compared.
            $main = $exporter->toArray($report, $report->run(ReportParameters::fromArray(['from' => $from, 'to' => $to])));
            $this->assertEquals($main['rows'], $response->json('rows'), $key);
            $this->assertEquals($main['totals'], $response->json('totals'), $key);
        }
    }

    public function test_occupancy_compared_with_last_year_shows_last_years_nights(): void
    {
        $today = CarbonImmutable::today();

        $this->book(-365 - 10, -365 - 7);
        $this->book(-10, -8);

        $from = $today->subDays(29)->toDateString();
        $to = $today->toDateString();

        $response = $this->actingAsUser($this->admin, $this->organization)
            ->getJson("/api/v1/reports/occupancy?from={$from}&to={$to}&compare=same_period_last_year")
            ->assertOk();

        $this->assertSame(2, $response->json('totals.nights_sold'));
        $this->assertSame(3, $response->json('comparison.totals.nights_sold'));
        $this->assertSame('Same period last year', $response->json('comparison.label'));
    }

    public function test_no_comparison_is_the_report_as_it_was(): void
    {
        $this->book(2, 5);

        $plain = $this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/reports/occupancy?period=this_month')
            ->assertOk()
            ->assertJsonMissingPath('comparison')
            ->assertJsonMissingPath('series');

        $none = $this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/reports/occupancy?period=this_month&compare=none')
            ->assertOk()
            ->assertJsonMissingPath('comparison');

        $this->assertSame($plain->json('rows'), $none->json('rows'));

        // Neither option leaks into the report's own filters, where a saved
        // report would keep it.
        $this->assertSame([], $none->json('parameters.filters'));
    }

    public function test_an_unknown_comparison_is_refused(): void
    {
        $this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/reports/occupancy?period=this_month&compare=next_decade')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('compare');
    }

    public function test_a_comparison_period_that_cannot_be_added_up_says_so(): void
    {
        $today = CarbonImmutable::today();

        $this->book(-10, -8);

        // A booking in the previous period in another currency. Adding it to
        // euros would be wrong; refusing the whole screen would be unhelpful.
        $other = $this->book(-40, -37);
        $other->forceFill(['currency' => 'USD'])->save();

        $from = $today->subDays(29)->toDateString();
        $to = $today->toDateString();

        $response = $this->actingAsUser($this->admin, $this->organization)
            ->getJson("/api/v1/reports/occupancy?from={$from}&to={$to}&compare=previous_period")
            ->assertOk();

        $this->assertSame(2, $response->json('totals.nights_sold'));
        $this->assertNull($response->json('comparison.rows'));
        $this->assertStringContainsString('unavailable', (string) $response->json('comparison.error'));
    }

    public function test_a_comparison_costs_one_more_run_of_the_same_queries(): void
    {
        $this->book(-10, -8);

        $url = '/api/v1/reports/occupancy?period=last_30_days';

        $this->actingAsUser($this->admin, $this->organization)->getJson($url)->assertOk();

        $plain = $this->countQueries(fn () => $this->actingAsUser($this->admin, $this->organization)->getJson($url)->assertOk());
        $compared = $this->countQueries(fn () => $this->actingAsUser($this->admin, $this->organization)->getJson($url.'&compare=previous_period')->assertOk());

        // More properties, more bookings: the same number of queries. A
        // comparison or a property that cost a query per row would show here.
        foreach (range(1, 4) as $index) {
            $property = Property::factory()->active()->create([
                'organization_id' => $this->organization->getKey(),
                'currency' => 'EUR',
                'activated_at' => CarbonImmutable::today()->subYear(),
            ]);
            $listing = Listing::factory()->published()->create([
                'organization_id' => $this->organization->getKey(),
                'property_id' => $property->getKey(),
                'currency' => 'EUR',
                'minimum_nights' => 1,
            ]);
            $this->book(-20 + $index, -18 + $index, $listing);
        }

        $larger = $this->countQueries(fn () => $this->actingAsUser($this->admin, $this->organization)->getJson($url.'&compare=previous_period')->assertOk());

        $this->assertLessThanOrEqual($plain * 2, $compared);
        $this->assertSame($compared, $larger);
    }

    // ------------------------------------------------------------------
    // The CSV export
    // ------------------------------------------------------------------

    public function test_the_csv_export_is_unchanged_by_comparison_drill_in_or_series(): void
    {
        $this->book(-10, -8);
        $this->book(2, 5);

        $from = CarbonImmutable::today()->subDays(29)->toDateString();
        $to = CarbonImmutable::today()->toDateString();

        $registry = $this->app->make(ReportRegistry::class);
        $exporter = $this->app->make(ReportExporter::class);

        foreach ($registry->keys() as $key) {
            $report = $registry->make($key);
            $expected = "\xEF\xBB\xBF".$exporter->toCsv(
                $report,
                $report->run(ReportParameters::fromArray(['from' => $from, 'to' => $to])),
            );

            $plain = $this->actingAsUser($this->admin, $this->organization)
                ->get("/api/v1/reports/{$key}/export?from={$from}&to={$to}")
                ->assertOk();

            $compared = $this->actingAsUser($this->admin, $this->organization)
                ->get("/api/v1/reports/{$key}/export?from={$from}&to={$to}&compare=previous_period&series=1")
                ->assertOk();

            $this->assertSame($expected, $plain->streamedContent(), $key);
            $this->assertSame($expected, $compared->streamedContent(), $key);
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function assertRange(string $from, string $to, string $mode, string $expectedFrom, string $expectedTo): void
    {
        $compared = (new ReportParameters(CarbonImmutable::parse($from), CarbonImmutable::parse($to)))
            ->comparedWith($mode);

        $this->assertSame(
            [$expectedFrom, $expectedTo],
            [$compared->from->toDateString(), $compared->to->toDateString()],
            sprintf('%s to %s, %s', $from, $to, $mode),
        );
    }

    private int $queries = 0;

    private bool $listening = false;

    private function countQueries(callable $callback): int
    {
        // One listener for the whole test: each call to DB::listen adds
        // another, and a second one would count every query twice.
        if (! $this->listening) {
            DB::listen(function (QueryExecuted $query): void {
                $this->queries++;
            });
            $this->listening = true;
        }

        $before = $this->queries;
        $callback();

        return $this->queries - $before;
    }

    private function book(int $inDays, int $outDays, ?Listing $listing = null): Reservation
    {
        return $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing ?? $this->listing,
            checkIn: CarbonImmutable::today()->addDays($inDays),
            checkOut: CarbonImmutable::today()->addDays($outDays),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: [
                'first_name' => 'Marta',
                'last_name' => 'Example',
                'email' => 'guest-'.uniqid().'@example.com',
            ],
            bookedAt: CarbonImmutable::today()->subDays(400),
            recordsExistingStay: $inDays < 0,
        ));
    }
}
