<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Models\ChannelWebhookEvent;
use App\Domain\Channels\Services\ChannelPuller;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Reservations\Models\ReservationRevision;
use App\Domain\Users\Support\RoleRegistry;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Reservations\FakesChannexBooking;
use Tests\TestCase;

/**
 * A guest's own request to change their Airbnb booking, relayed by Channex as
 * an `alteration_request` webhook and kept in its live feed.
 *
 * Recorded once, on the booking and its conversation, with the dates, guests
 * and price asked for, and left pending. A person accepts or declines it,
 * which calls Channex's `live_feed/{id}/resolve`; nothing resolves it on its
 * own. One that arrived before go-live is history: kept, not notified. Every
 * id and name here is made up and Channex is faked.
 */
class ChannexAlterationRequestTest extends TestCase
{
    use FakesChannexBooking;
    use RefreshDatabase;

    private const EVENT = 'f00dcafe-0000-4000-8000-0000000000e1';

    private Reservation $reservation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpChannexBooking();
        $this->goLiveAt(now()->subDays(30));
        $this->reservation = $this->deliver($this->revision('rev-1'));
        $this->conversationFor($this->reservation);
    }

    public function test_a_change_request_webhook_records_the_request_on_the_booking_and_its_thread(): void
    {
        $this->alterationEvents = [$this->alterationEvent(self::EVENT, $this->longer())];
        $this->createUser($this->organization);
        $this->app->make(TenantContext::class)->clear();

        $this->webhook(['live_feed_event_id' => self::EVENT, 'resolved' => false])->assertStatus(202);

        $request = $this->withoutScope(fn () => ReservationAlterationRequest::query()->withoutGlobalScope('organization')->sole());
        $this->assertSame(ReservationAlterationRequest::PENDING, $request->status);
        $this->assertSame($this->reservation->getKey(), $request->reservation_id);
        $this->assertNotNull($request->conversation_id);
        $this->assertSame(self::EVENT, $request->live_feed_event_id);
        $this->assertSame($this->reservation->check_out_date->addDays(2)->toDateString(), $request->requested_check_out->toDateString());
        $this->assertSame(3, $request->requested_guests);
        $this->assertSame(90000, $request->requested_total);
        $this->assertSame(60000, $request->current_total);
        $this->assertFalse($request->is_history);

        // Staff are told; the guest is not answered.
        $this->assertNotNull($request->notified_at);
        $this->assertSame(1, $this->withoutScope(fn () => Notification::query()->withoutGlobalScope('organization')->where('type', 'reservation.alteration_request')->count()));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/resolve'));

        // And the conversation is read as before.
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/message_threads'));
        $this->assertSame(ChannelWebhookEvent::PROCESSED, $this->withoutScope(fn () => ChannelWebhookEvent::query()->withoutGlobalScope('organization')->sole()->status));
    }

    public function test_a_webhook_that_does_not_name_its_event_is_found_in_the_live_feed(): void
    {
        $this->alterationEvents = [$this->alterationEvent(self::EVENT, $this->longer())];
        $this->app->make(TenantContext::class)->clear();

        $this->webhook(['id' => 'alt-unknown', 'resolved' => false])->assertStatus(202);

        $request = $this->withoutScope(fn () => ReservationAlterationRequest::query()->withoutGlobalScope('organization')->sole());
        $this->assertSame(self::EVENT, $request->live_feed_event_id);
        $this->assertSame($this->reservation->getKey(), $request->reservation_id);
    }

    public function test_the_bookings_import_picks_change_requests_up_from_the_live_feed_once(): void
    {
        $this->alterationEvents = [$this->alterationEvent(self::EVENT, $this->longer())];

        $first = $this->app->make(ChannelPuller::class)->pullReservationsNow($this->account->fresh());
        $second = $this->app->make(ChannelPuller::class)->pullReservationsNow($this->account->fresh());

        $this->assertSame(1, $first['reservations']['alteration_requests'] ?? null);
        $this->assertSame(0, $second['reservations']['alteration_requests'] ?? null);
        $this->assertSame(1, ReservationAlterationRequest::query()->count());
    }

    public function test_one_answered_on_airbnb_is_closed_here_without_anybody_resolving_it(): void
    {
        $this->alterationEvents = [$this->alterationEvent(self::EVENT, $this->longer())];
        $this->app->make(ChannelPuller::class)->pullReservationsNow($this->account->fresh());

        $this->alterationEvents = [$this->alterationEvent(self::EVENT, $this->longer(), payload: ['resolved' => true, 'resolution' => 'declined'])];
        $this->app->make(ChannelPuller::class)->pullReservationsNow($this->account->fresh());

        $request = ReservationAlterationRequest::query()->sole();
        $this->assertSame(ReservationAlterationRequest::DECLINED, $request->status);
        $this->assertSame(ReservationAlterationRequest::RESOLVED_ON_CHANNEL, $request->resolution_source);
        $this->assertNull($request->resolved_by_id);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/resolve'));
    }

    public function test_one_from_before_go_live_is_history_kept_but_not_notified(): void
    {
        $this->goLiveAt(now()->subHour());
        $this->createUser($this->organization);
        $this->alterationEvents = [$this->alterationEvent(self::EVENT, $this->longer(), now()->subDays(2))];

        $this->app->make(ChannelPuller::class)->pullReservationsNow($this->account->fresh());

        $request = ReservationAlterationRequest::query()->sole();
        $this->assertTrue($request->is_history);
        $this->assertNull($request->notified_at);
        $this->assertSame(0, Notification::query()->where('type', 'reservation.alteration_request')->count());
    }

    public function test_accepting_calls_channex_resolve_only_after_the_person_confirms(): void
    {
        $request = $this->pending();
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $url = '/api/v1/reservations/'.$this->reservation->getKey().'/alteration-requests/'.$request->getKey().'/resolve';

        $this->actingAsUser($staff, $this->organization)
            ->getJson('/api/v1/reservations/'.$this->reservation->getKey().'/alteration-requests')
            ->assertOk()
            ->assertJsonPath('data.0.can_resolve', true)
            ->assertJsonPath('data.0.requested.nights', 6)
            ->assertJsonPath('data.0.difference.formatted', '300.00');

        $this->postJson($url, ['decision' => 'accept'])->assertUnprocessable()->assertJsonValidationErrors('confirm');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/resolve'));

        $this->postJson($url, ['decision' => 'accept', 'confirm' => true])
            ->assertOk()
            ->assertJsonPath('data.status', ReservationAlterationRequest::ACCEPTED)
            ->assertJsonPath('data.resolved_by', $staff->fullName())
            ->assertJsonPath('data.resolution_source', ReservationAlterationRequest::RESOLVED_IN_HABITAT);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/live_feed/'.self::EVENT.'/resolve')
            && $request->data() === ['resolution' => ['accept' => 'accept']]);

        // Answered once: a second answer is refused before Channex is asked.
        $this->postJson($url, ['decision' => 'decline', 'confirm' => true])->assertUnprocessable();
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/resolve')));

        // When Airbnb then changes the booking, the history says why.
        $this->deliver($this->revision('rev-2', $this->longer() + ['status' => 'modified']));
        $revision = ReservationRevision::query()->sole();
        $this->assertSame($request->getKey(), $revision->alteration_request_id);
        $this->assertSame('Airbnb, through Channex: the guest\'s change request, accepted in Habitat by '.$staff->fullName(), $revision->changed_by);
    }

    public function test_declining_sends_decline(): void
    {
        $request = $this->pending();
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);

        $this->actingAsUser($staff, $this->organization)
            ->postJson('/api/v1/reservations/'.$this->reservation->getKey().'/alteration-requests/'.$request->getKey().'/resolve', ['decision' => 'decline', 'confirm' => true])
            ->assertOk()
            ->assertJsonPath('data.status', ReservationAlterationRequest::DECLINED);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/resolve')
            && $request->data() === ['resolution' => ['accept' => 'decline']]);
    }

    public function test_a_channex_error_is_shown_and_the_request_stays_pending(): void
    {
        $request = $this->pending();
        $this->resolveAnswer = [422, ['errors' => ['code' => 'validation_error', 'title' => 'Alteration request expired']]];
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);

        $this->actingAsUser($staff, $this->organization)
            ->postJson('/api/v1/reservations/'.$this->reservation->getKey().'/alteration-requests/'.$request->getKey().'/resolve', ['decision' => 'accept', 'confirm' => true])
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'still waiting'));

        $request->refresh();
        $this->assertSame(ReservationAlterationRequest::PENDING, $request->status);
        $this->assertNotNull($request->last_error);
        $this->assertNull($request->resolved_by_id);
    }

    public function test_answering_takes_the_permissions_to_change_bookings_and_message_guests(): void
    {
        $request = $this->pending();
        $url = '/api/v1/reservations/'.$this->reservation->getKey().'/alteration-requests/'.$request->getKey().'/resolve';

        $this->actingAsUser($this->userWith(['reservations.view', 'reservations.update', 'messages.view']), $this->organization)
            ->postJson($url, ['decision' => 'accept', 'confirm' => true])->assertForbidden();

        $this->actingAsUser($this->userWith(['reservations.view', 'messages.view', 'messages.send']), $this->organization)
            ->postJson($url, ['decision' => 'accept', 'confirm' => true])->assertForbidden();

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/resolve'));
        $this->assertSame(ReservationAlterationRequest::PENDING, $request->fresh()->status);
    }

    // ------------------------------------------------------------------

    private function pending(): ReservationAlterationRequest
    {
        $this->alterationEvents = [$this->alterationEvent(self::EVENT, $this->longer())];
        $this->app->make(ChannelPuller::class)->pullReservationsNow($this->account->fresh());

        return ReservationAlterationRequest::query()->sole();
    }

    /**
     * The booking as the guest wants it: two more nights, three guests.
     *
     * @return array<string, mixed>
     */
    private function longer(): array
    {
        return [
            'arrival_date' => $this->reservation->check_in_date->toDateString(),
            'departure_date' => $this->reservation->check_out_date->addDays(2)->toDateString(),
            'occupancy' => ['adults' => 2, 'children' => 1],
        ];
    }

    private function goLiveAt(\DateTimeInterface $at): void
    {
        DB::table('platform_settings')->updateOrInsert(
            ['key' => 'channels.act_on_messages_from'],
            ['value' => json_encode(['value' => CarbonImmutable::instance($at)->toIso8601String()]), 'updated_at' => now(), 'created_at' => now()],
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function webhook(array $payload): TestResponse
    {
        $body = (string) json_encode([
            'event' => 'alteration_request',
            'property_id' => self::PROPERTY,
            'user_id' => 'user-1',
            'timestamp' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'payload' => $payload + ['property_id' => self::PROPERTY],
        ]);

        return $this->call('POST', '/webhooks/channels/'.$this->account->getKey(), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HABITAT_WEBHOOK_SECRET' => self::WEBHOOK_SECRET,
        ], $body);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    private function withoutScope(callable $read): mixed
    {
        return $this->app->make(TenantContext::class)->withoutScope($read);
    }
}
