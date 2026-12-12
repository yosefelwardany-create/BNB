<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Listings\Models\Listing;
use App\Domain\Locks\Models\AccessCode;
use App\Domain\Locks\Models\SmartLock;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\SavedReply;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Messaging\Services\TemplateRenderer;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\Unit;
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
 * The Unit variables a snippet reaches for — `{{ unit_name }}`,
 * `{{ wifi_name }}`, `{{ wifi_password }}`, `{{ door_code }}`,
 * `{{ parking }}`, `{{ checkin_time }}`, `{{ checkout_time }}` — filled for
 * one booking from the most particular place that has each, and never filled
 * when they should not be: a door code withheld for the booking, access
 * details the person may not see. What is not filled is said, with why.
 */
class UnitVariablesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private Property $property;

    private TemplateRenderer $renderer;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 14:20:00', 'UTC'));

        $this->organization = $this->createOrganization(['base_currency' => 'CAD']);
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Lake House',
            'currency' => 'CAD',
            'base_rate' => 10000,
            'max_occupancy' => 4,
            'timezone' => 'America/Toronto',
            'check_in_time' => '16:00',
            'check_out_time' => '11:00',
        ]);
        $this->property->forceFill([
            'wifi_network' => 'LakeNet',
            'wifi_password' => 'pine-cones-7',
            'door_code' => '4821',
            'parking_instructions' => 'Bay 3, behind the boathouse.',
        ])->save();

        $this->renderer = $this->app->make(TemplateRenderer::class);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_the_vocabulary_has_a_unit_group_and_keeps_the_existing_names(): void
    {
        $vocabulary = TemplateRenderer::vocabulary();

        $this->assertSame(
            ['unit_name', 'wifi_name', 'wifi_password', 'door_code', 'parking', 'checkin_time', 'checkout_time'],
            array_keys($vocabulary['Unit']),
        );
        $this->assertArrayHasKey('property.wifi_network', $vocabulary['Property']);
        $this->assertArrayHasKey('property.door_code', $vocabulary['Property']);
        $this->assertArrayHasKey('check_in_time', $vocabulary['Reservation']);

        $this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/message-templates/vocabulary')
            ->assertOk()
            ->assertJsonPath('data.Unit.door_code', fn (string $text): bool => str_contains($text, 'withheld'));
    }

    public function test_each_variable_fills_from_the_booking_and_its_property(): void
    {
        $reservation = $this->book('2026-12-10');

        $text = $this->renderer->render(
            '{{ unit_name }}|{{ wifi_name }}|{{ wifi_password }}|{{ door_code }}|{{ parking }}|{{ checkin_time }}|{{ checkout_time }}',
            $reservation,
        );

        $this->assertSame('Lake House|LakeNet|pine-cones-7|4821|Bay 3, behind the boathouse.|16:00|11:00', $text);
    }

    public function test_the_unit_name_is_the_booked_unit_then_the_listing_title_then_the_property(): void
    {
        $reservation = $this->book('2026-12-10');
        $this->assertSame('Lake House', $this->renderer->render('{{ unit_name }}', $reservation));

        $reservation->listing->forceFill(['title' => 'Lakeside cabin with a dock'])->save();
        $this->assertSame('Lakeside cabin with a dock', $this->renderer->render('{{ unit_name }}', $reservation->fresh()));

        $unit = Unit::factory()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'name' => 'Cabin 2',
        ]);
        $reservation->forceFill(['unit_id' => $unit->getKey()])->save();
        $this->assertSame('Cabin 2', $this->renderer->render('{{ unit_name }}', $reservation->fresh()));
    }

    public function test_times_are_the_bookings_own_before_the_propertys(): void
    {
        $reservation = $this->book('2026-12-10');
        $reservation->forceFill(['check_in_time' => '18:30', 'check_out_time' => '09:15'])->save();

        $this->assertSame('18:30 / 09:15', $this->renderer->render('{{ checkin_time }} / {{ checkout_time }}', $reservation->fresh()));

        // Without a booking, the property's own.
        $this->assertSame('16:00 / 11:00', $this->renderer->render('{{ checkin_time }} / {{ checkout_time }}', null, null, $this->property));
    }

    public function test_the_door_code_is_the_one_a_smart_lock_issued_before_the_propertys(): void
    {
        $reservation = $this->book('2026-12-10');
        $lock = $this->lock();

        // A simulated code opens no door: the property's code is used.
        $this->code($lock, $reservation, '1111', AccessCode::ACTIVE, simulated: true);
        $this->assertSame('4821', $this->renderer->render('{{ door_code }}', $reservation));

        $this->code($lock, $reservation, '7305', AccessCode::ACTIVE);
        $this->assertSame('7305', $this->renderer->render('{{ door_code }}', $reservation));
    }

    public function test_a_code_not_issued_yet_is_reported_rather_than_replaced_by_the_property_code(): void
    {
        $reservation = $this->book('2026-12-10');
        $this->code($this->lock(), $reservation, '7305', AccessCode::PENDING);

        $report = $this->renderer->renderReport('Code: {{ door_code }}', $reservation);

        $this->assertSame('Code: {{ door_code }}', $report['text']);
        $this->assertSame('door_code', $report['unfilled'][0]['name']);
        $this->assertStringContainsString('not been issued yet', $report['unfilled'][0]['reason']);
    }

    public function test_the_door_code_is_not_filled_while_arrival_details_are_withheld_and_says_why(): void
    {
        // Arriving in two weeks: details are shared the day before.
        $early = $this->book('2026-12-23');

        $report = $this->renderer->renderReport('Code {{ door_code }}, Wi-Fi {{ wifi_name }}', $early);
        $this->assertSame('Code {{ door_code }}, Wi-Fi LakeNet', $report['text']);
        $this->assertSame([['name' => 'door_code', 'reason' => 'Arrival details are withheld for this booking: Arrival is 2026-12-23; details are shared the day before.']], $report['unfilled']);

        // Guest-facing rendering leaves it visible rather than guessing.
        $this->assertSame('Code {{ door_code }}', $this->renderer->render('Code {{ door_code }}', $early));

        // A balance outstanding withholds it too, even the day before.
        $owing = $this->book('2026-12-10', balanceDue: 5000);
        $report = $this->renderer->renderReport('{{ door_code }}', $owing);
        $this->assertStringContainsString('balance outstanding', $report['unfilled'][0]['reason']);

        // And a smart lock's code is withheld exactly the same way.
        $this->code($this->lock(), $early, '7305', AccessCode::ACTIVE);
        $this->assertSame('{{ door_code }}', $this->renderer->render('{{ door_code }}', $early));
    }

    public function test_what_the_property_has_not_recorded_is_reported_not_sent_empty(): void
    {
        $this->property->forceFill(['parking_instructions' => null, 'wifi_password' => null])->save();
        $reservation = $this->book('2026-12-10');

        $report = $this->renderer->renderReport('Park: {{ parking }}. Pass: {{ wifi_password }}. Hi {{ guest.first_name }}', $reservation);

        $this->assertSame('Park: {{ parking }}. Pass: {{ wifi_password }}. Hi Ana', $report['text']);
        $this->assertSame(['parking', 'wifi_password'], array_column($report['unfilled'], 'name'));
        $this->assertStringContainsString('No parking instructions', $report['unfilled'][0]['reason']);
    }

    public function test_the_existing_names_still_render(): void
    {
        $reservation = $this->book('2026-12-10');

        $this->assertSame(
            'LakeNet pine-cones-7 4821 16:00',
            $this->renderer->render('{{ property.wifi_network }} {{ property.wifi_password }} {{ property.door_code }} {{ check_in_time }}', $reservation),
        );
    }

    // ------------------------------------------------------------------
    // The composer's endpoint
    // ------------------------------------------------------------------

    public function test_the_composer_gets_the_text_filled_for_the_conversation_and_what_was_not(): void
    {
        $reservation = $this->book('2026-12-10');
        $conversation = $this->threadFor($reservation);
        $this->property->forceFill(['parking_instructions' => null])->save();

        $this->actingAsUser($this->admin, $this->organization)
            ->postJson($this->renderUrl($conversation), ['body' => 'Hi {{ guest.first_name }}, door {{ door_code }}, parking {{ parking }}, {{ guest.forename }}'])
            ->assertOk()
            ->assertJsonPath('data.text', 'Hi Ana, door 4821, parking {{ parking }}, {{ guest.forename }}')
            ->assertJsonPath('data.unfilled.0.name', 'parking')
            ->assertJsonPath('data.unfilled.1.name', 'guest.forename')
            ->assertJsonPath('data.unfilled.1.reason', 'Not a variable Habitat knows. Check the spelling against the list.');

        $this->assertSame(0, ScheduledMessage::query()->count());
        $this->assertSame(0, $conversation->messages()->count());
    }

    public function test_a_snippet_is_rendered_by_id_and_counted_as_used(): void
    {
        $conversation = $this->threadFor($this->book('2026-12-10'));
        $reply = SavedReply::query()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Wi-Fi',
            'body' => 'The Wi-Fi at {{ unit_name }} is {{ wifi_name }} / {{ wifi_password }}.',
        ]);

        $this->actingAsUser($this->admin, $this->organization)
            ->postJson($this->renderUrl($conversation), ['saved_reply_id' => $reply->getKey()])
            ->assertOk()
            ->assertJsonPath('data.text', 'The Wi-Fi at Lake House is LakeNet / pine-cones-7.')
            ->assertJsonPath('data.unfilled', []);

        $this->assertSame(1, $reply->fresh()->times_used);
    }

    public function test_access_details_are_not_filled_for_somebody_who_may_not_see_them(): void
    {
        $conversation = $this->threadFor($this->book('2026-12-10'));
        // Reads and answers guests, but may not see door codes.
        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);

        $response = $this->actingAsUser($agent, $this->organization)
            ->postJson($this->renderUrl($conversation), ['body' => '{{ door_code }} {{ property.door_code }} {{ wifi_password }} {{ checkin_time }}'])
            ->assertOk()
            ->assertJsonPath('data.text', '{{ door_code }} {{ property.door_code }} {{ wifi_password }} 16:00');

        $this->assertStringNotContainsString('4821', $response->getContent());
        $this->assertStringNotContainsString('pine-cones-7', $response->getContent());
        $this->assertStringContainsString('cannot see this property\'s access details', $response->json('data.unfilled.0.reason'));
    }

    public function test_a_smart_lock_code_is_filled_only_for_somebody_who_manages_locks(): void
    {
        $reservation = $this->book('2026-12-10');
        $conversation = $this->threadFor($reservation);
        $this->code($this->lock(), $reservation, '7305', AccessCode::ACTIVE);

        // Sees the property's access details (tasks.update), not lock codes.
        $staff = $this->createUser($this->organization, [RoleRegistry::STAFF]);
        $response = $this->actingAsUser($staff, $this->organization)
            ->postJson($this->renderUrl($conversation), ['body' => 'Code {{ door_code }}'])
            ->assertOk()
            ->assertJsonPath('data.text', 'Code {{ door_code }}');
        $this->assertStringNotContainsString('7305', $response->getContent());
        $this->assertStringContainsString('manage locks', $response->json('data.unfilled.0.reason'));

        $this->actingAsUser($this->admin, $this->organization)
            ->postJson($this->renderUrl($conversation), ['body' => 'Code {{ door_code }}'])
            ->assertOk()
            ->assertJsonPath('data.text', 'Code 7305');
    }

    public function test_reading_the_thread_is_needed_and_restricted_members_stay_on_their_properties(): void
    {
        $conversation = $this->threadFor($this->book('2026-12-10'));

        $cleaner = $this->createUser($this->organization, [RoleRegistry::CLEANER]);
        $this->actingAsUser($cleaner, $this->organization)
            ->postJson($this->renderUrl($conversation), ['body' => '{{ door_code }}'])
            ->assertForbidden();

        $elsewhere = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'currency' => 'CAD']);
        $member = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $member->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($elsewhere->getKey());

        $this->actingAsUser($member, $this->organization)
            ->postJson($this->renderUrl($conversation), ['body' => '{{ door_code }}'])
            ->assertForbidden();
    }

    public function test_a_snippet_with_an_unknown_variable_is_refused(): void
    {
        $this->actingAsUser($this->admin, $this->organization)
            ->postJson('/api/v1/saved-replies', ['name' => 'Parking', 'body' => 'Park at {{ parking_spot }}'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('body');

        $this->actingAsUser($this->admin, $this->organization)
            ->postJson('/api/v1/saved-replies', ['name' => 'Parking', 'body' => 'Park: {{ parking }}'])
            ->assertCreated();
    }

    public function test_a_scheduled_message_with_a_variable_left_unfilled_is_not_sent(): void
    {
        $reservation = $this->book('2026-12-10');
        $conversation = $this->threadFor($reservation);

        $scheduled = ScheduledMessage::query()->create([
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $conversation->getKey(),
            'created_by_id' => $this->admin->getKey(),
            'reservation_id' => $reservation->getKey(),
            'body' => 'Your code is {{ door_code }}.',
            'send_at' => CarbonImmutable::now()->subMinute(),
        ]);

        $this->artisan('messages:send-scheduled')->assertSuccessful();

        $scheduled->refresh();
        $this->assertSame(ScheduledMessage::STATUS_FAILED, $scheduled->status);
        $this->assertStringContainsString('{{ door_code }} could not be filled in', (string) $scheduled->failure_reason);
        $this->assertSame(0, $conversation->messages()->where('direction', 'outbound')->count());
    }

    private function renderUrl(Conversation $conversation): string
    {
        return '/api/v1/conversations/'.$conversation->getKey().'/render-template';
    }

    private function book(string $checkIn, int $balanceDue = 0): Reservation
    {
        $listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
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
            guestAttributes: ['first_name' => 'Ana', 'last_name' => 'Example', 'email' => 'ana-'.uniqid().'@example.test'],
            bookedAt: CarbonImmutable::now()->subDays(30),
        ));

        // Paid unless the test says otherwise: an unpaid booking is withheld the code.
        $reservation->forceFill(['balance_due' => $balanceDue])->save();

        return $reservation->fresh();
    }

    private function threadFor(Reservation $reservation): Conversation
    {
        $conversation = $this->app->make(ConversationService::class)->forReservation($reservation);
        $conversation->forceFill(['last_message_at' => CarbonImmutable::now()->subHour()])->save();

        return $conversation;
    }

    private function lock(): SmartLock
    {
        return SmartLock::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'name' => 'Front door',
            'provider' => 'nuki',
        ]);
    }

    private function code(SmartLock $lock, Reservation $reservation, string $code, string $status, bool $simulated = false): AccessCode
    {
        return AccessCode::query()->create([
            'organization_id' => $this->organization->getKey(),
            'smart_lock_id' => $lock->getKey(),
            'reservation_id' => $reservation->getKey(),
            'code' => $code,
            'purpose' => AccessCode::GUEST,
            'valid_from' => CarbonImmutable::now()->subDay(),
            'valid_until' => CarbonImmutable::now()->addDays(10),
            'status' => $status,
            'is_simulated' => $simulated,
        ]);
    }
}
