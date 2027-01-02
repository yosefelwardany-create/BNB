<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Home\Concerns\BuildsHome;
use Tests\TestCase;

/**
 * The front of Home is one short line from each agent. Each says the one
 * thing that matters most at its own property, and nothing it does not know.
 */
class HomeLinesTest extends TestCase
{
    use BuildsHome, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHome();
    }

    /** A waiting guest comes before a booking change at the same place, and only the first is red. */
    public function test_an_agent_says_its_most_pressing_thing_first(): void
    {
        $this->waiting($this->loft, 'Maya Lindqvist', 'The heating is out.');
        $this->stay($this->studio, '2026-12-12', '2026-12-15');

        $loft = $this->says($this->loft);

        $this->assertSame('urgent', $loft['level']);
        $this->assertSame('Maya Lindqvist is waiting for a person', $loft['text']);
        $this->assertStringStartsWith('The heating is out.', $loft['detail']);
        // Pressing the line opens exactly this matter.
        $this->assertSame('guest_waiting:'.$this->loft->getKey(), $loft['key']);
    }

    /** No photo check and no recorded clean: the arrival is told, and readiness is not claimed. */
    public function test_an_arrival_nobody_recorded_a_clean_for_is_not_called_ready(): void
    {
        $this->stay($this->studio, '2026-12-12', '2026-12-15');

        $studio = $this->says($this->studio);

        $this->assertSame('info', $studio['level']);
        $this->assertStringContainsString(' arrives at ', $studio['text']);
        $this->assertStringNotContainsString('ready', $studio['text']);
        $this->assertSame('Whether it is clean is not recorded.', $studio['detail']);
        $this->assertNull($studio['key']);
    }

    public function test_a_quiet_place_says_who_is_there_or_that_it_is_empty(): void
    {
        $this->stay($this->loft, '2026-12-10', '2026-12-16');

        $this->assertSame('calm', $this->says($this->loft)['level']);
        $this->assertStringEndsWith(' stays until 16 Dec', $this->says($this->loft)['text']);
        $this->assertSame('Empty tonight', $this->says($this->studio)['text']);
    }

    public function test_an_agent_that_is_off_says_so(): void
    {
        app(AgentBriefStore::class)->save($this->villa, ['enabled' => false, 'bot_name' => 'Clara']);

        $this->assertSame('Off. You answer the guests here', $this->says($this->villa)['text']);
    }

    /** The slip belongs to the places that lost the nights, and is told once by each. */
    public function test_lost_nights_are_told_by_the_agent_whose_nights_they_are(): void
    {
        // Last week the loft had 4 nights and the studio 1. This week, none.
        $this->slept($this->stay($this->loft, '2026-11-28', '2026-12-02', ['status' => 'checked_out']));
        $this->slept($this->stay($this->studio, '2026-11-29', '2026-11-30', ['status' => 'checked_out']));

        $this->assertSame('4 fewer nights booked this week', $this->says($this->loft)['text']);
        // One night is not news.
        $this->assertSame('Empty tonight', $this->says($this->studio)['text']);
        $this->assertStringStartsWith('Occupancy this week is 0%, down from ', $this->getJson('/api/v1/home/room')->json('data.brief.slip'));
    }

    public function test_the_day_in_figures_is_for_people_who_may_see_bookings(): void
    {
        $this->stay($this->loft, '2026-12-10', '2026-12-16');
        $this->stay($this->studio, '2026-12-12', '2026-12-15');

        $glance = $this->getJson('/api/v1/home/room')->json('data.brief.glance');
        $this->assertSame([3, 1, 2], [$glance['properties'], $glance['arrivals'], $glance['staying']]);

        $this->deny($this->nora, 'reservations.view');

        $room = $this->getJson('/api/v1/home/room')->assertOk()->json('data');
        $this->assertNull($room['brief']['glance']);
        $this->assertSame(['All quiet'], array_values(array_unique(array_column(array_column($room['agents'], 'says'), 'text'))));
    }

    /** The nights of a stay as they are sold, which is what occupancy is counted from. */
    private function slept(Reservation $stay): void
    {
        for ($night = $stay->check_in_date; $night->lt($stay->check_out_date); $night = $night->addDay()) {
            DB::table('reservation_nights')->insert([
                'id' => (string) Str::ulid(),
                'organization_id' => $stay->organization_id,
                'reservation_id' => $stay->getKey(),
                'stay_date' => $night->toDateString(),
                'rate_amount' => 10_000,
                'currency' => $stay->currency,
            ]);
        }
    }

    /** @return array{level: string, text: string, detail: string|null, key: string|null, deadline_at: string|null} */
    private function says(Property $property): array
    {
        return collect($this->getJson('/api/v1/home/room')->assertOk()->json('data.agents'))->firstWhere('property_id', $property->getKey())['says'];
    }
}
