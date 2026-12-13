<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Agents\Support\HeldDraft;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Reviews\Models\Review;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The dashboard's status cards: arrivals and departures, held drafts,
 * learning proposals, reviews, channel sync problems, occupancy and pricing
 * suggestions, in one short-cached answer that shows each person only the
 * cards their permissions allow and only the properties they may see.
 */
class DashboardSummaryTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private Property $property;

    private Listing $listing;

    private int $booked = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2030-03-10 09:00:00', 'UTC'));

        $this->organization = $this->createOrganization(['timezone' => 'UTC', 'base_currency' => 'EUR']);
        $this->admin = $this->createUser($this->organization);
        $this->actingAsUser($this->admin, $this->organization);

        [$this->property, $this->listing] = $this->propertyWithListing('Harbour House');
    }

    public function test_arrivals_and_departures_today_and_tomorrow_and_who_is_staying_tonight(): void
    {
        $this->book(0, 3);                                  // arrives today
        $this->book(1, 4);                                  // arrives tomorrow
        $this->book(1, 2);                                  // arrives tomorrow
        $this->book(-3, 0);                                 // leaves today
        $this->book(-2, 1);                                 // in house, leaves tomorrow
        $this->book(5, 8);                                  // later: not counted
        $this->book(0, 2, ReservationStatus::Cancelled);    // cancelled: not counted

        $this->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('data.today', '2030-03-10')
            ->assertJsonPath('data.tomorrow', '2030-03-11')
            ->assertJsonPath('data.stays', [
                'arrivals_today' => 1,
                'arrivals_tomorrow' => 2,
                'departures_today' => 1,
                'departures_tomorrow' => 1,
                'in_house' => 2,
            ]);
    }

    public function test_today_is_the_account_s_day_not_the_server_s(): void
    {
        // Auckland is thirteen hours ahead in March: at 09:00 UTC it is still
        // the 10th there, at 13:00 UTC already the 11th.
        $this->organization->update(['timezone' => 'Pacific/Auckland']);

        $this->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('data.today', '2030-03-10')
            ->assertJsonPath('data.timezone', 'Pacific/Auckland');

        Cache::flush();
        $this->travelTo(CarbonImmutable::parse('2030-03-10 13:00:00', 'UTC'));

        $this->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.today', '2030-03-11');
    }

    public function test_held_drafts_still_waiting_are_counted_once_per_thread(): void
    {
        $waiting = $this->thread(['needs_human_at' => now()->subHour()]);
        $this->heldNote($waiting);
        $this->heldNote($waiting);

        // Sent already, discarded, or the thread was answered: not waiting.
        $sent = $this->thread(['needs_human_at' => now()->subHour()]);
        $this->heldNote($sent, HeldDraft::SENT);
        $this->heldNote($this->thread(['needs_human_at' => now()->subHour()]), HeldDraft::DISCARDED);
        $this->heldNote($this->thread(['needs_human_at' => null]));

        // Handed over without a draft: needs staff, but no draft to send.
        $this->thread(['needs_human_at' => now()->subHour()]);

        $this->getJson('/api/v1/dashboard/summary')->assertOk()->assertJsonPath('data.held_drafts.waiting', 1);
    }

    public function test_learning_proposals_waiting_name_the_properties_with_the_most_first(): void
    {
        [$grey] = $this->propertyWithListing('Grey House');
        $this->proposal($grey);
        $this->proposal($grey);
        $this->proposal($this->property);
        $this->proposal($this->property, ['status' => AgentLearningProposal::STATUS_APPROVED]);
        $this->proposal($this->property, ['expires_at' => now()->subDay()]);

        $this->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('data.learning.waiting', 3)
            ->assertJsonPath('data.learning.may_decide', true)
            ->assertJsonPath('data.learning.properties.0', ['id' => $grey->getKey(), 'name' => 'Grey House', 'waiting' => 2])
            ->assertJsonPath('data.learning.properties.1.name', 'Harbour House');
    }

    public function test_reviews_waiting_for_a_reply(): void
    {
        $this->review();
        $this->review();
        $this->review(['response' => 'Thank you!']);
        $this->review(['status' => 'hidden']);
        $this->review(['direction' => 'host_to_guest']);

        $this->getJson('/api/v1/dashboard/summary')->assertOk()->assertJsonPath('data.reviews.awaiting_response', 2);
    }

    public function test_channel_sync_problems(): void
    {
        $account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'airbnb',
            'name' => 'Main',
            'status' => ChannelAccount::STATUS_ERROR,
        ]);
        $failing = $this->mapping($account, $this->listing, 'ext-1');
        $failing->forceFill(['consecutive_failures' => 4, 'last_error' => 'Refused'])->save();

        [, $other] = $this->propertyWithListing('Grey House');
        $behind = $this->mapping($account, $other, 'ext-2');
        $behind->forceFill(['availability_dirty' => true])->save();

        $this->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('data.channels', [
                'connections' => 1,
                'accounts_in_error' => 1,
                'listings_failing' => 1,
                'listings_behind' => 1,
            ]);
    }

    public function test_occupancy_on_the_books_for_the_next_seven_and_thirty_nights(): void
    {
        $this->book(0, 7);   // every one of the next seven nights
        $this->book(10, 13); // three more inside thirty

        $response = $this->getJson('/api/v1/dashboard/summary')->assertOk();

        $this->assertSame(7, $response->json('data.occupancy.next_7.nights_sold'));
        $this->assertSame(7, $response->json('data.occupancy.next_7.nights_available'));
        $this->assertEqualsWithDelta(100.0, $response->json('data.occupancy.next_7.occupancy_rate'), 0.01);
        $this->assertSame(10, $response->json('data.occupancy.next_30.nights_sold'));
        $this->assertSame(30, $response->json('data.occupancy.next_30.nights_available'));
        $this->assertEqualsWithDelta(33.3, $response->json('data.occupancy.next_30.occupancy_rate'), 0.01);
    }

    public function test_pricing_suggestions_wait_only_where_a_property_is_on_suggest_only(): void
    {
        [$grey] = $this->propertyWithListing('Grey House');
        [$blue] = $this->propertyWithListing('Blue Loft');
        $this->pricing($this->property, PropertyPricing::MODE_SUGGEST);
        $this->pricing($grey, PropertyPricing::MODE_OFF);
        $this->pricing($blue, PropertyPricing::MODE_AUTOMATIC);

        $this->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('data.pricing.suggest_only', 1)
            ->assertJsonPath('data.pricing.properties', [['id' => $this->property->getKey(), 'name' => 'Harbour House']]);
    }

    public function test_an_empty_account_reads_as_zeros_not_as_missing(): void
    {
        $response = $this->getJson('/api/v1/dashboard/summary')->assertOk();

        $response->assertJsonPath('data.stays.arrivals_today', 0)
            ->assertJsonPath('data.held_drafts.waiting', 0)
            ->assertJsonPath('data.learning.waiting', 0)
            ->assertJsonPath('data.learning.properties', [])
            ->assertJsonPath('data.reviews.awaiting_response', 0)
            ->assertJsonPath('data.channels.listings_failing', 0)
            ->assertJsonPath('data.pricing.suggest_only', 0);
    }

    public function test_a_card_the_person_may_not_see_is_absent_rather_than_zero(): void
    {
        $this->book(0, 2);
        // A maintenance technician: the properties, nothing else on here. (The
        // cleaner role used to be this example; since round 9 a cleaner sees
        // no card at all, which CleanerAccessTest covers.)
        $technician = $this->createUser($this->organization, [RoleRegistry::MAINTENANCE]);
        $this->actingAsUser($technician, $this->organization);

        $data = $this->getJson('/api/v1/dashboard/summary')->assertOk()->json('data');

        // They see the properties (and so what their agents propose to learn),
        // and none of the bookings, threads, reviews, channels or money.
        foreach (['stays', 'held_drafts', 'reviews', 'channels', 'occupancy', 'pricing'] as $card) {
            $this->assertNull($data[$card], "A maintenance technician should not see the {$card} card.");
        }
        $this->assertFalse($data['learning']['may_decide']);
    }

    public function test_a_member_limited_to_some_properties_counts_only_those(): void
    {
        [$grey, $greyListing] = $this->propertyWithListing('Grey House');
        $this->book(0, 2);
        $this->book(0, 2, ReservationStatus::Confirmed, $greyListing);
        $this->proposal($this->property);
        $this->proposal($grey);
        $this->review();
        $this->review(['property_id' => $grey->getKey()]);
        $this->heldNote($this->thread(['needs_human_at' => now()->subHour()]));
        $this->pricing($this->property, PropertyPricing::MODE_SUGGEST);

        $limited = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($grey->getKey());
        $this->actingAsUser($limited, $this->organization);

        $this->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('data.stays.arrivals_today', 1)
            ->assertJsonPath('data.learning.waiting', 1)
            ->assertJsonPath('data.learning.properties.0.name', 'Grey House')
            ->assertJsonPath('data.reviews.awaiting_response', 1)
            ->assertJsonPath('data.held_drafts.waiting', 0)
            ->assertJsonPath('data.pricing.suggest_only', 0)
            // Connections belong to the account, not to a property.
            ->assertJsonPath('data.channels.connections', 0);
    }

    public function test_the_answer_is_kept_briefly_and_the_counts_take_a_bounded_number_of_queries(): void
    {
        foreach (range(1, 6) as $i) {
            [$property, $listing] = $this->propertyWithListing("House {$i}");
            $this->book(0, 2, ReservationStatus::Confirmed, $listing);
            $this->proposal($property);
            $this->review(['property_id' => $property->getKey()]);
        }

        DB::enableQueryLog();
        $this->getJson('/api/v1/dashboard/summary')->assertOk()->assertJsonPath('data.stays.arrivals_today', 6);
        $first = count(DB::getQueryLog());
        DB::flushQueryLog();

        // More properties do not mean more queries: one statement per card.
        [$property, $listing] = $this->propertyWithListing('House 7');
        $this->book(0, 2, ReservationStatus::Confirmed, $listing);
        Cache::flush();
        DB::flushQueryLog();
        $this->getJson('/api/v1/dashboard/summary')->assertOk()->assertJsonPath('data.stays.arrivals_today', 7);
        $this->assertSame($first, count(DB::getQueryLog()));

        // And within the minute it is not counted again.
        $this->book(0, 2, ReservationStatus::Confirmed, $listing);
        DB::flushQueryLog();
        $this->getJson('/api/v1/dashboard/summary')->assertOk()->assertJsonPath('data.stays.arrivals_today', 7);
        $this->assertLessThan(15, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    /**
     * @return array{0: Property, 1: Listing}
     */
    private function propertyWithListing(string $name): array
    {
        $property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => $name,
            'currency' => 'EUR',
            'activated_at' => now()->subYear(),
        ]);

        $listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'EUR',
            'minimum_nights' => 1,
        ]);

        return [$property, $listing];
    }

    private function book(int $inDays, int $outDays, ReservationStatus $status = ReservationStatus::Confirmed, ?Listing $listing = null): Reservation
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();

        // Booked well ahead, each on days of its own, so the availability
        // rules (no arrival in the past, no clash) are satisfied; then moved
        // to the days the test is about, nights and all.
        $ahead = 400 + 40 * $this->booked++;

        $reservation = $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing ?? $this->listing,
            checkIn: $today->addDays($ahead),
            checkOut: $today->addDays($ahead + ($outDays - $inDays)),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: [
                'first_name' => 'Robin',
                'last_name' => 'Example',
                'email' => 'guest-'.Str::lower(Str::random(8)).'@example.test',
            ],
            bookedAt: $today,
        ));

        $shift = $inDays - $ahead;

        DB::table('reservations')->where('id', $reservation->getKey())->update([
            'check_in_date' => $today->addDays($inDays)->toDateString(),
            'check_out_date' => $today->addDays($outDays)->toDateString(),
            'status' => $status->value,
        ]);
        DB::table('reservation_nights')->where('reservation_id', $reservation->getKey())
            ->update(['stay_date' => DB::raw("stay_date + ({$shift} * interval '1 day')")]);

        return $reservation->fresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function thread(array $attributes): Conversation
    {
        $conversation = Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'participant_type' => 'guest',
            'channel' => 'channex',
            'status' => 'open',
            'subject' => 'A guest',
        ]);
        $conversation->forceFill($attributes)->save();

        return $conversation;
    }

    private function heldNote(Conversation $conversation, ?string $state = null): Message
    {
        return Message::query()->create([
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $conversation->getKey(),
            'direction' => Message::OUTBOUND,
            'author_type' => 'system',
            'is_internal_note' => true,
            'channel' => 'internal',
            'transport' => 'internal',
            'body' => HeldDraft::PREFIX."Not sure.\n\nDraft:\nHello, the code is on its way.",
            'metadata' => ['held_draft' => array_filter([
                'reply' => 'Hello, the code is on its way.',
                'reason' => 'Not sure.',
                'state' => $state,
            ])],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function proposal(Property $property, array $attributes = []): AgentLearningProposal
    {
        $proposal = new AgentLearningProposal;
        $proposal->forceFill(array_merge([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'kind' => AgentLearningProposal::KIND_NEW_ENTRY,
            'topic' => 'Parking',
            'topic_key' => 'parking-'.Str::random(6),
            'proposed_content' => 'Parking is in the courtyard.',
            'summary' => 'Guests asked where to park.',
            'source_conversation_ids' => [],
            'origin' => 'heuristic',
            'fingerprint' => Str::random(40),
            'status' => AgentLearningProposal::STATUS_PROPOSED,
            'expires_at' => now()->addDays(10),
        ], $attributes))->save();

        return $proposal;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function review(array $attributes = []): Review
    {
        $review = new Review;
        $review->forceFill(array_merge([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'direction' => 'guest_to_host',
            'source' => 'direct',
            'rating' => 5,
            'rating_scale' => 5,
            'rating_percent' => 100,
            'public_comment' => 'Lovely stay.',
            'status' => 'published',
            'submitted_at' => now()->subDay(),
        ], $attributes))->save();

        return $review;
    }

    private function mapping(ChannelAccount $account, Listing $listing, string $external): ChannelListing
    {
        return ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $account->getKey(),
            'listing_id' => $listing->getKey(),
            'property_id' => $listing->property_id,
            'external_listing_id' => $external,
        ]);
    }

    private function pricing(Property $property, string $mode): void
    {
        PropertyPricing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'mode' => $mode,
            'currency' => 'EUR',
        ]);
    }
}
