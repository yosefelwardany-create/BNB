<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\AlternativeListings;
use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\CancellationStanding;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The tools beside an inbox thread: the stay it is about, the listing's
 * Airbnb booking link, and other listings to suggest when the one asked
 * about is taken. None of them sends anything to a guest.
 *
 * Every name, code and link here is made up.
 */
class InboxStayToolsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private Listing $listing;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization();
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        [$this->property, $this->listing] = $this->home('Harbour House', occupancy: 4);
    }

    // ------------------------------------------------------------------
    // The stay
    // ------------------------------------------------------------------

    public function test_the_stay_shows_the_booking_on_the_propertys_clock(): void
    {
        $reservation = $this->reservation($this->listing, 'confirmed', 30, 34, [
            'source' => 'channex',
            'external_confirmation_code' => 'HMTEST1234',
            'source_metadata' => ['booking_channel' => 'Airbnb'],
            'booked_at' => CarbonImmutable::parse('2026-11-02 09:30', 'UTC'),
        ]);
        $conversation = $this->conversation($reservation);

        $data = $this->as($this->admin)->getJson($this->url($conversation, 'stay'))->assertOk()->json('data');

        $this->assertSame($this->listing->getKey(), $data['listing']['id']);
        $this->assertSame('Europe/Lisbon', $data['reservation']['timezone']);
        $this->assertSame('16:00', $data['reservation']['check_in']['time']);
        $this->assertSame('10:00', $data['reservation']['check_out']['time']);
        $this->assertSame($this->day(30), $data['reservation']['check_in']['date']);
        $this->assertSame(4, $data['reservation']['nights']);
        $this->assertSame(2, $data['reservation']['guests']['adults']);
        $this->assertSame('HMTEST1234', $data['reservation']['confirmation_code']);
        $this->assertSame('Airbnb confirmation code', $data['reservation']['reference_label']);
        $this->assertSame('Airbnb', $data['reservation']['channel_label']);
        $this->assertSame('2026-11-02T09:30:00+00:00', $data['reservation']['booked_at']);
        // The channel sent no policy, and none is made up.
        $this->assertSame('unknown', $data['cancellation']['status']);
        $this->assertSame(CancellationStanding::NOT_PROVIDED, $data['cancellation']['message']);
        $this->assertSame(['check_in' => $this->day(30), 'check_out' => $this->day(34), 'nights' => 4, 'guests' => 2, 'adults' => 2], $data['stay']);
        // A confirmed booking is not "asked about".
        $this->assertFalse($data['requested']['checked']);
    }

    public function test_an_inquiry_for_dates_already_taken_is_flagged_and_one_for_free_dates_is_not(): void
    {
        $this->reservation($this->listing, 'confirmed', 20, 25);
        $taken = $this->conversation($this->reservation($this->listing, 'inquiry', 22, 24));
        $free = $this->conversation($this->reservation($this->listing, 'inquiry', 40, 43));

        $this->as($this->admin)->getJson($this->url($taken, 'stay'))
            ->assertOk()
            ->assertJsonPath('data.requested.checked', true)
            ->assertJsonPath('data.requested.available', false)
            ->assertJsonPath('data.cancellation.status', 'not_applicable');

        $this->as($this->admin)->getJson($this->url($free, 'stay'))
            ->assertOk()
            ->assertJsonPath('data.requested.checked', true)
            ->assertJsonPath('data.requested.available', true);
    }

    public function test_someone_who_cannot_read_the_thread_gets_nothing(): void
    {
        $conversation = $this->conversation($this->reservation($this->listing, 'confirmed', 30, 34));
        $accountant = $this->createUser($this->organization, [RoleRegistry::ACCOUNTANT]);

        $this->as($accountant)->getJson($this->url($conversation, 'stay'))->assertForbidden();
        $this->as($accountant)->getJson($this->url($conversation, 'alternatives'))->assertForbidden();
    }

    // ------------------------------------------------------------------
    // The Airbnb booking link
    // ------------------------------------------------------------------

    public function test_the_link_is_worked_out_from_the_airbnb_listing_the_connection_knows(): void
    {
        $this->airbnbMapping($this->listing, '12345678');
        $conversation = $this->conversation($this->reservation($this->listing, 'inquiry', 30, 33));

        $link = $this->as($this->admin)->getJson($this->url($conversation, 'stay'))->assertOk()->json('data.booking_link');

        $this->assertSame('https://www.airbnb.com/rooms/12345678', $link['url']);
        $this->assertSame('derived', $link['source']);
        $this->assertSame('channel', $link['derived_from']);
        $this->assertSame(
            sprintf('https://www.airbnb.com/rooms/12345678?check_in=%s&check_out=%s&adults=2', $this->day(30), $this->day(33)),
            $link['with_dates_url'],
        );
        $this->assertTrue($link['can_edit']);

        // A reservations agent can copy it, not change it.
        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $this->as($agent)->getJson($this->url($conversation, 'stay'))->assertOk()->assertJsonPath('data.booking_link.can_edit', false);
    }

    public function test_two_airbnb_listings_on_one_mapping_give_no_derived_link(): void
    {
        $this->airbnbMapping($this->listing, '12345678', extra: '87654321');

        $this->as($this->admin)->getJson('/api/v1/properties/'.$this->property->getKey().'/airbnb-links')
            ->assertOk()
            ->assertJsonPath('data.0.url', null)
            ->assertJsonPath('data.0.source', null);
    }

    public function test_a_saved_link_is_validated_wins_and_can_be_removed(): void
    {
        $this->airbnbMapping($this->listing, '12345678');
        $endpoint = '/api/v1/listings/'.$this->listing->getKey().'/airbnb-link';

        $this->as($this->admin)->patchJson($endpoint, ['airbnb_booking_url' => 'http://www.airbnb.com/rooms/99999999'])
            ->assertUnprocessable()->assertJsonValidationErrors('airbnb_booking_url');
        $this->as($this->admin)->patchJson($endpoint, ['airbnb_booking_url' => 'https://www.airbnb.com.example.net/rooms/1'])
            ->assertUnprocessable()->assertJsonValidationErrors('airbnb_booking_url');

        $this->as($this->admin)->patchJson($endpoint, ['airbnb_booking_url' => ' https://abnb.me/TestLink1 '])
            ->assertOk()
            ->assertJsonPath('data.url', 'https://abnb.me/TestLink1')
            ->assertJsonPath('data.source', 'custom');
        $this->assertSame('https://abnb.me/TestLink1', $this->listing->fresh()->getAttribute('airbnb_booking_url'));

        $this->as($this->admin)->getJson('/api/v1/properties/'.$this->property->getKey().'/airbnb-links')
            ->assertOk()
            ->assertJsonPath('data.0.url', 'https://abnb.me/TestLink1')
            ->assertJsonPath('data.0.derived_url', 'https://www.airbnb.com/rooms/12345678')
            ->assertJsonPath('data.0.can_edit', true);

        $this->as($this->admin)->patchJson($endpoint, ['airbnb_booking_url' => null])
            ->assertOk()
            ->assertJsonPath('data.source', 'derived');
        $this->assertNull($this->listing->fresh()->getAttribute('airbnb_booking_url'));
    }

    public function test_changing_a_link_takes_properties_update_and_the_property_in_reach(): void
    {
        $endpoint = '/api/v1/listings/'.$this->listing->getKey().'/airbnb-link';
        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);

        $this->as($agent)->getJson('/api/v1/properties/'.$this->property->getKey().'/airbnb-links')
            ->assertOk()->assertJsonPath('data.0.can_edit', false);
        $this->as($agent)->patchJson($endpoint, ['airbnb_booking_url' => 'https://www.airbnb.com/rooms/12345678'])->assertForbidden();

        [$other] = $this->home('Other House');
        $manager = $this->restricted([RoleRegistry::PROPERTY_MANAGER], $other);

        $this->as($manager)->patchJson($endpoint, ['airbnb_booking_url' => 'https://www.airbnb.com/rooms/12345678'])->assertForbidden();
        $this->as($manager)->getJson('/api/v1/properties/'.$this->property->getKey().'/airbnb-links')->assertForbidden();
        $this->assertNull($this->listing->fresh()->getAttribute('airbnb_booking_url'));
    }

    // ------------------------------------------------------------------
    // Another listing to suggest
    // ------------------------------------------------------------------

    public function test_other_listings_free_for_the_dates_that_hold_the_party_are_suggested_priced(): void
    {
        // The one asked about is taken.
        $this->reservation($this->listing, 'confirmed', 20, 25);
        $conversation = $this->conversation($this->reservation($this->listing, 'inquiry', 21, 24, ['adults' => 3]));

        [, $free] = $this->home('Garden Loft', occupancy: 4, rate: 15000);
        [, $small] = $this->home('Tiny Studio', occupancy: 2);
        [, $longStays] = $this->home('Long Stay Flat', occupancy: 6, minimumNights: 7);
        [, $booked] = $this->home('Busy Cottage', occupancy: 6);
        $this->reservation($booked, 'confirmed', 22, 23);
        [$draftProperty] = $this->home('Unlisted Villa', occupancy: 8);
        Listing::query()->where('property_id', $draftProperty->getKey())->update(['status' => 'draft']);
        $this->airbnbMapping($free, '12345678');

        $data = $this->as($this->admin)->getJson($this->url($conversation, 'alternatives'))->assertOk()->json('data');

        $this->assertSame($this->day(21), $data['check_in']);
        $this->assertSame(3, $data['guests']);
        $this->assertFalse($data['requested']['available']);
        $this->assertSame([$free->getKey()], array_column(array_column($data['alternatives'], 'listing'), 'id'));

        $found = $data['alternatives'][0];
        $this->assertSame(3, $found['nights']);
        $this->assertSame(15000, $found['nightly']['amount']);
        $this->assertSame('EUR', $found['total']['currency']);
        $this->assertSame(3 * 15000 + 4000, $found['total']['amount']);
        $this->assertSame(
            sprintf('https://www.airbnb.com/rooms/12345678?check_in=%s&check_out=%s&adults=3', $this->day(21), $this->day(24)),
            $found['booking_link']['with_dates_url'],
        );
        $this->assertStringContainsString('isn’t available for your dates', $found['suggestion']['text']);
        $this->assertStringContainsString('Garden Loft is available', $found['suggestion']['text']);
        $this->assertStringContainsString('EUR 490', $found['suggestion']['text']);
        $this->assertStringNotContainsString('EUR', $found['suggestion']['text_without_price']);
        $this->assertStringContainsString($found['booking_link']['with_dates_url'], $found['suggestion']['text']);

        $this->assertNotContains($small->getKey(), array_column(array_column($data['alternatives'], 'listing'), 'id'));
        $this->assertNotContains($longStays->getKey(), array_column(array_column($data['alternatives'], 'listing'), 'id'));

        // Suggesting is not sending.
        $this->assertSame(0, Message::query()->count());
    }

    public function test_the_price_floor_holds_for_a_suggested_listing(): void
    {
        $conversation = $this->conversation($this->reservation($this->listing, 'inquiry', 21, 24));
        [$property, $listing] = $this->home('Floor Flat', occupancy: 4, rate: 15000);
        $settings = PropertyPricing::for($property);
        $settings->forceFill(['mode' => PropertyPricing::MODE_OFF, 'currency' => 'EUR', 'minimum_nightly_rate' => 30000])->save();

        $found = collect($this->as($this->admin)->getJson($this->url($conversation, 'alternatives'))->assertOk()->json('data.alternatives'))
            ->firstWhere('listing.id', $listing->getKey());

        $this->assertSame(30000, $found['nightly']['amount']);
        $this->assertSame(3 * 30000 + 4000, $found['total']['amount']);
    }

    public function test_the_dates_and_party_can_be_changed_and_are_checked(): void
    {
        $conversation = $this->conversation(null);
        [, $other] = $this->home('Garden Loft', occupancy: 4);

        // A thread with no booking has no dates to start from.
        $this->as($this->admin)->getJson($this->url($conversation, 'alternatives'))
            ->assertUnprocessable()->assertJsonValidationErrors('check_in');
        $this->as($this->admin)->getJson($this->url($conversation, 'alternatives').'?check_in='.$this->day(10).'&check_out='.$this->day(10))
            ->assertUnprocessable()->assertJsonValidationErrors('check_out');
        $this->as($this->admin)->getJson($this->url($conversation, 'alternatives').'?check_in='.$this->day(10).'&check_out='.$this->day(200))
            ->assertUnprocessable()->assertJsonValidationErrors('check_out');

        $data = $this->as($this->admin)
            ->getJson($this->url($conversation, 'alternatives').'?check_in='.$this->day(10).'&check_out='.$this->day(12).'&guests=4')
            ->assertOk()->json('data');

        $this->assertSame(4, $data['guests']);
        $this->assertSame(2, $data['nights']);
        // With no booking, the listing asked about is the property's only one.
        $this->assertSame($this->listing->getKey(), $data['requested']['listing_id']);
        $this->assertTrue($data['requested']['available']);
        $this->assertSame([$other->getKey()], array_column(array_column($data['alternatives'], 'listing'), 'id'));
        $this->assertStringStartsWith('Here is another option for your dates', $data['alternatives'][0]['suggestion']['text']);
    }

    public function test_a_member_kept_to_some_properties_is_offered_only_those(): void
    {
        [$mine, $myListing] = $this->home('My House', occupancy: 4);
        [, $notMine] = $this->home('Not My House', occupancy: 4);
        $agent = $this->restricted([RoleRegistry::RESERVATIONS_AGENT], $mine);
        $agent->membershipFor($this->organization)->properties()->attach($this->property->getKey());
        $conversation = $this->conversation($this->reservation($this->listing, 'inquiry', 21, 24));

        $ids = array_column(array_column($this->as($agent)->getJson($this->url($conversation, 'alternatives'))->assertOk()->json('data.alternatives'), 'listing'), 'id');

        $this->assertSame([$myListing->getKey()], $ids);
        $this->assertNotContains($notMine->getKey(), $ids);

        // And a thread at a property outside their reach is not theirs.
        [$elsewhere, $elsewhereListing] = $this->home('Elsewhere');
        $foreign = $this->conversation($this->reservation($elsewhereListing, 'inquiry', 21, 24));
        $this->as($agent)->getJson($this->url($foreign, 'alternatives'))->assertForbidden();
        $this->as($agent)->getJson($this->url($foreign, 'stay'))->assertForbidden();
        $this->assertNotNull($elsewhere);
    }

    public function test_the_search_reads_a_bounded_number_of_queries_however_many_listings_there_are(): void
    {
        $conversation = $this->conversation($this->reservation($this->listing, 'inquiry', 21, 24));

        foreach (range(1, 8) as $i) {
            $this->home('Loft '.$i, occupancy: 4);
        }
        $few = $this->queriesFor($conversation);

        foreach (range(9, 30) as $i) {
            $this->home('Loft '.$i, occupancy: 4);
        }
        $many = $this->queriesFor($conversation);

        $this->assertSame(AlternativeListings::MAX_RESULTS, $many['results']);
        // The engines run on a capped set: more listings, no more queries.
        $this->assertLessThanOrEqual($few['queries'] + 2, $many['queries']);
    }

    // ------------------------------------------------------------------

    /**
     * @return array{queries: int, results: int}
     */
    private function queriesFor(Conversation $conversation): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $results = count($this->as($this->admin)->getJson($this->url($conversation, 'alternatives'))->assertOk()->json('data.alternatives'));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return ['queries' => $queries, 'results' => $results];
    }

    /**
     * An active property with one published listing, in Lisbon.
     *
     * @return array{0: Property, 1: Listing}
     */
    private function home(string $name, int $occupancy = 2, int $rate = 12000, int $minimumNights = 1): array
    {
        $property = Property::factory()->active()->inTimezone('Europe/Lisbon')->create([
            'organization_id' => $this->organization->getKey(),
            'name' => $name,
            'city' => 'Porto',
            'max_occupancy' => $occupancy,
            'base_rate' => $rate,
            'cleaning_fee' => 4000,
            'minimum_nights' => $minimumNights,
            'check_in_time' => '16:00',
            'check_out_time' => '10:00',
        ]);
        $listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'name' => $name,
            'is_primary' => true,
        ]);

        return [$property, $listing];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function reservation(Listing $listing, string $status, int $from, int $to, array $attributes = []): Reservation
    {
        return Reservation::query()->create($attributes + [
            'organization_id' => $this->organization->getKey(),
            'property_id' => $listing->property_id,
            'listing_id' => $listing->getKey(),
            'confirmation_code' => 'T-'.Str::upper(Str::random(8)),
            'status' => $status,
            'check_in_date' => $this->day($from),
            'check_out_date' => $this->day($to),
            'nights' => $to - $from,
            'adults' => 2,
            'currency' => 'EUR',
        ]);
    }

    private function conversation(?Reservation $reservation): Conversation
    {
        return Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $reservation?->property_id ?? $this->property->getKey(),
            'listing_id' => $reservation?->listing_id,
            'reservation_id' => $reservation?->getKey(),
            'participant_type' => 'guest',
            'subject' => 'Robin Example',
            'status' => 'open',
        ]);
    }

    private function airbnbMapping(Listing $listing, string $airbnbId, ?string $extra = null): ChannelListing
    {
        $account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'hostex',
            'name' => 'Hostex test account '.Str::random(4),
            'status' => ChannelAccount::STATUS_CONNECTED,
        ]);

        $channels = [['channel_type' => 'airbnb', 'listing_id' => $airbnbId]];
        if ($extra !== null) {
            $channels[] = ['channel_type' => 'airbnb', 'listing_id' => $extra];
        }

        return ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $account->getKey(),
            'listing_id' => $listing->getKey(),
            'property_id' => $listing->property_id,
            'external_listing_id' => 'hx-'.Str::random(6),
            'metadata' => ['hostex_channels' => $channels],
        ]);
    }

    /**
     * @param  list<string>  $roles
     */
    private function restricted(array $roles, Property $property): User
    {
        $user = $this->createUser($this->organization, $roles);
        $membership = $user->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($property->getKey());

        return $user;
    }

    private function as(User $user): static
    {
        return $this->actingAsUser($user, $this->organization);
    }

    private function url(Conversation $conversation, string $tool): string
    {
        return '/api/v1/conversations/'.$conversation->getKey().'/'.$tool;
    }

    private function day(int $offset): string
    {
        return CarbonImmutable::now('Europe/Lisbon')->startOfDay()->addDays($offset)->toDateString();
    }
}
