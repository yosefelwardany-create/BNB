<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Channels\Services\ChannelPuller;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Operations\Services\TurnoverScheduler;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Reservations\FakesChannexBooking;
use Tests\TestCase;

/**
 * The guest's Airbnb change request, as a decision card: the numbers worked
 * out on the server, Airbnb's own figures said to be Airbnb's, and an accept
 * that is "accepted on Airbnb, waiting for the updated booking" until the
 * booking revision that carries it out arrives, and only then applied (with
 * the cleaning moved). A request staff logged on an Airbnb booking cannot be
 * placed on Airbnb, so it is changed there and marked as handled. Channex is
 * faked; every id and name is made up.
 */
class ChannexChangeRequestTest extends TestCase
{
    use FakesChannexBooking;
    use RefreshDatabase;

    private const EVENT = 'f00dcafe-0000-4000-8000-0000000000e2';

    private Reservation $reservation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpChannexBooking();
        $this->goLiveAt(now()->subDays(30));
        $this->reservation = $this->deliver($this->revision('rev-1'));
        $this->conversationFor($this->reservation);
    }

    public function test_the_summary_says_what_the_guest_asked_for_in_airbnbs_own_figures(): void
    {
        $request = $this->pending();
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);

        $this->actingAsUser($staff, $this->organization)
            ->getJson($this->listUrl())
            ->assertOk()
            ->assertJsonPath('data.0.id', $request->getKey())
            ->assertJsonPath('data.0.origin', 'channex')
            ->assertJsonPath('data.0.summary.kind', 'extension')
            ->assertJsonPath('data.0.summary.kind_label', 'Extension')
            ->assertJsonPath('data.0.summary.current.nights', 4)
            ->assertJsonPath('data.0.summary.requested.nights', 6)
            ->assertJsonPath('data.0.summary.nights_change', 2)
            ->assertJsonPath('data.0.summary.guests_change', 1)
            ->assertJsonPath('data.0.summary.currency', 'EUR')
            ->assertJsonPath('data.0.summary.total.current.amount', 60000)
            ->assertJsonPath('data.0.summary.total.requested.amount', 90000)
            ->assertJsonPath('data.0.summary.total.delta.amount', 30000)
            ->assertJsonPath('data.0.summary.total.delta.currency', 'EUR')
            ->assertJsonPath('data.0.summary.total.direction', 'adds')
            ->assertJsonPath('data.0.summary.total.source', 'channel')
            ->assertJsonPath('data.0.summary.total.basis', 'Airbnb\'s own figures, from the change request.')
            // Airbnb's payout for what was asked: 900.00 less its 90.00. The
            // booking's own payout was never stored, so no difference is
            // claimed for it.
            ->assertJsonPath('data.0.summary.payout.requested.amount', 81000)
            ->assertJsonPath('data.0.summary.payout.requested.currency', 'EUR')
            ->assertJsonPath('data.0.summary.payout.current', null)
            ->assertJsonPath('data.0.summary.payout.delta', null)
            ->assertJsonPath('data.0.summary.payout.source', 'channel')
            ->assertJsonPath('data.0.decision.route', 'channex')
            ->assertJsonPath('data.0.decision.can_accept', true)
            ->assertJsonPath('data.0.outcome.state', 'pending');

        // The bell says the same, in one line.
        $body = (string) Notification::query()->where('type', 'reservation.alteration_request')->value('body');
        $this->assertStringStartsWith('Extension · +2 nights · +1 guest · adds EUR 300.00 · new payout EUR 810.00', $body);
        $data = Notification::query()->where('type', 'reservation.alteration_request')->firstOrFail()->data;
        $this->assertSame($request->getKey(), $data['alteration_request_id']);
        $this->assertSame($this->reservation->getKey(), $data['reservation_id']);
    }

    public function test_accepting_waits_for_airbnbs_updated_booking_and_only_then_applies_and_moves_the_clean(): void
    {
        $request = $this->pending();
        $clean = $this->app->make(TurnoverScheduler::class)->scheduleTurnover($this->reservation->fresh());
        $this->assertNotNull($clean);
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT], ['first_name' => 'Quinn', 'last_name' => 'Staffer']);

        $this->actingAsUser($staff, $this->organization)
            ->postJson($this->resolveUrl($request), ['decision' => 'accept', 'confirm' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'accepted')
            ->assertJsonPath('data.outcome.state', 'waiting_for_channel')
            ->assertJsonPath('data.outcome.text', 'Accepted on Airbnb by Quinn Staffer — waiting for Airbnb\'s updated booking.')
            ->assertJsonPath('data.applied_at', null)
            ->assertJsonPath('data.channel_answer', 'Channex took the answer. Airbnb changes the booking and tells the guest.');

        Http::assertSent(fn (Request $sent): bool => str_ends_with($sent->url(), '/live_feed/'.self::EVENT.'/resolve')
            && $sent->data() === ['resolution' => ['accept' => 'accept']]);

        // Nothing about the booking or its clean changed yet.
        $this->assertSame(4, (int) $this->reservation->fresh()->nights);
        $originalStart = $clean->fresh()->scheduled_start;

        // Airbnb's updated booking arrives.
        $this->deliver($this->revision('rev-2', $this->longer() + ['status' => 'modified']));

        $request->refresh();
        $this->assertNotNull($request->applied_at);
        $this->assertSame(6, (int) $this->reservation->fresh()->nights);
        $this->assertTrue(AuditLog::query()->where('action', 'reservation.alteration_request.applied')->exists());

        $this->actingAsUser($staff, $this->organization)
            ->getJson($this->listUrl())
            ->assertJsonPath('data.0.outcome.state', 'applied');

        $moved = $clean->fresh();
        $this->assertFalse($moved->scheduled_start->equalTo($originalStart));
        $this->assertTrue($moved->scheduled_start->equalTo($this->reservation->fresh()->departureMoment()));
        $this->assertArrayNotHasKey('turnover_pending', $request->metadata ?? []);
    }

    public function test_a_channex_refusal_leaves_it_waiting_with_the_reason_and_audits_the_attempt(): void
    {
        $request = $this->pending();
        $this->resolveAnswer = [422, ['errors' => ['code' => 'validation_error', 'title' => 'Alteration request expired']]];
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);

        $this->actingAsUser($staff, $this->organization)
            ->postJson($this->resolveUrl($request), ['decision' => 'decline', 'confirm' => true])
            ->assertUnprocessable();

        $request->refresh();
        $this->assertSame(ReservationAlterationRequest::PENDING, $request->status);
        $this->assertStringContainsString('422', (string) $request->last_error);
        $this->assertNull($request->channel_answer);
        $this->assertTrue(AuditLog::query()->where('action', 'reservation.alteration_request.refused')->exists());

        $this->actingAsUser($staff, $this->organization)
            ->getJson($this->listUrl())
            ->assertJsonPath('data.0.outcome.state', 'pending')
            ->assertJsonPath('data.0.decision.can_accept', true);
    }

    public function test_a_request_staff_log_on_an_airbnb_booking_is_changed_on_airbnb_and_marked_as_handled(): void
    {
        $staff = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);

        $logged = $this->actingAsUser($staff, $this->organization)
            ->postJson($this->listUrl(), ['kind' => 'late_check_out', 'check_out_time' => '13:00', 'guest_note' => 'Could we stay until one?'])
            ->assertCreated();

        $logged->assertJsonPath('data.decision.route', 'manual')
            ->assertJsonPath('data.decision.can_accept', false)
            ->assertJsonPath('data.decision.can_mark_handled', true)
            ->assertJsonPath('data.decision.airbnb_url', 'https://www.airbnb.com/hosting/reservations/details/'.self::CODE);
        $this->assertStringContainsString('Change it on Airbnb; Habitat picks up the updated booking', (string) $logged->json('data.decision.unsupported'));

        $id = $logged->json('data.id');
        $this->actingAsUser($staff, $this->organization)
            ->postJson($this->listUrl().'/'.$id.'/resolve', ['decision' => 'accept', 'confirm' => true])
            ->assertUnprocessable();

        $this->actingAsUser($staff, $this->organization)
            ->postJson($this->listUrl().'/'.$id.'/resolve', ['decision' => 'handled', 'confirm' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'handled');

        Http::assertNotSent(fn (Request $sent): bool => str_contains($sent->url(), '/resolve'));
        $this->assertNull($this->reservation->fresh()->check_out_time);
    }

    public function test_a_request_from_before_go_live_offers_no_decision_and_refuses_one(): void
    {
        $this->goLiveAt(now()->subHour());
        $staff = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->alterationEvents = [$this->alterationEvent(self::EVENT, $this->longer(), now()->subDays(2))];
        $this->app->make(ChannelPuller::class)->pullReservationsNow($this->account->fresh());
        $request = ReservationAlterationRequest::query()->sole();

        $this->assertTrue($request->is_history);
        $this->assertSame(0, Notification::query()->where('type', 'reservation.alteration_request')->count());

        $this->actingAsUser($staff, $this->organization)
            ->getJson($this->listUrl())
            ->assertJsonPath('data.0.is_history', true)
            ->assertJsonPath('data.0.decision.can_accept', false)
            ->assertJsonPath('data.0.decision.can_decline', false)
            ->assertJsonPath('data.0.can_resolve', false)
            ->assertJsonPath('data.0.conflicts', null);

        $this->actingAsUser($staff, $this->organization)
            ->postJson($this->resolveUrl($request), ['decision' => 'accept', 'confirm' => true])
            ->assertUnprocessable();

        Http::assertNotSent(fn (Request $sent): bool => str_contains($sent->url(), '/resolve'));
    }

    // ------------------------------------------------------------------

    private function pending(): ReservationAlterationRequest
    {
        $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->alterationEvents = [$this->alterationEvent(self::EVENT, $this->longer())];
        $this->app->make(ChannelPuller::class)->pullReservationsNow($this->account->fresh());

        return ReservationAlterationRequest::query()->sole();
    }

    /**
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

    private function listUrl(): string
    {
        return '/api/v1/reservations/'.$this->reservation->getKey().'/alteration-requests';
    }

    private function resolveUrl(ReservationAlterationRequest $request): string
    {
        return $this->listUrl().'/'.$request->getKey().'/resolve';
    }

    private function goLiveAt(\DateTimeInterface $at): void
    {
        DB::table('platform_settings')->updateOrInsert(
            ['key' => 'channels.act_on_messages_from'],
            ['value' => json_encode(['value' => CarbonImmutable::instance($at)->toIso8601String()]), 'updated_at' => now(), 'created_at' => now()],
        );
    }
}
