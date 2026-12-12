<?php

declare(strict_types=1);

namespace Tests\Feature\Reservations;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Operations\Enums\TaskPriority;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskComment;
use App\Domain\Operations\Services\TurnoverScheduler;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Reservations\Models\ReservationRevision;
use App\Domain\Reservations\Services\BookedRate;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Users\Models\Permission;
use App\Domain\Users\Models\Role;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Change requests on a booking Habitat owns, logged by staff from a thread.
 *
 * Accepting one changes the booking here: dates through the reservation
 * service (availability re-checked), times on the booking, the total the
 * person accepted, a revision and an audit entry; then the cleaning is
 * rescheduled and, where its window got too short or somebody already has
 * it, flagged. A collision with another booking refuses the change and says
 * with whom. Every name here is made up; nothing reaches a guest.
 */
class ChangeRequestTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private Listing $listing;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);
        $this->property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'currency' => 'EUR',
            'base_rate' => 10000,
            'cleaning_fee' => 5000,
            'max_occupancy' => 6,
            'cleaning_duration_minutes' => 120,
            'check_in_time' => '15:00',
            'check_out_time' => '11:00',
        ]);
        $this->listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'currency' => 'EUR',
            'minimum_nights' => 1,
        ]);
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN], ['first_name' => 'Morgan', 'last_name' => 'Manager']);
    }

    public function test_a_logged_late_check_out_is_summarised_and_applied_with_a_revision_and_an_audit_trail(): void
    {
        $reservation = $this->book(20, 3, 'Casey');
        $conversation = $this->threadFor($reservation);

        $logged = $this->asAdmin()->postJson($this->url($reservation), [
            'kind' => 'late_check_out',
            'check_out_time' => '13:00',
            'guest_note' => 'Our flight is in the evening.',
            'conversation_id' => $conversation->getKey(),
        ])->assertCreated();

        $logged->assertJsonPath('data.origin', 'staff')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.summary.kind', 'late_check_out')
            ->assertJsonPath('data.summary.kind_label', 'Late check-out')
            ->assertJsonPath('data.summary.current.check_out_time', '11:00')
            ->assertJsonPath('data.summary.requested.check_out_time', '13:00')
            ->assertJsonPath('data.summary.nights_change', 0)
            ->assertJsonPath('data.summary.total.source', 'unchanged')
            ->assertJsonPath('data.summary.total.direction', 'none')
            ->assertJsonPath('data.summary.currency', 'EUR')
            ->assertJsonPath('data.summary.guest_note', 'Our flight is in the evening.')
            ->assertJsonPath('data.decision.route', 'habitat')
            ->assertJsonPath('data.decision.can_accept', true)
            ->assertJsonPath('data.conversation_id', $conversation->getKey())
            ->assertJsonPath('data.created_by', 'Morgan Manager');

        $id = $logged->json('data.id');
        $this->assertSame(ReservationAlterationRequest::ORIGIN_STAFF, ReservationAlterationRequest::query()->find($id)->origin);
        $this->assertSame((int) $reservation->grand_total, $logged->json('data.summary.total.requested.amount'));

        // Nothing changed on the booking yet.
        $this->assertNull($reservation->fresh()->check_out_time);

        $this->resolve($reservation, $id, 'accept')->assertOk()
            ->assertJsonPath('data.status', 'accepted')
            ->assertJsonPath('data.outcome.state', 'applied')
            ->assertJsonPath('data.resolved_by', 'Morgan Manager');

        $fresh = $reservation->fresh();
        $this->assertSame('13:00', substr((string) $fresh->check_out_time, 0, 5));
        $this->assertSame((int) $reservation->grand_total, (int) $fresh->grand_total);

        $revision = ReservationRevision::query()->where('reservation_id', $reservation->getKey())->sole();
        $this->assertSame('habitat', $revision->source);
        $this->assertSame($id, $revision->alteration_request_id);
        $this->assertStringContainsString('Morgan Manager', (string) $revision->changed_by);

        $this->assertNotNull(ReservationAlterationRequest::query()->find($id)->applied_at);
        $this->assertTrue(AuditLog::query()->where('action', 'reservation.alteration_request.logged')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'reservation.alteration_request.applied')->exists());

        // Answered once.
        $this->resolve($reservation, $id, 'decline')->assertUnprocessable();
    }

    public function test_an_extension_is_estimated_at_the_booked_nightly_rate_and_the_booking_ends_at_that_total(): void
    {
        $reservation = $this->book(20, 3, 'Casey');
        $booked = $this->app->make(BookedRate::class)->for($reservation);
        $this->assertNotNull($booked['nightly_rate']);
        $expected = $booked['total'] + 2 * $booked['nightly_rate'];

        $logged = $this->asAdmin()->postJson($this->url($reservation), [
            'kind' => 'extension',
            'check_in' => $reservation->check_in_date->toDateString(),
            'check_out' => $reservation->check_out_date->addDays(2)->toDateString(),
        ])->assertCreated();

        $logged->assertJsonPath('data.summary.kind', 'extension')
            ->assertJsonPath('data.summary.current.nights', 3)
            ->assertJsonPath('data.summary.requested.nights', 5)
            ->assertJsonPath('data.summary.nights_change', 2)
            ->assertJsonPath('data.summary.total.source', 'estimated')
            ->assertJsonPath('data.summary.total.direction', 'adds')
            ->assertJsonPath('data.summary.total.requested.amount', $expected)
            ->assertJsonPath('data.summary.total.delta.amount', 2 * $booked['nightly_rate'])
            ->assertJsonPath('data.summary.total.delta.currency', 'EUR')
            // A direct booking pays no channel commission that is stored.
            ->assertJsonPath('data.summary.payout.requested', null);

        $this->assertStringContainsString('Estimated by Habitat at the booked nightly rate', (string) $logged->json('data.summary.total.basis'));
        $this->assertSame([], $logged->json('data.conflicts.blocking'));

        $this->resolve($reservation, $logged->json('data.id'), 'accept')->assertOk()
            ->assertJsonPath('data.outcome.state', 'applied');

        $fresh = $reservation->fresh();
        $this->assertSame($reservation->check_out_date->addDays(2)->toDateString(), $fresh->check_out_date->toDateString());
        $this->assertSame(5, (int) $fresh->nights);
        // What the card said is what the guest's bill says.
        $this->assertSame($expected, (int) $fresh->grand_total);
    }

    public function test_a_change_that_collides_with_the_next_booking_is_refused_and_says_with_whom(): void
    {
        $reservation = $this->book(20, 3, 'Casey');
        $next = $this->book(24, 2, 'Jordan');

        $logged = $this->asAdmin()->postJson($this->url($reservation), [
            'kind' => 'extension',
            'check_in' => $reservation->check_in_date->toDateString(),
            'check_out' => $reservation->check_out_date->addDays(2)->toDateString(),
        ])->assertCreated();

        $logged->assertJsonPath('data.conflicts.blocking.0.type', 'arrival')
            ->assertJsonPath('data.conflicts.blocking.0.guest', 'Jordan')
            ->assertJsonPath('data.conflicts.blocking.0.date', $next->check_in_date->toDateString());
        $this->assertStringContainsString("Collides with Jordan's check-in on ".$next->check_in_date->format('D j M'), (string) $logged->json('data.conflicts.blocking.0.message'));

        $this->resolve($reservation, $logged->json('data.id'), 'accept')
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_starts_with($message, 'Not applied: Collides with Jordan'));

        $this->assertSame(ReservationAlterationRequest::PENDING, ReservationAlterationRequest::query()->find($logged->json('data.id'))->status);
        $this->assertSame($reservation->check_out_date->toDateString(), $reservation->fresh()->check_out_date->toDateString());
        $this->assertSame(0, ReservationRevision::query()->count());
    }

    public function test_a_same_day_late_check_out_warns_with_the_gap_and_flags_the_clean_when_it_is_accepted(): void
    {
        $reservation = $this->book(20, 3, 'Casey');
        $this->book(23, 2, 'Jordan');
        $cleaner = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Riley', 'last_name' => 'Cleaner']);
        $ops = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER], ['first_name' => 'Taylor', 'last_name' => 'Ops']);

        $clean = $this->turnoverFor($reservation);
        $this->assertNotNull($clean);
        $clean->forceFill(['assigned_to_id' => $cleaner->getKey(), 'status' => TaskStatus::Assigned])->save();

        // Leaving at 14:00 with Jordan arriving at 15:00: one hour, the clean needs two.
        $logged = $this->asAdmin()->postJson($this->url($reservation), [
            'kind' => 'late_check_out',
            'check_out_time' => '14:00',
        ])->assertCreated();

        $logged->assertJsonPath('data.conflicts.blocking', [])
            ->assertJsonPath('data.conflicts.warnings.0.type', 'same_day_departure')
            ->assertJsonPath('data.conflicts.warnings.0.guest', 'Jordan')
            ->assertJsonPath('data.conflicts.warnings.0.gap_minutes', 60)
            ->assertJsonPath('data.conflicts.warnings.0.needed_minutes', 120)
            ->assertJsonPath('data.conflicts.warnings.0.too_short', true)
            ->assertJsonPath('data.conflicts.turnover.id', $clean->getKey())
            ->assertJsonPath('data.conflicts.turnover.assignee', 'Riley Cleaner');

        $this->resolve($reservation, $logged->json('data.id'), 'accept')->assertOk();

        $clean->refresh();
        $this->assertSame(TaskPriority::Urgent, $clean->priority);
        $this->assertTrue($clean->metadata['window_changed']['too_short']);
        $this->assertSame(60, $clean->metadata['window_changed']['window_minutes']);
        $this->assertSame($logged->json('data.id'), $clean->metadata['window_changed']['change_request_id']);

        $comment = TaskComment::query()->where('task_id', $clean->getKey())->sole();
        $this->assertStringContainsString('Late check-out accepted', $comment->body);
        $this->assertStringContainsString('the clean needs 2 h', $comment->body);

        // The cleaner who has it and the people who assign cleaning are told;
        // the person who accepted is not told what they just did.
        $told = Notification::query()->where('type', 'task.window_changed')->pluck('user_id')->all();
        $this->assertContains($cleaner->getKey(), $told);
        $this->assertContains($ops->getKey(), $told);
        $this->assertNotContains($this->admin->getKey(), $told);

        // A later reschedule keeps it raised.
        $this->app->make(TurnoverScheduler::class)->rescheduleFor($reservation->fresh());
        $this->assertSame(TaskPriority::Urgent, $clean->fresh()->priority);
    }

    public function test_an_extension_moves_the_departure_clean_and_an_untouched_clean_is_not_flagged(): void
    {
        $reservation = $this->book(20, 3, 'Casey');
        $clean = $this->turnoverFor($reservation);
        $this->assertNotNull($clean);

        $logged = $this->asAdmin()->postJson($this->url($reservation), [
            'kind' => 'extension',
            'check_out' => $reservation->check_out_date->addDay()->toDateString(),
        ])->assertCreated();

        $this->resolve($reservation, $logged->json('data.id'), 'accept')->assertOk();

        $clean->refresh();
        $this->assertTrue($clean->scheduled_start->equalTo($reservation->fresh()->departureMoment()));
        $this->assertArrayNotHasKey('window_changed', $clean->metadata ?? []);
        $this->assertSame(0, TaskComment::query()->count());
        $this->assertSame([$clean->getKey()], ReservationAlterationRequest::query()->find($logged->json('data.id'))->metadata['turnover']['rescheduled']);
    }

    public function test_an_early_check_in_flags_the_clean_before_it_when_that_clean_is_already_assigned(): void
    {
        $before = $this->book(17, 3, 'Jordan');
        $reservation = $this->book(20, 3, 'Casey');
        $cleaner = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Riley', 'last_name' => 'Cleaner']);
        $clean = $this->turnoverFor($before);
        $clean->forceFill(['assigned_to_id' => $cleaner->getKey(), 'status' => TaskStatus::Assigned])->save();

        $logged = $this->asAdmin()->postJson($this->url($reservation), [
            'kind' => 'early_check_in',
            'check_in_time' => '12:00',
        ])->assertCreated();

        $logged->assertJsonPath('data.conflicts.warnings.0.type', 'same_day_arrival')
            ->assertJsonPath('data.conflicts.warnings.0.gap_minutes', 60)
            ->assertJsonPath('data.conflicts.turnover_before.id', $clean->getKey());

        $this->resolve($reservation, $logged->json('data.id'), 'accept')->assertOk();

        $this->assertSame('12:00', substr((string) $reservation->fresh()->check_in_time, 0, 5));
        $clean->refresh();
        $this->assertSame(TaskPriority::Urgent, $clean->priority);
        $this->assertTrue($clean->due_at->equalTo($reservation->fresh()->arrivalMoment()));
        $this->assertTrue(Notification::query()->where('type', 'task.window_changed')->where('user_id', $cleaner->getKey())->exists());
    }

    public function test_an_early_check_in_before_the_last_guest_leaves_is_blocking(): void
    {
        $this->book(17, 3, 'Jordan');
        $reservation = $this->book(20, 3, 'Casey');

        $logged = $this->asAdmin()->postJson($this->url($reservation), [
            'kind' => 'early_check_in',
            'check_in_time' => '10:00',
        ])->assertCreated();

        $logged->assertJsonPath('data.conflicts.blocking.0.type', 'early_check_in');
        $this->resolve($reservation, $logged->json('data.id'), 'accept')->assertUnprocessable();
        $this->assertNull($reservation->fresh()->check_in_time);
    }

    public function test_declining_records_who_and_when_and_changes_nothing(): void
    {
        $reservation = $this->book(20, 3, 'Casey');
        $logged = $this->asAdmin()->postJson($this->url($reservation), ['kind' => 'guest_count', 'guests' => 4])->assertCreated();

        $logged->assertJsonPath('data.summary.kind', 'guest_count')
            ->assertJsonPath('data.summary.guests_change', 2);

        $this->resolve($reservation, $logged->json('data.id'), 'decline')->assertOk()
            ->assertJsonPath('data.status', 'declined')
            ->assertJsonPath('data.outcome.state', 'declined')
            ->assertJsonPath('data.resolved_by', 'Morgan Manager');

        $this->assertSame(2, $reservation->fresh()->totalGuests());
        $this->assertTrue(AuditLog::query()->where('action', 'reservation.alteration_request.declined')->exists());
    }

    public function test_a_hostex_booking_cannot_be_changed_from_habitat_and_is_marked_as_handled_instead(): void
    {
        $reservation = $this->book(20, 3, 'Casey');
        $reservation->forceFill([
            'source' => 'hostex',
            'source_metadata' => ['hostex' => ['channel_type' => 'booking.com']],
        ])->save();

        $logged = $this->asAdmin()->postJson($this->url($reservation), [
            'kind' => 'late_check_out',
            'check_out_time' => '12:00',
        ])->assertCreated();

        $logged->assertJsonPath('data.decision.route', 'manual')
            ->assertJsonPath('data.decision.can_accept', false)
            ->assertJsonPath('data.decision.can_mark_handled', true);
        $this->assertStringContainsString('Habitat cannot change this booking on Booking.com (through Hostex)', (string) $logged->json('data.decision.unsupported'));

        $this->resolve($reservation, $logged->json('data.id'), 'accept')
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'Habitat picks up the updated booking'));
        $this->assertNull($reservation->fresh()->check_out_time);

        $this->resolve($reservation, $logged->json('data.id'), 'handled')->assertOk()
            ->assertJsonPath('data.status', 'handled')
            ->assertJsonPath('data.outcome.state', 'handled');
        $this->assertNull($reservation->fresh()->check_out_time);
        Http::assertNothingSent();
    }

    public function test_logging_takes_reading_the_booking_and_the_inbox_and_deciding_takes_changing_bookings_and_messaging(): void
    {
        $reservation = $this->book(20, 3, 'Casey');

        $this->actingAsUser($this->userWith(['reservations.view']), $this->organization)
            ->postJson($this->url($reservation), ['kind' => 'late_check_out', 'check_out_time' => '12:00'])
            ->assertForbidden();

        $logged = $this->actingAsUser($this->userWith(['reservations.view', 'messages.view']), $this->organization)
            ->postJson($this->url($reservation), ['kind' => 'late_check_out', 'check_out_time' => '12:00'])
            ->assertCreated();

        // Everyone who can decide is told; nobody is answered.
        $this->assertTrue(Notification::query()->where('type', 'reservation.alteration_request')->where('user_id', $this->admin->getKey())->exists());

        $this->actingAsUser($this->userWith(['reservations.view', 'reservations.update', 'messages.view']), $this->organization)
            ->postJson($this->url($reservation).'/'.$logged->json('data.id').'/resolve', ['decision' => 'accept', 'confirm' => true])
            ->assertForbidden();

        $this->actingAsUser($this->userWith(['reservations.view', 'reservations.update', 'messages.view', 'messages.send']), $this->organization)
            ->postJson($this->url($reservation).'/'.$logged->json('data.id').'/resolve', ['decision' => 'accept'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirm');

        $this->assertNull($reservation->fresh()->check_out_time);
    }

    public function test_a_request_that_changes_nothing_or_misses_its_detail_is_refused(): void
    {
        $reservation = $this->book(20, 3, 'Casey');

        $this->asAdmin()->postJson($this->url($reservation), ['kind' => 'late_check_out'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Give the departure time the guest asked for.');

        $this->asAdmin()->postJson($this->url($reservation), ['kind' => 'late_check_out', 'check_out_time' => '11:00'])
            ->assertUnprocessable();

        $this->assertSame(0, ReservationAlterationRequest::query()->count());
    }

    // ------------------------------------------------------------------

    private function asAdmin(): static
    {
        return $this->actingAsUser($this->admin, $this->organization);
    }

    private function url(Reservation $reservation): string
    {
        return '/api/v1/reservations/'.$reservation->getKey().'/alteration-requests';
    }

    private function resolve(Reservation $reservation, string $id, string $decision): TestResponse
    {
        return $this->asAdmin()->postJson($this->url($reservation).'/'.$id.'/resolve', ['decision' => $decision, 'confirm' => true]);
    }

    private function turnoverFor(Reservation $reservation): ?Task
    {
        return Task::query()->where('generation_key', 'turnover:'.$reservation->getKey())->first();
    }

    private function threadFor(Reservation $reservation): Conversation
    {
        return Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $reservation->property_id,
            'reservation_id' => $reservation->getKey(),
            'guest_id' => $reservation->guest_id,
            'participant_type' => 'guest',
            'channel' => 'email',
            'subject' => 'Casey',
            'status' => 'open',
        ]);
    }

    private function book(int $startOffset, int $nights, string $firstName): Reservation
    {
        return $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $this->listing,
            checkIn: $this->date($startOffset),
            checkOut: $this->date($startOffset + $nights),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: [
                'first_name' => $firstName,
                'last_name' => 'Testguest',
                'email' => 'guest-'.Str::lower(Str::random(8)).'@example.test',
            ],
            bookedAt: $this->date(0),
        ));
    }

    private function date(int $offsetDays): CarbonImmutable
    {
        return CarbonImmutable::now($this->property->timezone)->startOfDay()->addDays($offsetDays);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function userWith(array $permissions): User
    {
        $role = Role::query()->create([
            'organization_id' => $this->organization->getKey(),
            'slug' => 'test-role-'.Str::lower(Str::random(8)),
            'name' => 'Test role',
        ]);

        $role->permissions()->sync(Permission::query()->whereIn('name', $permissions)->pluck('id'));

        $user = $this->createUser($this->organization, [$role->slug], ['first_name' => 'Avery', 'last_name' => 'Staffperson']);
        $this->app->make(AccessControl::class)->flushMemo();

        return $user->fresh();
    }
}
