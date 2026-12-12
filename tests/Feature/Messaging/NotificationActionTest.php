<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Listings\Models\Listing;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Agents\SuggestedRepliesSetup;
use Tests\TestCase;

/**
 * Acting from the bell: what a notification is about, as it stands now.
 *
 * The drawer asks this before it offers a button, so a change request already
 * answered in the thread shows its outcome, and a held reply a colleague sent
 * shows who sent it. Acting goes through the thread's own endpoints, tested
 * where they live; here, that the state read is the live one and that
 * nobody sees what they may not. Every name is made up; nothing reaches a
 * guest (the agent's channel is a faked Hostex).
 */
class NotificationActionTest extends TestCase
{
    use RefreshDatabase;
    use SuggestedRepliesSetup;

    public function test_a_change_request_notification_reads_the_request_as_it_is_now(): void
    {
        [$reservation, $admin, $staff] = $this->directBooking();

        $logged = $this->actingAsUser($staff, $this->organization)
            ->postJson('/api/v1/reservations/'.$reservation->getKey().'/alteration-requests', ['kind' => 'late_check_out', 'check_out_time' => '13:00'])
            ->assertCreated();

        $notification = Notification::query()->where('user_id', $admin->getKey())->where('type', 'reservation.alteration_request')->sole();
        $this->assertSame($logged->json('data.id'), $notification->data['alteration_request_id']);
        $this->assertSame($reservation->getKey(), $notification->data['reservation_id']);

        $this->actingAsUser($admin, $this->organization)
            ->getJson('/api/v1/notifications/'.$notification->getKey().'/action')
            ->assertOk()
            ->assertJsonPath('data.kind', 'change_request')
            ->assertJsonPath('data.reservation_id', $reservation->getKey())
            ->assertJsonPath('data.can_answer', true)
            ->assertJsonPath('data.request.id', $logged->json('data.id'))
            ->assertJsonPath('data.request.summary.kind_label', 'Late check-out')
            ->assertJsonPath('data.request.decision.can_accept', true)
            ->assertJsonPath('data.request.outcome.state', 'pending');

        // Answered somewhere else: the drawer shows the outcome, not buttons.
        $this->actingAsUser($admin, $this->organization)
            ->postJson('/api/v1/reservations/'.$reservation->getKey().'/alteration-requests/'.$logged->json('data.id').'/resolve', ['decision' => 'accept', 'confirm' => true])
            ->assertOk();

        $this->actingAsUser($admin, $this->organization)
            ->getJson('/api/v1/notifications/'.$notification->getKey().'/action')
            ->assertJsonPath('data.request.is_pending', false)
            ->assertJsonPath('data.request.decision.can_accept', false)
            ->assertJsonPath('data.request.outcome.state', 'applied');
    }

    public function test_somebody_restricted_to_other_properties_is_told_only_that_they_cannot_see_it(): void
    {
        [$reservation, , $staff] = $this->directBooking();

        // A manager who decides change requests, but only on other properties.
        $restricted = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $this->membershipOf($restricted, $this->organization);
        $membership->restricted_to_properties = true;
        $membership->save();
        $this->app->make(AccessControl::class)->forget($membership);
        $this->app->make(AccessControl::class)->flushMemo();

        $logged = $this->actingAsUser($staff, $this->organization)
            ->postJson('/api/v1/reservations/'.$reservation->getKey().'/alteration-requests', ['kind' => 'guest_count', 'guests' => 3])
            ->assertCreated();

        // Not told by a logged request: they cannot see the property.
        $this->assertSame(0, Notification::query()->where('user_id', $restricted->getKey())->count());

        // A notification raised for everyone who reads messages still opens
        // nothing for them.
        $notification = $this->app->make(Notifier::class)->notify(
            recipient: $restricted,
            type: 'reservation.alteration_request',
            title: 'A guest asked to change their booking',
            data: ['reservation_id' => $reservation->getKey(), 'alteration_request_id' => $logged->json('data.id')],
            organizationId: $this->organization->getKey(),
        );

        $this->actingAsUser($restricted, $this->organization)
            ->getJson('/api/v1/notifications/'.$notification->getKey().'/action')
            ->assertOk()
            ->assertJsonPath('data.kind', 'unavailable')
            ->assertJsonMissingPath('data.request');

        // And nobody reads somebody else's bell.
        $this->actingAsUser($staff, $this->organization)
            ->getJson('/api/v1/notifications/'.$notification->getKey().'/action')
            ->assertNotFound();
    }

