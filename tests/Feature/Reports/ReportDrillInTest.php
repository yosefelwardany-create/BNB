<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Domain\Listings\Models\Listing;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Organization\Models\Organization;
use App\Domain\OwnerAccounting\Models\OwnerStatement;
use App\Domain\Owners\Models\Owner;
use App\Domain\Payments\Services\PaymentService;
use App\Domain\Properties\Models\Property;
use App\Domain\Reports\DataObjects\ReportParameters;
use App\Domain\Reports\Services\ReportExporter;
use App\Domain\Reports\Services\ReportRegistry;
use App\Domain\Reports\Support\ReportBuckets;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationCharge;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Users\Models\Permission;
use App\Domain\Users\Models\Role;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Drilling into a report.
 *
 * A drill-in is the same report filtered to one property (or, for owner
 * accounting, one owner), with the period drawn as a time series. Three
 * things are protected here: the filtered report is the report, not a
 * lookalike; the series adds up to the totals beside it; and somebody kept to
 * some properties cannot drill into, or add up, the others.
 */
class ReportDrillInTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $flores;

    private Property $mar;

    private Listing $floresListing;

    private Listing $marListing;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);

        [$this->flores, $this->floresListing] = $this->property('Casa das Flores');
        [$this->mar, $this->marListing] = $this->property('Vista do Mar');

        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
    }

    // ------------------------------------------------------------------
    // The filtered report
    // ------------------------------------------------------------------

    public function test_a_property_drill_in_is_the_same_report_filtered_to_that_property(): void
    {
        $this->book($this->floresListing, -10, -7);
        $this->book($this->marListing, -12, -8);

        $response = $this->actingAsUser($this->admin, $this->organization)
            ->getJson($this->url('occupancy', ['property_ids' => [$this->flores->getKey()], 'series' => 1]))
            ->assertOk();

        $this->assertSame([$this->flores->getKey()], array_column($response->json('rows'), 'property_id'));
        $this->assertSame(3, $response->json('totals.nights_sold'));

        $report = $this->app->make(ReportRegistry::class)->make('occupancy');
        $expected = $this->app->make(ReportExporter::class)->toArray($report, $report->run(ReportParameters::fromArray([
            'from' => $this->periodFrom(),
            'to' => $this->periodTo(),
            'property_ids' => [$this->flores->getKey()],
        ])));

        $this->assertEquals($expected['totals'], $response->json('totals'));

        // The series is by day for a month, and adds up to the totals.
        $this->assertSame('day', $response->json('series.bucket'));
        $this->assertCount(30, $response->json('series.points'));
        $this->assertSame(3, array_sum(array_column(array_column($response->json('series.points'), 'values'), 'nights_sold')));
        $this->assertSame(30, array_sum(array_column(array_column($response->json('series.points'), 'values'), 'nights_available')));
        $this->assertSame(
            $response->json('totals.accommodation_revenue.amount'),
            array_sum(array_map(
                fn (array $point): int => $point['values']['accommodation_revenue']['amount'],
                $response->json('series.points'),
            )),
        );

        // What a row drills into, said by the report rather than guessed by
        // the screen.
        $this->assertSame('property_ids', $response->json('report.drill.param'));
        $this->assertSame('property_id', $response->json('report.drill.field'));
        $this->assertSame(['property_id'], $response->json('report.row_key'));
        $this->assertSame('up', $response->json('report.directions.revpar'));
    }

    public function test_the_comparison_draws_its_own_series(): void
    {
        $this->book($this->floresListing, -40, -37);
        $this->book($this->floresListing, -10, -8);

        $response = $this->actingAsUser($this->admin, $this->organization)
            ->getJson($this->url('occupancy', [
                'property_ids' => [$this->flores->getKey()],
                'series' => 1,
                'compare' => 'previous_period',
            ]))
            ->assertOk();

        $this->assertCount(30, $response->json('comparison.series.points'));
        $this->assertSame(3, array_sum(array_column(array_column($response->json('comparison.series.points'), 'values'), 'nights_sold')));
        $this->assertSame($response->json('comparison.from'), $response->json('comparison.series.points.0.start'));
    }

    public function test_every_report_draws_a_series_that_adds_up_to_its_totals(): void
    {
        $stay = $this->book($this->floresListing, -10, -7);
        $this->book($this->marListing, -5, -3);
        $this->book($this->floresListing, 3, 5);

        // A payment, a tax charge, two tasks and an owner statement, so that
        // every report has something to draw.
        $this->app->make(PaymentService::class)->charge(Money::of(20000, 'EUR'), $stay);

        ReservationCharge::query()->create([
            'organization_id' => $this->organization->getKey(),
            'reservation_id' => $stay->getKey(),
            'kind' => ReservationCharge::KIND_TAX,
            'code' => 'CITY',
            'label' => 'City tax',
            'quantity' => 1,
            'unit_amount' => 600,
            'amount' => 600,
            'currency' => 'EUR',
        ]);

        $tasks = $this->app->make(TaskService::class);
        $late = $tasks->create([
            'kind' => TaskKind::Cleaning,
            'title' => 'Turnover',
            'property_id' => $this->flores->getKey(),
            'due_at' => CarbonImmutable::today()->subDays(6)->setTime(11, 0),
        ]);
        $late->forceFill(['status' => 'completed', 'completed_at' => CarbonImmutable::today()->subDays(6)->setTime(15, 0)])->save();
        $tasks->create([
            'kind' => TaskKind::Maintenance,
            'title' => 'Boiler',
            'property_id' => $this->flores->getKey(),
            'due_at' => CarbonImmutable::today()->subDays(2)->setTime(11, 0),
        ]);

        $owner = $this->owner('Example');
        $this->statement($owner, CarbonImmutable::today()->subMonthNoOverflow()->startOfMonth(), 50000, 30000);

        $from = CarbonImmutable::today()->subDays(59)->toDateString();
        $to = CarbonImmutable::today()->toDateString();

        $sums = [
            'occupancy' => ['nights_sold', 'nights_sold'],
            'payment_reconciliation' => ['gross_captured', 'gross_captured'],
            'tax_liability' => ['total_charged', 'total_charged'],
            'housekeeping' => ['total', 'total'],
            'owner_profit_and_loss' => ['net_due', 'net_due'],
        ];

        foreach ($sums as $key => [$seriesColumn, $totalColumn]) {
            $response = $this->actingAsUser($this->admin, $this->organization)
                ->getJson("/api/v1/reports/{$key}?from={$from}&to={$to}&series=1")
                ->assertOk();

            $total = $response->json("totals.{$totalColumn}");
            $sum = array_sum(array_map(
                fn (array $point): int => is_array($point['values'][$seriesColumn])
                    ? $point['values'][$seriesColumn]['amount']
                    : $point['values'][$seriesColumn],
                $response->json('series.points'),
            ));

            $this->assertSame(is_array($total) ? $total['amount'] : $total, $sum, $key);
            $this->assertNotEmpty($response->json('series.columns'), $key);
            $this->assertNotSame(0, $sum, $key);
        }

        // Sixty days is drawn by the week, counted from the first day of the
        // period so a comparison lines up bucket for bucket.
        $weekly = $this->actingAsUser($this->admin, $this->organization)
            ->getJson("/api/v1/reports/housekeeping?from={$from}&to={$to}&series=1")
            ->assertOk();
        $this->assertSame('week', $weekly->json('series.bucket'));
        $this->assertSame($from, $weekly->json('series.points.0.start'));
        // The late clean was due 53 days into the period: the eighth week.
        $this->assertSame(1, $weekly->json('series.points.7.values.completed_late'));
        $this->assertSame(0, $weekly->json('series.points.7.values.on_time'));

        // The mix over time is split by source, and adds up to room revenue.
        $mix = $this->actingAsUser($this->admin, $this->organization)
            ->getJson("/api/v1/reports/source_mix?from={$from}&to={$to}&series=1")
            ->assertOk();
        $revenue = 0;
        foreach ($mix->json('series.points') as $point) {
            foreach ($point['values'] as $money) {
                $revenue += $money['amount'];
            }
        }
        $this->assertSame($mix->json('totals.accommodation_revenue.amount'), $revenue);

        // Arrivals and departures, day by day, match the counts.
        $movements = $this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/reports/arrivals_departures?'.http_build_query(['from' => $from, 'to' => CarbonImmutable::today()->addDays(29)->toDateString(), 'series' => 1]))
            ->assertOk();
        $this->assertSame(
            $movements->json('meta.arrivals'),
            array_sum(array_column(array_column($movements->json('series.points'), 'values'), 'arrivals')),
        );
        $this->assertSame(
            $movements->json('meta.departures'),
            array_sum(array_column(array_column($movements->json('series.points'), 'values'), 'departures')),
        );
        $this->assertSame($this->flores->getKey(), $movements->json('rows.0.property_id'));
    }

    public function test_the_owner_report_drills_in_by_owner(): void
    {
        $first = $this->owner('First');
        $second = $this->owner('Second');

        $this->statement($first, CarbonImmutable::today()->subMonthNoOverflow()->startOfMonth(), 50000, 30000);
        $this->statement($second, CarbonImmutable::today()->subMonthNoOverflow()->startOfMonth(), 70000, 40000);

        $period = ['period' => 'last_month'];

        $all = $this->actingAsUser($this->admin, $this->organization)
            ->getJson($this->url('owner_profit_and_loss', $period))
            ->assertOk();

        $this->assertCount(2, $all->json('rows'));
        $this->assertSame('owner_id', $all->json('report.drill.param'));
        $this->assertFalse($all->json('report.by_property'));

        $one = $this->actingAsUser($this->admin, $this->organization)
            ->getJson($this->url('owner_profit_and_loss', $period + ['owner_id' => $first->getKey(), 'series' => 1]))
            ->assertOk();

        $this->assertSame([$first->getKey()], array_column($one->json('rows'), 'owner_id'));
        $this->assertSame(30000, $one->json('totals.net_due.amount'));

        // Statements are monthly, so the owner series is too.
        $this->assertSame('month', $one->json('series.bucket'));
        $this->assertSame(30000, $one->json('series.points.0.values.net_due.amount'));
    }

    // ------------------------------------------------------------------
    // Property restrictions
    // ------------------------------------------------------------------

    public function test_somebody_kept_to_some_properties_cannot_drill_into_another(): void
    {
        $this->book($this->floresListing, -10, -7);
        $this->book($this->marListing, -12, -8);

        $member = $this->restrictedTo([$this->flores]);

        // Their own property: fine.
        $this->actingAsUser($member, $this->organization)
            ->getJson($this->url('occupancy', ['property_ids' => [$this->flores->getKey()]]))
            ->assertOk();

        // Somebody else's: refused, rather than quietly answered with zeros
        // that read as "that property earned nothing".
        $this->actingAsUser($member, $this->organization)
            ->getJson($this->url('occupancy', ['property_ids' => [$this->mar->getKey()]]))
            ->assertForbidden();

        $this->actingAsUser($member, $this->organization)
            ->getJson($this->url('occupancy', ['property_ids' => [$this->flores->getKey(), $this->mar->getKey()]]))
            ->assertForbidden();

        // And the unfiltered report adds up only what they may see, here and
        // in the file they take away.
        $response = $this->actingAsUser($member, $this->organization)
            ->getJson($this->url('occupancy', ['compare' => 'previous_period']))
            ->assertOk();

        $this->assertSame([$this->flores->getKey()], array_column($response->json('rows'), 'property_id'));
        $this->assertSame(3, $response->json('totals.nights_sold'));
        $this->assertSame([$this->flores->getKey()], $response->json('parameters.filters.property_ids'));

        $csv = $this->actingAsUser($member, $this->organization)
            ->get($this->url('occupancy/export', []))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('Casa das Flores', $csv);
        $this->assertStringNotContainsString('Vista do Mar', $csv);
    }

    public function test_somebody_kept_to_no_properties_has_nothing_to_report(): void
    {
        $this->book($this->floresListing, -10, -7);

        $member = $this->restrictedTo([]);

        // An empty list is not "no filter", which would be everything.
        $this->actingAsUser($member, $this->organization)
            ->getJson($this->url('occupancy', []))
            ->assertForbidden();
    }

    public function test_an_unrestricted_member_still_sees_every_property(): void
    {
        $this->book($this->floresListing, -10, -7);
        $this->book($this->marListing, -12, -8);

        $member = $this->withPermissions(['reports.view', 'revenue.view']);

        $response = $this->actingAsUser($member, $this->organization)
            ->getJson($this->url('occupancy', []))
            ->assertOk();

        $this->assertCount(2, $response->json('rows'));
        $this->assertSame(7, $response->json('totals.nights_sold'));
        $this->assertSame([], $response->json('parameters.filters'));
    }

    // ------------------------------------------------------------------
    // Buckets
    // ------------------------------------------------------------------

    public function test_the_bucket_follows_the_length_of_the_period(): void
    {
        $week = ReportBuckets::for(new ReportParameters(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-03-31')));

        $this->assertSame('week', $week->size);
        $this->assertSame(['start' => '2026-01-01', 'end' => '2026-01-07'], $week->all()[0]);
        $this->assertSame(['start' => '2026-03-26', 'end' => '2026-03-31'], $week->all()[12]);
        $this->assertCount(13, $week->all());
        $this->assertSame('2026-01-08', $week->startOf('2026-01-14'));

        $month = ReportBuckets::for(new ReportParameters(CarbonImmutable::parse('2025-12-11'), CarbonImmutable::parse('2026-12-11')));

        $this->assertSame('month', $month->size);
        $this->assertSame(['start' => '2025-12-11', 'end' => '2025-12-31'], $month->all()[0]);
        $this->assertSame(['start' => '2026-12-01', 'end' => '2026-12-11'], $month->all()[12]);
        $this->assertSame('2026-02-01', $month->startOf('2026-02-28'));

        $day = ReportBuckets::for(new ReportParameters(CarbonImmutable::parse('2024-02-01'), CarbonImmutable::parse('2024-02-29')));

        $this->assertSame('day', $day->size);
        $this->assertCount(29, $day->all());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function periodFrom(): string
    {
        return CarbonImmutable::today()->subDays(29)->toDateString();
    }

    private function periodTo(): string
    {
        return CarbonImmutable::today()->toDateString();
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function url(string $path, array $query): string
    {
        if (! isset($query['period'])) {
            $query += ['from' => $this->periodFrom(), 'to' => $this->periodTo()];
        }

        return "/api/v1/reports/{$path}?".http_build_query($query);
    }

    /**
     * @return array{0: Property, 1: Listing}
     */
    private function property(string $name): array
    {
        $property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'currency' => 'EUR',
            'base_rate' => 10000,
            'max_occupancy' => 4,
            'name' => $name,
            'activated_at' => CarbonImmutable::today()->subYear(),
        ]);

        $listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'EUR',
            'minimum_nights' => 1,
        ]);

        return [$property, $listing];
    }

    /**
     * @param  list<Property>  $properties
     */
    private function restrictedTo(array $properties): User
    {
        $member = $this->withPermissions(['reports.view', 'revenue.view', 'reports.export']);

        $membership = $member->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();

        foreach ($properties as $property) {
            $membership->properties()->attach($property->getKey());
        }

        $this->app->make(AccessControl::class)->forget($membership);

        return $member;
    }

    /**
     * @param  list<string>  $permissions
     */
    private function withPermissions(array $permissions): User
    {
        $role = Role::query()->create([
            'organization_id' => $this->organization->getKey(),
            'slug' => 'test-role-'.Str::lower(Str::random(8)),
            'name' => 'Test role',
        ]);

        $role->permissions()->sync(Permission::query()->whereIn('name', $permissions)->pluck('id'));

        $user = $this->createUser($this->organization, [$role->slug]);

        $this->app->make(AccessControl::class)->flushMemo();

        return $user->fresh();
    }

    private function owner(string $name): Owner
    {
        return Owner::query()->create([
            'organization_id' => $this->organization->getKey(),
            'type' => 'individual',
            'first_name' => 'Owner',
            'last_name' => $name,
            'display_name' => 'Owner '.$name,
            'email' => Str::lower($name).'@example.com',
            'payout_currency' => 'EUR',
        ]);
    }

    private function statement(Owner $owner, CarbonImmutable $month, int $gross, int $net): OwnerStatement
    {
        $statement = OwnerStatement::query()->create([
            'organization_id' => $this->organization->getKey(),
            'owner_id' => $owner->getKey(),
            'reference' => 'OS-'.Str::random(8),
            'period_start' => $month->startOfMonth()->toDateString(),
            'period_end' => $month->endOfMonth()->toDateString(),
            'currency' => 'EUR',
            'gross_revenue' => $gross,
            'net_due' => $net,
            'payout_amount' => $net,
            'closing_balance' => $net,
            'nights_sold' => 4,
        ]);

        $statement->forceFill(['status' => OwnerStatement::STATUS_SENT, 'sent_at' => now()])->save();

        return $statement;
    }

    private function book(Listing $listing, int $inDays, int $outDays): Reservation
    {
        return $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing,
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
