<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The inbox's "Currently hosting" filter: only threads whose booking is
 * staying right now, on the property's own day, combinable with every other
 * filter and the search.
 */
class InboxCurrentlyHostingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Listing $listing;

    private User $staff;

    private ConversationService $conversations;

    /** Bookings are made in the future, one window apart, then moved into place. */
    private int $window = 60;

    protected function setUp(): void
    {
        parent::setUp();

        // 20:00 UTC on the 13th: still the 13th in Lisbon, already the 14th
        // on Kiritimati (UTC+14).
        CarbonImmutable::setTestNow('2026-12-13 20:00:00');

        $this->organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'Europe/Lisbon']);
        $this->listing = $this->listingIn('Europe/Lisbon');
        $this->staff = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->conversations = $this->app->make(ConversationService::class);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_only_threads_with_a_guest_staying_now_are_listed(): void
    {
        $staying = $this->thread('Staying', '2026-12-11', '2026-12-16');
        $checkedIn = $this->thread('Checked in', '2026-12-13', '2026-12-15', ReservationStatus::CheckedIn);
        $lastNight = $this->thread('Last night', '2026-12-10', '2026-12-14');

        $upcoming = $this->thread('Upcoming', '2026-12-14', '2026-12-17');
        $departedToday = $this->thread('Departed today', '2026-12-10', '2026-12-13');
        $past = $this->thread('Past', '2026-12-01', '2026-12-05');
        $checkedOutEarly = $this->thread('Checked out early', '2026-12-11', '2026-12-16', ReservationStatus::CheckedOut);
        $cancelled = $this->thread('Cancelled', '2026-12-11', '2026-12-16', ReservationStatus::Cancelled);
        $inquiry = $this->thread('Inquiry', '2026-12-11', '2026-12-16', ReservationStatus::Inquiry);
        $noBooking = $this->conversations->open([
            'participant_type' => 'guest',
            'property_id' => $this->listing->property_id,
            'subject' => 'A question before booking',
        ]);

        $all = $this->ids($this->asStaff()->getJson('/api/v1/conversations')->assertOk()->json('data'));
        $this->assertCount(10, $all);

        $hosting = $this->ids($this->asStaff()->getJson('/api/v1/conversations?hosting=1')->assertOk()->json('data'));

        $this->assertEqualsCanonicalizing([$staying, $checkedIn, $lastNight], $hosting);

        foreach ([$upcoming, $departedToday, $past, $checkedOutEarly, $cancelled, $inquiry, $noBooking->getKey()] as $excluded) {
            $this->assertNotContains($excluded, $hosting);
        }
    }

    public function test_today_is_the_property_s_own_day(): void
    {
        $kiritimati = $this->listingIn('Pacific/Kiritimati');

        // Arriving on the 14th: already there on Kiritimati, not yet in Lisbon.
        $arrivedThere = $this->thread('Kiritimati arrival', '2026-12-14', '2026-12-17', listing: $kiritimati);
        $notYetHere = $this->thread('Lisbon arrival', '2026-12-14', '2026-12-17');

        // Leaving on the 14th: gone on Kiritimati, still staying in Lisbon.
        $goneThere = $this->thread('Kiritimati departure', '2026-12-10', '2026-12-14', listing: $kiritimati);
        $stillHere = $this->thread('Lisbon departure', '2026-12-10', '2026-12-14');

        $hosting = $this->ids($this->asStaff()->getJson('/api/v1/conversations?hosting=1')->assertOk()->json('data'));

        $this->assertEqualsCanonicalizing([$arrivedThere, $stillHere], $hosting);
        $this->assertNotContains($notYetHere, $hosting);
        $this->assertNotContains($goneThere, $hosting);
    }

    public function test_it_combines_with_the_other_filters_and_the_search(): void
    {
        $other = $this->listingIn('Europe/Lisbon');

        $unreadHere = $this->thread('Delicia', '2026-12-11', '2026-12-16');
        $this->conversations->recordInbound(Conversation::query()->findOrFail($unreadHere), ['body' => 'Where are the towels?']);
        $readHere = $this->thread('Bhumika', '2026-12-12', '2026-12-15');
        $unreadElsewhere = $this->thread('Alan', '2026-12-12', '2026-12-15', listing: $other);
        $this->conversations->recordInbound(Conversation::query()->findOrFail($unreadElsewhere), ['body' => 'Hello?']);
        $unreadUpcoming = $this->thread('Carmen', '2026-12-20', '2026-12-22');
        $this->conversations->recordInbound(Conversation::query()->findOrFail($unreadUpcoming), ['body' => 'Can I arrive early?']);

        $this->assertEqualsCanonicalizing(
            [$unreadHere, $unreadElsewhere],
            $this->ids($this->asStaff()->getJson('/api/v1/conversations?hosting=1&filter=unread')->assertOk()->json('data')),
        );

        $this->assertEqualsCanonicalizing(
            [$unreadHere, $readHere],
            $this->ids($this->asStaff()->getJson('/api/v1/conversations?hosting=1&property_id='.$this->listing->property_id)->assertOk()->json('data')),
        );

        $this->assertSame(
            [$unreadElsewhere],
            $this->ids($this->asStaff()->getJson('/api/v1/conversations?hosting=1&search=alan')->assertOk()->json('data')),
        );

        // Off, or false, changes nothing.
        $this->assertCount(4, $this->asStaff()->getJson('/api/v1/conversations?hosting=0')->assertOk()->json('data'));
    }

    public function test_a_member_restricted_to_some_properties_sees_only_their_guests(): void
    {
        $other = $this->listingIn('Europe/Lisbon');
        $mine = $this->thread('Mine', '2026-12-11', '2026-12-16');
        $this->thread('Not mine', '2026-12-11', '2026-12-16', listing: $other);

        $restricted = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $membership = $this->membershipOf($restricted, $this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($this->listing->property_id);

        $this->assertSame(
            [$mine],
            $this->ids($this->actingAsUser($restricted, $this->organization)->getJson('/api/v1/conversations?hosting=1')->assertOk()->json('data')),
        );
    }

    private function asStaff(): static
    {
        return $this->actingAsUser($this->staff, $this->organization);
    }

    private function listingIn(string $timezone): Listing
    {
        $property = Property::factory()->active()->inTimezone($timezone)->create([
            'organization_id' => $this->organization->getKey(),
            'base_rate' => 10000,
            'max_occupancy' => 4,
        ]);

        return Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => $property->currency,
            'minimum_nights' => 1,
        ]);
    }

    /**
     * A guest thread on a booking with these dates and status. Booked through
     * the real service in a free future window, then moved to the dates under
     * test without events, so availability rules about the past do not apply.
     */
    private function thread(
        string $name,
        string $checkIn,
        string $checkOut,
        ReservationStatus $status = ReservationStatus::Confirmed,
        ?Listing $listing = null,
    ): string {
        $start = CarbonImmutable::now()->startOfDay()->addDays($this->window);
        $this->window += 10;

        $reservation = $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing ?? $this->listing,
            checkIn: $start,
            checkOut: $start->addDays(2),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: [
                'first_name' => $name,
                'last_name' => 'Guest',
                'email' => strtolower(str_replace(' ', '.', $name)).'@example.test',
            ],
            bookedAt: CarbonImmutable::now(),
        ));

        Reservation::query()->whereKey($reservation->getKey())->toBase()->update([
            'check_in_date' => $checkIn,
            'check_out_date' => $checkOut,
            'nights' => (int) CarbonImmutable::parse($checkIn)->diffInDays(CarbonImmutable::parse($checkOut)),
            'status' => $status->value,
        ]);

        return $this->conversations->forReservation($reservation->fresh())->getKey();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    private function ids(array $rows): array
    {
        return array_column($rows, 'id');
    }
}
