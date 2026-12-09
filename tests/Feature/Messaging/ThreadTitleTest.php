<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Guests\Models\Guest;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A thread is called by the guest's name. The "Booking HB-…" subject the
 * platform gives a thread opened from a booking never hides it, and the
 * internal code is shown only when no name exists anywhere, as
 * "Guest · HB-…". Every name and code here is made up.
 */
class ThreadTitleTest extends TestCase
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

    public function test_a_thread_opened_from_a_booking_is_called_by_the_guests_name(): void
    {
        $guest = $this->guest('Rowan', 'Test');
        $conversation = $this->conversation($guest, $this->reservation($guest, 'HB-000036'), 'Booking HB-000036');

        $this->assertSame('Rowan Test', $conversation->displayTitle());

        $row = collect($this->actingAsUser($this->createUser($this->organization), $this->organization)
            ->getJson('/api/v1/conversations')
            ->assertOk()
            ->json('data'))->firstWhere('id', $conversation->getKey());

        $this->assertSame('Rowan Test', $row['title']);
    }

    public function test_with_no_name_anywhere_the_code_is_shown_after_the_word_guest(): void
    {
        $guest = $this->guest('Guest');
        $conversation = $this->conversation($guest, $this->reservation($guest, 'HB-000037'), 'Booking HB-000037');

        $this->assertSame('Guest · HB-000037', $conversation->displayTitle());
        $this->assertSame('Guest', $this->conversation($guest, null, null)->displayTitle());
    }

    public function test_a_bare_guest_subject_gives_way_to_the_name(): void
    {
        $guest = $this->guest('Sam', 'Test');

        $this->assertSame('Sam Test', $this->conversation($guest, null, 'Guest')->displayTitle());
    }

    public function test_a_subject_somebody_gave_the_thread_still_wins(): void
    {
        $guest = $this->guest('Sam', 'Test');

        $this->assertSame('Arrival on Friday', $this->conversation($guest, null, 'Arrival on Friday')->displayTitle());
    }

    public function test_the_backfill_names_a_guest_known_only_as_guest_from_their_chat(): void
    {
        $fromTitle = $this->guest('Guest');
        $titled = $this->conversation($fromTitle, $this->reservation($fromTitle, 'HB-000040'), 'Alexis');

        $fromMessage = $this->guest('Guest');
        $written = $this->conversation($fromMessage, $this->reservation($fromMessage, 'HB-000041'), 'Booking HB-000041');
        $this->inbound($written, 'Jordan');

        $nameless = $this->guest('Guest');
        $this->conversation($nameless, $this->reservation($nameless, 'HB-000042'), 'Booking HB-000042');

        $named = $this->guest('Riley', 'Test');
        $this->conversation($named, null, 'Someone Else');

        $this->artisan('messages:fix-guest-names', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame('Guest', $fromTitle->fresh()->display_name);

        $this->artisan('messages:fix-guest-names')
            ->expectsOutputToContain('Named 2 guests known only as "Guest"; 1 have no name anywhere')
            ->assertSuccessful();

        $this->assertSame('Alexis', $fromTitle->fresh()->display_name);
        $this->assertSame('Jordan', $fromMessage->fresh()->first_name);
        $this->assertSame('Guest', $nameless->fresh()->display_name);
        $this->assertSame('Riley Test', $named->fresh()->display_name, 'a real name is never replaced');
        $this->assertSame('Alexis', $titled->fresh()->displayTitle());

        // Running it again changes nothing.
        $this->artisan('messages:fix-guest-names')
            ->expectsOutputToContain('Named 0 guests')
            ->assertSuccessful();
    }

    private function guest(string $first, ?string $last = null): Guest
    {
        $guest = Guest::query()->create(['organization_id' => $this->organization->getKey(), 'first_name' => $first, 'last_name' => $last]);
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
            'external_reservation_id' => (string) Str::uuid(),
            'confirmation_code' => $code,
            'status' => 'confirmed',
            'check_in_date' => now()->addDays(10)->toDateString(),
            'check_out_date' => now()->addDays(13)->toDateString(),
            'nights' => 3,
            'adults' => 2,
            'currency' => 'CAD',
        ]);
    }

    private function conversation(Guest $guest, ?Reservation $reservation, ?string $subject): Conversation
    {
        $conversation = (new Conversation)->forceFill([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'guest_id' => $guest->getKey(),
            'reservation_id' => $reservation?->getKey(),
            'participant_type' => 'guest',
            'channel' => 'channex',
            'subject' => $subject,
            'status' => 'open',
            'last_message_at' => now(),
        ]);
        $conversation->save();

        return $conversation;
    }

    private function inbound(Conversation $conversation, string $author): void
    {
        (new Message)->forceFill([
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $conversation->getKey(),
            'direction' => Message::INBOUND,
            'transport' => 'channel',
            'channel' => 'channex',
            'body' => 'Is the room free next week?',
            'author_type' => 'guest',
            'author_name' => $author,
            'status' => 'received',
        ])->save();
    }
}
