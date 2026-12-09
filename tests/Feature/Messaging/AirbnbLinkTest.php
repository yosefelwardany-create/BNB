<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Guests\Models\Guest;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\AirbnbLink;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * "Message guest" opens the guest's thread here; "Open on Airbnb" goes to
 * Airbnb's conversation when its id is known, else the reservation, else
 * the host's inbox for an inquiry with no booking, and says which.
 * Every name and code here is made up.
 */
class AirbnbLinkTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization();
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
    }

    public function test_the_link_prefers_the_conversation_then_the_reservation_then_the_inbox(): void
    {
        $this->assertSame(
            ['kind' => 'thread', 'url' => 'https://www.airbnb.com/hosting/inbox/folder/all/thread/1234567890', 'label' => 'Airbnb conversation'],
            AirbnbLink::make('1234567890', 'HMTEST1234'),
        );
        $this->assertSame('https://www.airbnb.com/hosting/reservations/details/HMTEST1234', AirbnbLink::make(null, 'HMTEST1234')['url']);
        $this->assertSame('reservation', AirbnbLink::make('not-a-number', 'HMTEST1234')['kind']);

        // An inquiry's own key is not a confirmation code.
        $this->assertSame(['kind' => 'inbox', 'url' => 'https://www.airbnb.com/hosting/inbox', 'label' => 'Airbnb inbox (no booking yet)'], AirbnbLink::make(null, 'inquiry:abc-123'));
    }

    public function test_a_guests_row_carries_their_latest_conversation_and_its_airbnb_link(): void
    {
        $guest = $this->guest('Rowan');
        $reservation = $this->reservation($guest, 'HMTEST1234');
        $older = $this->conversation($guest, ['source_channel' => 'airbnb'], now()->subDays(9));
        $latest = $this->conversation($guest, ['source_channel' => 'airbnb'], now()->subHour(), $reservation);

        $rows = $this->actingAsUser($this->createUser($this->organization), $this->organization)
            ->getJson('/api/v1/guests')
            ->assertOk()
            ->json('data');

        $row = collect($rows)->firstWhere('id', $guest->getKey());
        $this->assertSame($latest->getKey(), $row['conversation']['id']);
        $this->assertNotSame($older->getKey(), $row['conversation']['id']);
        $this->assertSame('reservation', $row['conversation']['airbnb_link']['kind']);
        $this->assertSame('https://www.airbnb.com/hosting/reservations/details/HMTEST1234', $row['conversation']['airbnb_link']['url']);
    }

    public function test_a_guest_who_wrote_somewhere_else_gets_no_airbnb_link_and_one_with_no_thread_gets_none(): void
    {
        $direct = $this->guest('Sam');
        $this->conversation($direct, ['source_channel' => 'booking.com'], now()->subHour());
        $quiet = $this->guest('Alex');

        $rows = collect($this->actingAsUser($this->createUser($this->organization), $this->organization)
            ->getJson('/api/v1/guests')
            ->assertOk()
            ->json('data'));

        $this->assertNull($rows->firstWhere('id', $direct->getKey())['conversation']['airbnb_link']);
        $this->assertNull($rows->firstWhere('id', $quiet->getKey())['conversation']);
    }

    public function test_the_inbox_list_gives_each_thread_its_airbnb_link(): void
    {
        $guest = $this->guest('Rowan');
        $reservation = $this->reservation($guest, 'HMTEST1234');
        $conversation = $this->conversation($guest, ['source_channel' => 'airbnb'], now()->subHour(), $reservation);

        $row = collect($this->actingAsUser($this->createUser($this->organization), $this->organization)
            ->getJson('/api/v1/conversations')
            ->assertOk()
            ->json('data'))
            ->firstWhere('id', $conversation->getKey());

        $this->assertSame('reservation', $row['airbnb_link']['kind']);
        $this->assertSame('https://www.airbnb.com/hosting/reservations/details/HMTEST1234', $row['airbnb_link']['url']);
    }

    public function test_someone_who_may_not_read_messages_is_not_given_the_thread(): void
    {
        $guest = $this->guest('Rowan');
        $this->conversation($guest, ['source_channel' => 'airbnb'], now()->subHour());

        // An accountant sees guests, not their messages.
        $user = $this->createUser($this->organization, [RoleRegistry::ACCOUNTANT]);

        $row = collect($this->actingAsUser($user, $this->organization)->getJson('/api/v1/guests')->assertOk()->json('data'))
            ->firstWhere('id', $guest->getKey());

        $this->assertArrayNotHasKey('conversation', $row);
    }

    public function test_the_link_is_kept_on_the_conversation_and_shown_with_it(): void
    {
        $guest = $this->guest('Rowan');
        $conversation = $this->conversation($guest, ['source_channel' => 'airbnb', AirbnbLink::META => ['kind' => 'thread', 'url' => 'https://www.airbnb.com/hosting/inbox/folder/all/thread/1234567890']], now()->subHour());

        $this->actingAsUser($this->createUser($this->organization), $this->organization)
            ->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.airbnb_link.kind', 'thread')
            ->assertJsonPath('data.airbnb_link.label', 'Airbnb conversation');
    }

    private function guest(string $name): Guest
    {
        $guest = Guest::query()->create(['organization_id' => $this->organization->getKey(), 'first_name' => $name, 'last_name' => 'Test']);
        $guest->forceFill(['lifetime_value_currency' => 'CAD'])->save();

        return $guest;
    }

    private function reservation(Guest $guest, string $code): Reservation
    {
        $listing = Listing::factory()->published()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey()]);

        return Reservation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $listing->getKey(),
            'guest_id' => $guest->getKey(),
            'source' => 'channex',
            'external_reservation_id' => 'c0ffee00-0000-4000-8000-0000000000d1',
            'external_confirmation_code' => $code,
            'confirmation_code' => 'T-'.Str::upper(Str::random(8)),
            'status' => 'confirmed',
            'check_in_date' => now()->addDays(10)->toDateString(),
            'check_out_date' => now()->addDays(13)->toDateString(),
            'nights' => 3,
            'adults' => 2,
            'currency' => 'CAD',
        ]);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function conversation(Guest $guest, array $metadata, \DateTimeInterface $lastMessageAt, ?Reservation $reservation = null): Conversation
    {
        $conversation = (new Conversation)->forceFill([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'guest_id' => $guest->getKey(),
            'reservation_id' => $reservation?->getKey(),
            'channel' => 'channex',
            'subject' => $guest->first_name,
            'status' => 'open',
            'metadata' => $metadata,
            'last_message_at' => $lastMessageAt,
        ]);
        $conversation->save();

        return $conversation;
    }
}
