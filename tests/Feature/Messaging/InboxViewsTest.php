<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Guests\Models\Guest;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Messaging\Services\Handoffs;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The inbox as staff asked for it: every chat by default, "needs reply" and
 * "needs help" as filters, guests findable, each message saying who sent it.
 *
 * Nothing here reaches a guest: threads without a channel are delivered by
 * the simulated transport.
 */
class InboxViewsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Listing $listing;

    private User $staff;

    private ConversationService $conversations;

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
        $this->listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'CAD',
            'minimum_nights' => 1,
        ]);
        $this->staff = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->conversations = $this->app->make(ConversationService::class);
    }

    public function test_every_conversation_is_listed_by_default(): void
    {
        $waiting = $this->conversations->forReservation($this->book('Delicia'));
        $this->conversations->recordInbound($waiting, ['body' => 'How long can I stay?']);

        $answered = $this->conversations->forReservation($this->book('Bhumika', 30));
        $this->conversations->recordInbound($answered, ['body' => 'Is the red room free?']);
        $this->asStaff();
        $this->conversations->send($answered->fresh(), ['body' => 'It is.']);

        $archived = $this->conversations->forReservation($this->book('Alan', 40));
        $this->conversations->archive($archived);

        $response = $this->asStaff()->getJson('/api/v1/conversations');

        $response->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_needs_reply_is_a_filter_not_the_only_view(): void
    {
        $waiting = $this->conversations->forReservation($this->book('Delicia'));
        $this->conversations->recordInbound($waiting, ['body' => 'How long can I stay?']);
        $answered = $this->conversations->forReservation($this->book('Bhumika', 30));
        $this->conversations->recordInbound($answered, ['body' => 'Is the red room free?']);
        $this->asStaff();
        $this->conversations->send($answered->fresh(), ['body' => 'It is.']);

        $response = $this->asStaff()->getJson('/api/v1/conversations?filter=awaiting_reply');

        $response->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $waiting->getKey());
    }

    public function test_a_guest_is_found_by_name_email_or_phone(): void
    {
        $delicia = $this->conversations->forReservation($this->book('Delicia', 20, 'Moreau', '+1 416 555 0199'));
        $this->conversations->forReservation($this->book('Bhumika', 30));

        foreach (['delicia', 'Delicia Moreau', 'moreau', 'delicia.moreau@', '555 0199'] as $term) {
            $this->asStaff()->getJson('/api/v1/conversations?search='.urlencode($term))
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $delicia->getKey());
        }
    }

    public function test_the_list_comes_a_page_at_a_time(): void
    {
        foreach (['Ana', 'Ben', 'Cy'] as $i => $name) {
            $this->conversations->forReservation($this->book($name, 20 + 10 * $i));
        }

        $this->asStaff()->getJson('/api/v1/conversations?per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);
    }

    public function test_the_list_carries_only_what_a_row_shows(): void
    {
        $this->conversations->forReservation($this->book('Delicia'));

        $row = $this->asStaff()->getJson('/api/v1/conversations')->assertOk()->json('data.0');

        // The property's name, not its whole description and agent set-up,
        // fifty times over; and its clock, which the row's time is read on.
        $this->assertSame(['id', 'name', 'display_name', 'timezone'], array_keys($row['property']));
        $this->assertSame('Delicia', $row['guest']['first_name']);
        $this->assertArrayNotHasKey('lifetime_value', $row['guest']);
        $this->assertSame('confirmed', $row['reservation']['status']);
    }

    public function test_each_message_says_whether_a_guest_staff_or_the_bot_sent_it(): void
    {
        $conversation = $this->conversations->forReservation($this->book('Delicia'));
        $this->conversations->recordInbound($conversation, ['body' => 'Is there parking?']);
        $this->asStaff();
        $this->conversations->send($conversation->fresh(), ['body' => 'Yes, behind the house.']);
        $this->conversations->send($conversation->fresh(), [
            'body' => 'Parking is free.', 'author_type' => 'ai', 'author_name' => 'Habi', 'is_ai_generated' => true,
        ]);
        $this->conversations->recordDeliveredElsewhere($conversation->fresh(), [
            'body' => 'Typed into Airbnb.', 'transport' => 'channel', 'user_id' => null,
        ]);

        $messages = collect($this->asStaff()->getJson("/api/v1/conversations/{$conversation->getKey()}")
            ->assertOk()->json('data.messages'))->keyBy('body');

        $this->assertSame('guest', $messages['Is there parking?']['sender']['kind']);
        $this->assertSame('staff', $messages['Yes, behind the house.']['sender']['kind']);
        $this->assertSame('bot', $messages['Parking is free.']['sender']['kind']);
        $this->assertSame('Habi', $messages['Parking is free.']['sender']['label']);
        $this->assertSame('staff', $messages['Typed into Airbnb.']['sender']['kind']);
    }

    public function test_a_conversation_handed_to_a_person_is_its_own_filter_and_count(): void
    {
        $handed = $this->conversations->forReservation($this->book('Delicia'));
        $this->conversations->recordInbound($handed, ['body' => 'Can I bring a dog?']);
        $this->app->make(Handoffs::class)->flag($handed->fresh(), 'Pets are not covered in the knowledge base.');
        $this->conversations->forReservation($this->book('Bhumika', 30));

        $this->asStaff()->getJson('/api/v1/conversations?filter=needs_help')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $handed->getKey())
            ->assertJsonPath('data.0.needs_human.reason', 'Pets are not covered in the knowledge base.');

        $this->asStaff()->getJson('/api/v1/conversations/summary')
            ->assertOk()
            ->assertJsonPath('data.needs_help', 1);
    }

    public function test_a_staff_reply_or_marking_it_handled_clears_the_hand_off(): void
    {
        $handoffs = $this->app->make(Handoffs::class);
        $conversation = $this->conversations->forReservation($this->book('Delicia'));
        $this->conversations->recordInbound($conversation, ['body' => 'Can I bring a dog?']);
        $handoffs->flag($conversation->fresh(), 'Pets.');

        // The bot answering a later message does not take it off a person's desk.
        $this->conversations->send($conversation->fresh(), ['body' => 'Hello again.', 'author_type' => 'ai']);
        $this->assertNotNull($conversation->fresh()->needs_human_at);

        $this->asStaff();
        $this->conversations->send($conversation->fresh(), ['body' => 'Small dogs are fine.']);
        $this->assertNull($conversation->fresh()->needs_human_at);

        $handoffs->flag($conversation->fresh(), 'Pets again.');
        $this->asStaff()->postJson("/api/v1/conversations/{$conversation->getKey()}/handled")
            ->assertOk()
            ->assertJsonPath('data.needs_human', null);
        $this->assertNull($conversation->fresh()->needs_human_at);
    }

    public function test_an_inquiry_shows_as_one_in_the_thread(): void
    {
        $reservation = $this->book('Delicia');
        $reservation->forceFill(['status' => ReservationStatus::Inquiry->value])->save();
        $conversation = $this->conversations->forReservation($reservation);

        $this->asStaff()->getJson("/api/v1/conversations/{$conversation->getKey()}")
            ->assertOk()
            ->assertJsonPath('data.reservation.status', 'inquiry')
            ->assertJsonPath('data.reservation.status_label', 'Inquiry');
    }

    /*
     * Every query is a round trip to a database that is not next door, so the
     * badge the whole app polls answers in one, not one per number.
     */
    public function test_the_summary_counts_in_one_query(): void
    {
        $waiting = $this->conversations->forReservation($this->book('Delicia'));
        $this->conversations->recordInbound($waiting, ['body' => 'How long can I stay?']);
        $this->app->make(Handoffs::class)->flag($waiting, 'The guest asked for a refund.');
        $this->conversations->forReservation($this->book('Bhumika', 30));

        $sql = $this->queriesDuring(fn () => $this->asStaff()->getJson('/api/v1/conversations/summary')
            ->assertOk()
            ->assertJsonPath('data.all', 2)
            ->assertJsonPath('data.awaiting_reply', 1)
            ->assertJsonPath('data.needs_help', 1));

        $this->assertCount(1, array_filter($sql, fn (string $q) => str_contains($q, 'from "conversations"')));
        // Sign-in and tenancy read it twice and permissions once; the counts
        // themselves must not add one each.
        $this->assertLessThanOrEqual(4, count(array_filter($sql, fn (string $q) => str_contains($q, 'from "memberships"'))));
    }

    public function test_the_list_costs_the_same_however_many_rows_it_has(): void
    {
        $this->conversations->forReservation($this->book('Ana'));
        // Once first, so the permission cache is warm for both counts.
        $this->asStaff()->getJson('/api/v1/conversations')->assertOk();
        $one = count($this->queriesDuring(fn () => $this->asStaff()->getJson('/api/v1/conversations')->assertOk()));

        foreach (['Ben', 'Cy', 'Dee', 'Eve'] as $i => $name) {
            $conversation = $this->conversations->forReservation($this->book($name, 30 + 10 * $i));
            $this->conversations->recordInbound($conversation, ['body' => 'Hello']);
        }

        $five = count($this->queriesDuring(fn () => $this->asStaff()->getJson('/api/v1/conversations')
            ->assertOk()
            ->assertJsonCount(5, 'data')));

        $this->assertSame($one, $five);
    }

    /*
     * A member kept to some properties sees only those properties' chats, in
     * the list and in every count; the counts are one statement now, and the
     * restriction must be in each part of it.
     */
    public function test_a_member_kept_to_one_property_sees_only_its_chats_and_counts(): void
    {
        $mine = $this->conversations->forReservation($this->book('Delicia'));
        $this->conversations->recordInbound($mine, ['body' => 'How long can I stay?']);

        $other = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'currency' => 'CAD']);
        $otherListing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $other->getKey(),
            'currency' => 'CAD',
            'minimum_nights' => 1,
        ]);
        $theirs = $this->conversations->forReservation($this->book('Bhumika', 30, listing: $otherListing));
        $this->conversations->recordInbound($theirs, ['body' => 'Is the red room free?']);
        $this->app->make(Handoffs::class)->flag($theirs, 'The guest asked for a refund.');

        $membership = $this->staff->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($this->listing->property_id);

        $this->asStaff()->getJson('/api/v1/conversations')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->getKey());

        $this->asStaff()->getJson('/api/v1/conversations/summary')
            ->assertOk()
            ->assertJsonPath('data.all', 1)
            ->assertJsonPath('data.inbox', 1)
            ->assertJsonPath('data.awaiting_reply', 1)
            ->assertJsonPath('data.unassigned', 1)
            ->assertJsonPath('data.needs_help', 0);
    }

    // ------------------------------------------------------------------

    /** @return list<string> the SQL run while the callback ran */
    private function queriesDuring(callable $callback): array
    {
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });
        $callback();
        DB::getEventDispatcher()?->forget(QueryExecuted::class);

        return $sql;
    }

    private function asStaff(): static
    {
        return $this->actingAsUser($this->staff, $this->organization);
    }

    private function book(string $first, int $startOffset = 20, string $last = 'Silva', ?string $phone = null, ?Listing $listing = null): Reservation
    {
        $start = CarbonImmutable::now()->startOfDay()->addDays($startOffset);

        return $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing ?? $this->listing,
            checkIn: $start,
            checkOut: $start->addDays(3),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: array_filter([
                'first_name' => $first,
                'last_name' => $last,
                'email' => mb_strtolower($first.'.'.$last).'@example.test',
                'phone' => $phone,
            ]),
            bookedAt: CarbonImmutable::now(),
        ));
    }
}
