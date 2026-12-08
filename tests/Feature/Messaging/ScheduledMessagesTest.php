<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Users\Enums\UserStatus;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A message written now and sent later.
 *
 * Staff queue it for a date and time, can see it in the thread, change it or
 * cancel it until it goes, and the scheduler sends it through the same path a
 * reply typed in the inbox takes.
 *
 * Nothing here reaches a guest: the thread has no channel, so delivery is the
 * simulated transport, which records and sends nothing.
 */
class ScheduledMessagesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $staff;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'CAD']);
        $property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'currency' => 'CAD',
            'base_rate' => 10000,
            'max_occupancy' => 4,
        ]);
        $listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'CAD',
            'minimum_nights' => 1,
        ]);
        $this->staff = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);

        $start = CarbonImmutable::now()->startOfDay()->addDays(10);
        $reservation = $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing,
            checkIn: $start,
            checkOut: $start->addDays(3),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: ['first_name' => 'Delicia', 'last_name' => 'Moreau', 'email' => 'delicia@example.test'],
            bookedAt: CarbonImmutable::now(),
        ));
        $this->conversation = $this->app->make(ConversationService::class)->forReservation($reservation);
    }

    public function test_staff_queue_a_message_for_a_set_time_and_see_it_waiting(): void
    {
        $sendAt = now()->addDays(2)->setTime(9, 0);

        $this->asStaff()->postJson($this->scheduledUrl(), [
            'body' => 'Your door code is 4512.',
            'send_at' => $sendAt->toIso8601String(),
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.body', 'Your door code is 4512.');

        $this->asStaff()->getJson($this->scheduledUrl())
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.send_at', $sendAt->utc()->toIso8601String())
            ->assertJsonPath('data.0.created_by.id', $this->staff->getKey());

        // Queued, not sent.
        $this->assertSame(0, $this->outbound()->count());
    }

    public function test_a_waiting_message_can_be_changed_then_cancelled_but_not_after(): void
    {
        $scheduled = $this->schedule('Your door code is 4512.', now()->addDay());

        $this->asStaff()->patchJson("/api/v1/scheduled-messages/{$scheduled->getKey()}", [
            'body' => 'Your door code is 9988.',
            'send_at' => now()->addDays(3)->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.body', 'Your door code is 9988.');

        $this->asStaff()->postJson("/api/v1/scheduled-messages/{$scheduled->getKey()}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->asStaff()->patchJson("/api/v1/scheduled-messages/{$scheduled->getKey()}", ['body' => 'Too late.'])
            ->assertStatus(409);
    }

    public function test_the_time_must_be_in_the_future(): void
    {
        $this->asStaff()->postJson($this->scheduledUrl(), [
            'body' => 'Hello',
            'send_at' => now()->subMinute()->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('send_at');
    }

    public function test_scheduling_takes_the_same_permission_as_sending(): void
    {
        $analyst = $this->createUser($this->organization, [RoleRegistry::ACCOUNTANT]);

        $this->actingAsUser($analyst, $this->organization)->postJson($this->scheduledUrl(), [
            'body' => 'Hello',
            'send_at' => now()->addHour()->toIso8601String(),
        ])->assertForbidden();
    }

    public function test_the_scheduler_sends_it_through_the_normal_path_once_it_is_due(): void
    {
        $scheduled = $this->schedule('Your door code is 4512.', now()->addMinutes(30));

        $this->artisan('messages:send-scheduled')->assertSuccessful();
        $this->assertSame(0, $this->outbound()->count(), 'Nothing goes before its time.');

        $this->travel(31)->minutes();
        $this->artisan('messages:send-scheduled')->assertSuccessful();
        $this->artisan('messages:send-scheduled')->assertSuccessful();

        $sent = $this->outbound()->sole();
        $this->assertSame('Your door code is 4512.', $sent->body);
        $this->assertSame($this->staff->getKey(), $sent->user_id);
        $this->assertSame('user', $sent->author_type);
        $this->assertSame($scheduled->getKey(), $sent->metadata['scheduled_message_id'] ?? null);
        // Simulated: this thread has no channel, so nobody was sent anything.
        $this->assertTrue($sent->metadata['delivery']['simulated'] ?? false);

        $scheduled->refresh();
        $this->assertSame(ScheduledMessage::STATUS_SENT, $scheduled->status);
        $this->assertSame($sent->getKey(), $scheduled->message_id);
        $this->assertNotNull($this->conversation->fresh()->last_outbound_at);
    }

    public function test_a_cancelled_message_is_never_sent(): void
    {
        $scheduled = $this->schedule('Never mind.', now()->addMinutes(5));
        $this->asStaff()->postJson("/api/v1/scheduled-messages/{$scheduled->getKey()}/cancel")->assertOk();

        $this->travel(10)->minutes();
        $this->artisan('messages:send-scheduled')->assertSuccessful();

        $this->assertSame(0, $this->outbound()->count());
    }

    public function test_one_whose_author_can_no_longer_send_is_held_back_and_says_why(): void
    {
        $scheduled = $this->schedule('Your door code is 4512.', now()->addMinutes(5));
        $this->staff->forceFill(['status' => UserStatus::Suspended->value])->save();

        $this->travel(10)->minutes();
        $this->artisan('messages:send-scheduled')->assertSuccessful();

        $this->assertSame(0, $this->outbound()->count());
        $scheduled->refresh();
        $this->assertSame(ScheduledMessage::STATUS_FAILED, $scheduled->status);
        $this->assertNotEmpty($scheduled->failure_reason);
    }

    // ------------------------------------------------------------------

    private function schedule(string $body, \DateTimeInterface $at): ScheduledMessage
    {
        $id = $this->asStaff()->postJson($this->scheduledUrl(), [
            'body' => $body,
            'send_at' => CarbonImmutable::instance($at)->toIso8601String(),
        ])->assertCreated()->json('data.id');

        return ScheduledMessage::query()->withoutGlobalScopes()->findOrFail($id);
    }

    private function scheduledUrl(): string
    {
        return "/api/v1/conversations/{$this->conversation->getKey()}/scheduled";
    }

    private function outbound()
    {
        return Message::query()->withoutGlobalScopes()
            ->where('conversation_id', $this->conversation->getKey())
            ->where('direction', Message::OUTBOUND);
    }

    private function asStaff(): static
    {
        return $this->actingAsUser($this->staff, $this->organization);
    }
}
