<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Support\ScheduleTiming;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * "Two days before check-in at 10:00", worked out to a real moment.
 *
 * Every time is the property's own clock: 10:00 in Toronto is 15:00 in UTC in
 * winter, and a guest must not get the morning message at 5am.
 */
class ScheduleTimingTest extends TestCase
{
    use RefreshDatabase;

    private Reservation $reservation;

    protected function setUp(): void
    {
        parent::setUp();

        // A Wednesday in winter, so Toronto is UTC-5.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 14:20:00', 'UTC'));

        $organization = $this->createOrganization(['base_currency' => 'CAD']);
        $property = Property::factory()->active()->create([
            'organization_id' => $organization->getKey(),
            'currency' => 'CAD',
            'base_rate' => 10000,
            'max_occupancy' => 4,
            'timezone' => 'America/Toronto',
            'check_in_time' => '16:00',
            'check_out_time' => '11:00',
        ]);
        $listing = Listing::factory()->published()->create([
            'organization_id' => $organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'CAD',
            'minimum_nights' => 1,
        ]);

        $this->reservation = $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing,
            checkIn: CarbonImmutable::parse('2026-12-20'),
            checkOut: CarbonImmutable::parse('2026-12-23'),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: ['first_name' => 'Test', 'last_name' => 'Guest', 'email' => 'guest@example.test'],
            bookedAt: CarbonImmutable::now(),
        ));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_days_before_check_in_at_a_time_of_day_is_read_on_the_property_clock(): void
    {
        $timing = ScheduleTiming::fromArray(['anchor' => 'check_in', 'offset_minutes' => -2 * 1440, 'time' => '10:00']);

        $this->assertSame('2026-12-18T15:00:00+00:00', $timing->momentFor($this->reservation)?->toIso8601String());
        $this->assertSame('2 days before check-in at 10:00', $timing->describe());
    }

    public function test_without_a_time_of_day_it_follows_the_check_in_or_check_out_time(): void
    {
        $arrival = ScheduleTiming::fromArray(['anchor' => 'check_in', 'offset_minutes' => 0]);
        $after = ScheduleTiming::fromArray(['anchor' => 'check_out', 'offset_minutes' => 120]);

        // 16:00 and 13:00 in Toronto.
        $this->assertSame('2026-12-20T21:00:00+00:00', $arrival->momentFor($this->reservation)?->toIso8601String());
        $this->assertSame('At check-in', $arrival->describe());
        $this->assertSame('2026-12-23T18:00:00+00:00', $after->momentFor($this->reservation)?->toIso8601String());
        $this->assertSame('2 hours after check-out', $after->describe());
    }

    public function test_the_day_of_check_out_and_the_day_after_check_in(): void
    {
        $this->assertSame(
            'Check-out day at 09:00',
            ScheduleTiming::fromArray(['anchor' => 'check_out', 'offset_minutes' => 0, 'time' => '09:00'])->describe(),
        );
        $this->assertSame(
            '1 day after check-in at 10:00',
            ScheduleTiming::fromArray(['anchor' => 'check_in', 'offset_minutes' => 1440, 'time' => '10:00'])->describe(),
        );
    }

    public function test_from_now_is_read_on_the_property_clock_too(): void
    {
        $tomorrow = ScheduleTiming::fromArray(['anchor' => 'now', 'offset_minutes' => 1440, 'time' => '09:00']);
        $hour = ScheduleTiming::fromArray(['anchor' => 'now', 'offset_minutes' => 60]);

        // 9:20 in Toronto now; tomorrow at nine there is 14:00 UTC.
        $this->assertSame('2026-12-10T14:00:00+00:00', $tomorrow->momentFor($this->reservation)?->toIso8601String());
        $this->assertSame('Tomorrow at 09:00', $tomorrow->describe());
        $this->assertSame('2026-12-09T15:20:00+00:00', $hour->momentFor(null, 'America/Toronto')?->toIso8601String());
        $this->assertSame('In 1 hour', $hour->describe());
    }

    public function test_a_fixed_date_is_that_wall_time_where_the_property_is(): void
    {
        $timing = ScheduleTiming::fromArray(['anchor' => 'absolute', 'at' => '2026-12-31 10:00']);

        $this->assertSame('2026-12-31T15:00:00+00:00', $timing->momentFor($this->reservation)?->toIso8601String());
        // The same rule for a property in Lisbon is ten o'clock there.
        $this->assertSame('2026-12-31T10:00:00+00:00', $timing->momentFor(null, 'Europe/Lisbon')?->toIso8601String());
        $this->assertSame('On 2026-12-31 at 10:00', $timing->describe());
    }

    public function test_a_stay_relative_rule_needs_a_stay(): void
    {
        $timing = ScheduleTiming::fromArray(['anchor' => 'check_in', 'offset_minutes' => 0, 'time' => '09:00']);

        $this->assertNull($timing->momentFor(null, 'America/Toronto'));
        $this->assertTrue($timing->needsStay());
    }

    public function test_it_round_trips_and_refuses_nonsense(): void
    {
        $timing = ScheduleTiming::fromArray(['anchor' => 'check_out', 'offset_minutes' => -1440, 'time' => '18:00']);

        $this->assertSame(
            ['anchor' => 'check_out', 'offset_minutes' => -1440, 'time' => '18:00', 'at' => null],
            $timing->toArray(),
        );

        $this->expectException(InvalidArgumentException::class);
        ScheduleTiming::fromArray(['anchor' => 'check_in', 'time' => '25:00']);
    }
}
