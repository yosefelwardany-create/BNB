<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Choosing when a message goes, the way people think about it.
 *
 * "Tomorrow morning", "the day before check-in", "two days before check-in at
 * 10:00": the server works each one out on the property's clock, so what the
 * picker shows is the moment the scheduler will use.
 */
class ScheduleOptionsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $staff;

    private Reservation $reservation;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 14:20:00', 'UTC'));

        $this->organization = $this->createOrganization(['base_currency' => 'CAD']);
        $property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'currency' => 'CAD',
            'base_rate' => 10000,
            'max_occupancy' => 4,
            'timezone' => 'America/Toronto',
            'check_in_time' => '16:00',
            'check_out_time' => '11:00',
        ]);
        $listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'CAD',
            'minimum_nights' => 1,
        ]);
        $this->staff = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);

        $this->reservation = $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing,
            checkIn: CarbonImmutable::parse('2026-12-20'),
            checkOut: CarbonImmutable::parse('2026-12-23'),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: ['first_name' => 'Test', 'last_name' => 'Guest', 'email' => 'guest@example.test'],
            bookedAt: CarbonImmutable::now(),
        ));
        $this->conversation = $this->app->make(ConversationService::class)->forReservation($this->reservation);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_quick_picks_are_worked_out_on_the_property_clock(): void
    {
        $options = collect(
            $this->asStaff()->getJson($this->url('schedule-options'))
                ->assertOk()
                ->assertJsonPath('meta.timezone', 'America/Toronto')
                ->json('data'),
        )->keyBy('key');

        $this->assertSame(
            ['in_1_hour', 'tomorrow_morning', 'tomorrow_evening', 'day_before_check_in', 'check_in_morning',
                'day_after_check_in', 'day_before_check_out', 'check_out_day', 'after_check_out'],
            $options->keys()->all(),
        );
        $this->assertSame('2026-12-09T15:20:00+00:00', $options['in_1_hour']['send_at']);
        $this->assertSame('2026-12-10T14:00:00+00:00', $options['tomorrow_morning']['send_at']);
        $this->assertSame('2026-12-19T15:00:00+00:00', $options['day_before_check_in']['send_at']);
        $this->assertSame('2026-12-20T14:00:00+00:00', $options['check_in_morning']['send_at']);
        $this->assertSame('2026-12-23T18:00:00+00:00', $options['after_check_out']['send_at']);
        $this->assertNull($options['check_in_morning']['unavailable']);
    }

    public function test_stay_picks_say_why_they_cannot_be_used(): void
    {
        // The stay is under way: the day before check-in has gone.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 12:00:00', 'UTC'));

        $options = collect($this->asStaff()->getJson($this->url('schedule-options'))->assertOk()->json('data'))->keyBy('key');

        $this->assertNull($options['day_before_check_in']['send_at']);
        $this->assertSame('That time has already passed.', $options['day_before_check_in']['unavailable']);
        $this->assertNull($options['day_before_check_out']['unavailable']);

        // A thread with no booking has no check-in to count from.
        $this->conversation->forceFill(['reservation_id' => null])->save();
        $options = collect($this->asStaff()->getJson($this->url('schedule-options'))->assertOk()->json('data'))->keyBy('key');

        $this->assertSame('This conversation has no booking with dates.', $options['check_out_day']['unavailable']);
        $this->assertNotNull($options['tomorrow_morning']['send_at']);
    }

    public function test_a_rule_somebody_writes_is_worked_out_before_it_is_saved(): void
    {
        $this->asStaff()->postJson($this->url('schedule-preview'), [
            'timing' => ['anchor' => 'check_in', 'offset_minutes' => -2 * 1440, 'time' => '10:00'],
        ])->assertOk()
            ->assertJsonPath('data.send_at', '2026-12-18T15:00:00+00:00')
            ->assertJsonPath('data.label', '2 days before check-in at 10:00');

        $this->asStaff()->postJson($this->url('schedule-preview'), [
            'timing' => ['anchor' => 'check_in', 'offset_minutes' => -30 * 1440, 'time' => '10:00'],
        ])->assertUnprocessable()->assertJsonPath('message', 'That time has already passed.');

        $this->asStaff()->postJson($this->url('schedule-preview'), [
            'timing' => ['anchor' => 'check_in', 'time' => '99:00'],
        ])->assertUnprocessable();
    }

    public function test_a_message_queued_by_rule_keeps_the_rule_and_the_booking(): void
    {
        $this->asStaff()->postJson($this->url('scheduled'), [
            'body' => 'See you on Sunday.',
            'timing' => ['anchor' => 'check_in', 'offset_minutes' => -1440, 'time' => '10:00'],
        ])->assertCreated()
            ->assertJsonPath('data.send_at', '2026-12-19T15:00:00+00:00')
            ->assertJsonPath('data.timing_label', '1 day before check-in at 10:00')
            ->assertJsonPath('data.source', 'staff')
            ->assertJsonPath('data.template', null);

        $scheduled = ScheduledMessage::query()->sole();
        $this->assertSame($this->reservation->getKey(), $scheduled->reservation_id);
        $this->assertSame('check_in', $scheduled->timing['anchor']);
    }

    public function test_choosing_an_exact_time_or_new_words_is_recorded_as_an_edit(): void
    {
        $scheduled = ScheduledMessage::query()->create([
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $this->conversation->getKey(),
            'created_by_id' => $this->staff->getKey(),
            'reservation_id' => $this->reservation->getKey(),
            'body' => 'See you on Sunday.',
            'send_at' => '2026-12-19 15:00:00',
            'timing' => ['anchor' => 'check_in', 'offset_minutes' => -1440, 'time' => '10:00', 'at' => null],
        ]);

        $this->asStaff()->patchJson("/api/v1/scheduled-messages/{$scheduled->getKey()}", [
            'send_at' => '2026-12-18T15:00:00+00:00',
        ])->assertOk()->assertJsonPath('data.timing_label', null);

        $scheduled->refresh();
        $this->assertNull($scheduled->timing);
        $this->assertNotNull($scheduled->edited_at);
    }

    private function url(string $path): string
    {
        return "/api/v1/conversations/{$this->conversation->getKey()}/{$path}";
    }

    private function asStaff(): static
    {
        return $this->actingAsUser($this->staff, $this->organization);
    }
}
