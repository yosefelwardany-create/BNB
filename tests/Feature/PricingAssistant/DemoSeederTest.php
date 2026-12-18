<?php

declare(strict_types=1);

namespace Tests\Feature\PricingAssistant;

use App\Domain\Reservations\Models\Reservation;
use Database\Seeders\PricingAssistantDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The demo history for the pricing bot's screenshots: a year of bookings on
 * the first organization's properties, written like an import, so nothing
 * reaches a guest or a channel.
 */
class DemoSeederTest extends TestCase
{
    use PricingAssistantFixtures;
    use RefreshDatabase;

    public function test_it_gives_each_property_a_year_of_history_and_a_gap_once(): void
    {
        $this->setUpPricingAssistant();
        [$second] = $this->pricedProperty('Garden House');
        Queue::fake();

        $this->seed(PricingAssistantDemoSeeder::class);

        $seeded = Reservation::query()->where('metadata->seeded_by', PricingAssistantDemoSeeder::MARK);
        $this->assertGreaterThan(40, (clone $seeded)->where('property_id', $this->property->getKey())->count());
        $this->assertGreaterThan(40, (clone $seeded)->where('property_id', $second->getKey())->count());
        $this->assertTrue((clone $seeded)->where('check_in_date', '>', '2026-03-02')->exists());
        $this->assertSame(0, (clone $seeded)->whereNull('booked_at')->count());

        // No night is sold twice.
        $doubled = DB::table('reservation_nights')
            ->join('reservations', 'reservations.id', '=', 'reservation_nights.reservation_id')
            ->select('reservations.property_id', 'reservation_nights.stay_date')
            ->groupBy('reservations.property_id', 'reservation_nights.stay_date')
            ->havingRaw('count(*) > 1')
            ->get()
            ->count();
        $this->assertSame(0, $doubled);

        // The bot finds the one-night gap left on the first property.
        $gaps = array_filter($this->suggest()['suggestions'], fn (array $suggestion): bool => $suggestion['kind'] === 'gap_night');
        $this->assertContains('2026-03-14', array_map(fn (array $suggestion): string => $suggestion['dates']['from'], $gaps));

        // Nothing was sent or queued, and a second run changes nothing.
        Http::assertNothingSent();
        Queue::assertNothingPushed();

        $count = Reservation::query()->count();
        $this->seed(PricingAssistantDemoSeeder::class);
        $this->assertSame($count, Reservation::query()->count());
    }
}
