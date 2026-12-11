<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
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
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Each row of the inbox says which room the guest is in and which agent
 * answers them, as a face and a name, without the list costing a query more
 * per row. Names are invented; nothing reaches a guest.
 */
class InboxListRoomAgentTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private Listing $room;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'CAD']);
        $this->staff = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->actingAsUser($this->staff, $this->organization);
        $this->property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(), 'name' => 'Casa Example', 'internal_name' => null, 'currency' => 'CAD', 'base_rate' => 10000, 'max_occupancy' => 4,
        ]);
        $this->room = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey(),
            'name' => 'Room 3 · Garden', 'currency' => 'CAD', 'minimum_nights' => 1,
        ]);
        app(AgentBriefStore::class)->save($this->property, [
            'bot_name' => 'Alex', 'bot_avatar' => 'nova', 'persona' => 'Warm and brief.', 'extra_knowledge' => 'The wifi password is secret.',
        ]);
    }

    public function test_a_row_names_the_booked_room_and_the_agent_and_nothing_more(): void
    {
        $this->conversations()->forReservation($this->book('Marta'));

        $row = $this->getJson('/api/v1/conversations')->assertOk()->json('data.0');

        $this->assertSame(['name' => 'Room 3 · Garden', 'kind' => 'listing'], $row['room']);
        $this->assertSame(['name' => 'Alex', 'initial' => 'A', 'avatar' => 'nova', 'avatar_url' => null, 'enabled' => false], $row['agent']);
        // Only the face and the name: the rest of the agent's set-up stays home.
        $this->assertStringNotContainsString('wifi password', json_encode($row));
        $this->assertStringNotContainsString('Warm and brief', json_encode($row));
    }

    public function test_without_a_booking_the_threads_room_then_the_property_is_named(): void
    {
        $onRoom = Conversation::query()->create([
            'organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey(),
            'listing_id' => $this->room->getKey(), 'participant_type' => 'guest', 'subject' => 'Asking about May',
        ]);
        $onProperty = Conversation::query()->create([
            'organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey(),
            'participant_type' => 'guest', 'subject' => 'A question',
        ]);
        $nowhere = Conversation::query()->create([
            'organization_id' => $this->organization->getKey(), 'participant_type' => 'guest', 'subject' => 'General enquiry',
        ]);

        $rows = collect($this->getJson('/api/v1/conversations')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(['name' => 'Room 3 · Garden', 'kind' => 'listing'], $rows[$onRoom->getKey()]['room']);
        $this->assertSame(['name' => 'Casa Example', 'kind' => 'property'], $rows[$onProperty->getKey()]['room']);
        $this->assertNull($rows[$nowhere->getKey()]['room']);
        $this->assertNull($rows[$nowhere->getKey()]['agent']);
    }

    public function test_the_list_costs_the_same_queries_for_one_conversation_as_for_ten(): void
    {
        $first = $this->conversations()->forReservation($this->book('Marta'));
        $this->conversations()->recordInbound($first, ['body' => 'Hello']);

        // Once first, so the permission cache is warm for both counts.
        $this->getJson('/api/v1/conversations')->assertOk();
        $one = count($this->queriesDuring(fn () => $this->getJson('/api/v1/conversations')->assertOk()->assertJsonCount(1, 'data')));

        // Nine more, on their own rooms and properties, each with an agent.
        foreach (range(1, 9) as $i) {
            $property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'currency' => 'CAD', 'base_rate' => 10000, 'max_occupancy' => 4]);
            app(AgentBriefStore::class)->save($property, ['bot_name' => 'Agent '.$i, 'bot_avatar' => 'pixel']);
            $room = Listing::factory()->published()->create([
                'organization_id' => $this->organization->getKey(), 'property_id' => $property->getKey(), 'currency' => 'CAD', 'minimum_nights' => 1,
            ]);
            $conversation = $this->conversations()->forReservation($this->book('Guest'.$i, 20 + 5 * $i, $room));
            $this->conversations()->recordInbound($conversation, ['body' => 'Hello']);
        }

        $ten = count($this->queriesDuring(fn () => $this->getJson('/api/v1/conversations')
            ->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.per_page', 25)));

        $this->assertSame($one, $ten);
    }

    // ------------------------------------------------------------------

    private function conversations(): ConversationService
    {
        return $this->app->make(ConversationService::class);
    }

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

    private function book(string $first, int $startOffset = 20, ?Listing $listing = null): Reservation
    {
        $start = CarbonImmutable::now()->startOfDay()->addDays($startOffset);

        return $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing ?? $this->room,
            checkIn: $start,
            checkOut: $start->addDays(3),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: ['first_name' => $first, 'last_name' => 'Example', 'email' => mb_strtolower($first).'@example.com'],
            bookedAt: CarbonImmutable::now(),
        ));
    }
}
