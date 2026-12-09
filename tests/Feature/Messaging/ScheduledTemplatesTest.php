<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\MessageTemplate;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Messaging\Models\ScheduledTemplateActivation;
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
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A message written once for a property, sent to each guest at the right
 * point of their stay.
 *
 * Off until a person switches it on for a property, after seeing who would
 * get it. Then it queues an ordinary scheduled message per upcoming booking,
 * in that person's name, once per booking however often it runs, and never
 * for a stay that is over, a cancelled booking, or a thread from before
 * go-live.
 */
class ScheduledTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $staff;

    private Property $lake;

    private Property $city;

    private MessageTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 14:20:00', 'UTC'));
        $this->goLiveAt(CarbonImmutable::parse('2026-12-07 12:00:00', 'UTC'));

        $this->organization = $this->createOrganization(['base_currency' => 'CAD']);
        $this->staff = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->lake = $this->property('Lake House');
        $this->city = $this->property('City Loft');

        $this->template = MessageTemplate::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->lake->getKey(),
            'name' => 'Arrival details',
            'body' => 'Hi {{ guest.first_name }}, see you tomorrow.',
            'schedule_anchor' => 'check_in',
            'schedule_offset_minutes' => -1440,
            'schedule_time' => '10:00',
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_nothing_is_queued_until_a_person_switches_it_on(): void
    {
        $this->book($this->lake, 'Ana', '2026-12-20');

        $this->artisan('messages:apply-scheduled-templates')->assertSuccessful();

        $this->assertSame(0, ScheduledMessage::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, ScheduledTemplateActivation::query()->withoutGlobalScopes()->count());
    }

    public function test_the_preview_says_who_would_get_it_and_who_would_not_and_changes_nothing(): void
    {
        $this->book($this->lake, 'Ana', '2026-12-20');
        $this->book($this->lake, 'Bea', '2026-12-24', lastMessageAt: '2026-12-01 10:00:00');
        $this->book($this->lake, 'Cy', '2026-11-20');
        $this->book($this->lake, 'Dee', '2026-12-28', status: ReservationStatus::Cancelled);

        $preview = $this->asStaff()->postJson($this->url('preview'), ['property_ids' => [$this->lake->getKey()]])
            ->assertOk()
            ->assertJsonPath('data.will_queue', 1)
            ->assertJsonPath('data.skipped.history', 1)
            ->assertJsonPath('data.timing_label', '1 day before check-in at 10:00')
            ->json('data');

        $this->assertSame('Ana', $preview['sample'][0]['guest_first_name']);
        $this->assertSame('2026-12-19T15:00:00+00:00', $preview['sample'][0]['send_at']);
        $this->assertSame('Hi Ana, see you tomorrow.', $preview['sample'][0]['body']);
        $this->assertSame(0, ScheduledMessage::query()->withoutGlobalScopes()->count());
    }

    public function test_switching_it_on_queues_one_message_per_upcoming_guest_in_that_persons_name(): void
    {
        $ana = $this->book($this->lake, 'Ana', '2026-12-20');
        $this->book($this->lake, 'Bea', '2026-12-24', lastMessageAt: '2026-12-01 10:00:00');
        $this->book($this->lake, 'Cy', '2026-11-20');
        $this->book($this->lake, 'Dee', '2026-12-28', status: ReservationStatus::Cancelled);
        $this->book($this->city, 'Eve', '2026-12-21');

        // A confirmation is required: the preview is the step before.
        $this->asStaff()->postJson($this->url('activate'), ['property_ids' => [$this->lake->getKey()]])
            ->assertUnprocessable();

        $this->asStaff()->postJson($this->url('activate'), ['property_ids' => [$this->lake->getKey()], 'confirm' => true])
            ->assertOk()
            ->assertJsonPath('data.queued', 1);

        $queued = ScheduledMessage::query()->withoutGlobalScopes()->sole();
        $this->assertSame($ana->getKey(), $queued->reservation_id);
        $this->assertSame($this->template->getKey(), $queued->message_template_id);
        $this->assertSame($this->staff->getKey(), $queued->created_by_id);
        $this->assertSame('Hi Ana, see you tomorrow.', $queued->body);
        $this->assertSame('2026-12-19T15:00:00+00:00', $queued->send_at->utc()->toIso8601String());

        $activation = ScheduledTemplateActivation::query()->withoutGlobalScopes()->sole();
        $this->assertSame($this->staff->getKey(), $activation->activated_by_id);

        // Run again and again: still one.
        $this->artisan('messages:apply-scheduled-templates')->assertSuccessful();
        $this->artisan('messages:apply-scheduled-templates')->assertSuccessful();
        $this->assertSame(1, ScheduledMessage::query()->withoutGlobalScopes()->count());

        // The thread says where it came from.
        $this->asStaff()->getJson("/api/v1/conversations/{$queued->conversation_id}/scheduled")
            ->assertOk()
            ->assertJsonPath('data.0.source', 'template')
            ->assertJsonPath('data.0.template.name', 'Arrival details')
            ->assertJsonPath('data.0.created_by.id', $this->staff->getKey());
    }

    public function test_it_keeps_queuing_for_new_bookings_and_follows_changed_dates(): void
    {
        $this->asStaff()->postJson($this->url('activate'), ['property_ids' => [$this->lake->getKey()], 'confirm' => true])->assertOk();

        $ana = $this->book($this->lake, 'Ana', '2026-12-20');
        $this->artisan('messages:apply-scheduled-templates')->assertSuccessful();

        $queued = ScheduledMessage::query()->withoutGlobalScopes()->sole();
        $this->assertSame('2026-12-19T15:00:00+00:00', $queued->send_at->utc()->toIso8601String());

        // The guest moves their arrival two days later.
        $ana->forceFill(['check_in_date' => '2026-12-22', 'check_out_date' => '2026-12-25'])->save();
        $this->artisan('messages:apply-scheduled-templates')->assertSuccessful();
        $this->assertSame('2026-12-21T15:00:00+00:00', $queued->fresh()->send_at->utc()->toIso8601String());

        // Then cancels.
        $ana->forceFill(['status' => ReservationStatus::Cancelled])->save();
        $this->artisan('messages:apply-scheduled-templates')->assertSuccessful();
        $this->assertSame(ScheduledMessage::STATUS_CANCELLED, $queued->fresh()->status);
    }

    public function test_words_or_a_time_a_person_changed_are_left_alone(): void
    {
        $this->asStaff()->postJson($this->url('activate'), ['property_ids' => [$this->lake->getKey()], 'confirm' => true])->assertOk();
        $ana = $this->book($this->lake, 'Ana', '2026-12-20');
        $this->artisan('messages:apply-scheduled-templates')->assertSuccessful();

        $queued = ScheduledMessage::query()->withoutGlobalScopes()->sole();
        $this->asStaff()->patchJson("/api/v1/scheduled-messages/{$queued->getKey()}", ['body' => 'Hi Ana, the code is on its way.'])->assertOk();

        $ana->forceFill(['check_in_date' => '2026-12-22', 'check_out_date' => '2026-12-25'])->save();
        $this->artisan('messages:apply-scheduled-templates')->assertSuccessful();

        $queued->refresh();
        $this->assertSame('Hi Ana, the code is on its way.', $queued->body);
        $this->assertSame('2026-12-19T15:00:00+00:00', $queued->send_at->utc()->toIso8601String());
    }

    public function test_switching_it_off_cancels_what_has_not_gone_and_queues_nothing_new(): void
    {
        $this->asStaff()->postJson($this->url('activate'), ['property_ids' => [$this->lake->getKey()], 'confirm' => true])->assertOk();
        $this->book($this->lake, 'Ana', '2026-12-20');
        $this->artisan('messages:apply-scheduled-templates')->assertSuccessful();

        $this->asStaff()->postJson($this->url('deactivate'), ['property_id' => $this->lake->getKey()])->assertOk();

        $this->assertSame(ScheduledMessage::STATUS_CANCELLED, ScheduledMessage::query()->withoutGlobalScopes()->sole()->status);

        $this->book($this->lake, 'Bo', '2026-12-28');
        $this->artisan('messages:apply-scheduled-templates')->assertSuccessful();
        $this->assertSame(1, ScheduledMessage::query()->withoutGlobalScopes()->count());
    }

    public function test_it_can_be_switched_on_for_another_property(): void
    {
        $this->book($this->city, 'Eve', '2026-12-21');

        $this->asStaff()->postJson($this->url('activate'), [
            'property_ids' => [$this->lake->getKey(), $this->city->getKey()],
            'confirm' => true,
        ])->assertOk()->assertJsonPath('data.queued', 1);

        $this->asStaff()->getJson('/api/v1/scheduled-templates')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Arrival details')
            ->assertJsonPath('data.0.property.id', $this->lake->getKey())
            ->assertJsonCount(2, 'data.0.activations');
    }

    public function test_the_sender_will_not_send_one_whose_booking_was_cancelled(): void
    {
        $this->asStaff()->postJson($this->url('activate'), ['property_ids' => [$this->lake->getKey()], 'confirm' => true])->assertOk();
        $ana = $this->book($this->lake, 'Ana', '2026-12-20');
        $this->artisan('messages:apply-scheduled-templates')->assertSuccessful();

        // Cancelled a moment before its time, before the next reconcile.
        $ana->forceFill(['status' => ReservationStatus::Cancelled])->save();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-19 15:01:00', 'UTC'));
        $this->artisan('messages:send-scheduled')->assertSuccessful();

        $queued = ScheduledMessage::query()->withoutGlobalScopes()->sole();
        $this->assertSame(ScheduledMessage::STATUS_FAILED, $queued->status);
        $this->assertStringContainsString('cancelled', (string) $queued->failure_reason);
    }

    public function test_switching_on_needs_permission_to_send(): void
    {
        $viewer = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);

        $this->actingAsUser($viewer, $this->organization)
            ->postJson($this->url('activate'), ['property_ids' => [$this->lake->getKey()], 'confirm' => true])
            ->assertForbidden();
    }

    private function url(string $action): string
    {
        return "/api/v1/scheduled-templates/{$this->template->getKey()}/{$action}";
    }

    private function property(string $name): Property
    {
        return Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => $name,
            'currency' => 'CAD',
            'base_rate' => 10000,
            'max_occupancy' => 4,
            'timezone' => 'America/Toronto',
            'check_in_time' => '16:00',
            'check_out_time' => '11:00',
        ]);
    }

    private function book(
        Property $property,
        string $firstName,
        string $checkIn,
        ReservationStatus $status = ReservationStatus::Confirmed,
        ?string $lastMessageAt = null,
    ): Reservation {
        // A listing per booking, so stays on one property can overlap.
        $listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'CAD',
            'minimum_nights' => 1,
        ]);

        $start = CarbonImmutable::parse($checkIn);
        $reservation = $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing,
            checkIn: $start,
            checkOut: $start->addDays(3),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: ['first_name' => $firstName, 'last_name' => 'Example', 'email' => strtolower($firstName).'@example.test'],
            bookedAt: CarbonImmutable::now()->subDays(30),
            recordsExistingStay: $start->lessThan(CarbonImmutable::now()),
        ));

        if ($status !== ReservationStatus::Confirmed) {
            $reservation->forceFill(['status' => $status])->save();
        }

        $conversation = $this->app->make(ConversationService::class)->forReservation($reservation);
        $conversation->forceFill(['last_message_at' => $lastMessageAt ?? CarbonImmutable::now()->subHour()])->save();

        return $reservation;
    }

    private function goLiveAt(\DateTimeInterface $at): void
    {
        DB::table('platform_settings')->updateOrInsert(
            ['key' => 'channels.act_on_messages_from'],
            ['value' => json_encode(['value' => CarbonImmutable::instance($at)->toIso8601String()]), 'updated_at' => now(), 'created_at' => now()],
        );
    }

    private function asStaff(): static
    {
        return $this->actingAsUser($this->staff, $this->organization);
    }
}