    public function test_a_held_reply_notification_reads_the_draft_and_then_who_sent_or_discarded_it(): void
    {
        $thread = $this->liveThread();
        $guest = $this->guestWrites($thread, 'Is there parking near the flat?');
        $this->agentReplies($guest);

        $notification = Notification::query()->where('user_id', $this->user->getKey())->where('type', 'agent.held')->sole();
        $note = $thread->messages()->where('is_internal_note', true)->where('body', 'like', 'Automatic reply held for review:%')->sole();

        $this->getJson('/api/v1/notifications/'.$notification->getKey().'/action')
            ->assertOk()
            ->assertJsonPath('data.kind', 'held_draft')
            ->assertJsonPath('data.conversation_id', $thread->getKey())
            ->assertJsonPath('data.note_id', $note->getKey())
            ->assertJsonPath('data.can_send', true)
            ->assertJsonPath('data.draft.reply', 'Street parking is free after 6pm.')
            ->assertJsonPath('data.draft.state', 'pending');

        // Sent from the bell exactly as from the thread: the conversation's
        // own send, with the draft it is.
        $this->postJson("/api/v1/conversations/{$thread->getKey()}/messages", [
            'body' => 'Street parking is free after 6pm, and there is a garage nearby.',
            'held_draft_id' => $note->getKey(),
        ])->assertCreated();

        $this->getJson('/api/v1/notifications/'.$notification->getKey().'/action')
            ->assertJsonPath('data.draft.state', 'sent')
            ->assertJsonPath('data.draft.edited', true)
            ->assertJsonPath('data.draft.by', $this->user->name);
    }

    public function test_a_notification_with_nothing_to_act_on_says_so(): void
    {
        $thread = $this->liveThread();
        $notification = $this->app->make(Notifier::class)->notify(
            recipient: $this->user,
            type: 'agent.held',
            title: 'The agent was not sure',
            data: ['conversation_id' => $thread->getKey(), 'message_id' => 'no-such-message'],
            organizationId: $this->organization->getKey(),
        );

        $this->getJson('/api/v1/notifications/'.$notification->getKey().'/action')
            ->assertJsonPath('data.kind', 'held_draft')
            ->assertJsonPath('data.draft', null)
            ->assertJsonPath('data.message', 'No draft is waiting for this message. Open the thread to answer the guest.');

        $other = $this->app->make(Notifier::class)->notify(
            recipient: $this->user,
            type: 'agent.replied',
            title: 'The agent replied',
            organizationId: $this->organization->getKey(),
        );

        $this->getJson('/api/v1/notifications/'.$other->getKey().'/action')->assertJsonPath('data.kind', 'none');
    }

    /**
     * A direct booking, an admin who decides and a member of staff who logs.
     *
     * @return array{0: Reservation, 1: User, 2: User}
     */
    private function directBooking(): array
    {
        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);
        $property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'currency' => 'EUR',
            'base_rate' => 10000,
            'cleaning_fee' => 5000,
        ]);
        $listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'EUR',
            'minimum_nights' => 1,
        ]);
        $admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT], ['first_name' => 'Sam', 'last_name' => 'Staffer']);
        $this->actingForOrganization($this->organization);

        $start = CarbonImmutable::now($property->timezone)->startOfDay()->addDays(20);
        $reservation = $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing,
            checkIn: $start,
            checkOut: $start->addDays(3),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: ['first_name' => 'Casey', 'last_name' => 'Testguest', 'email' => 'casey-'.uniqid().'@example.test'],
        ));

        $this->assertSame(0, ReservationAlterationRequest::query()->count());

        return [$reservation, $admin, $staff];
    }
}
