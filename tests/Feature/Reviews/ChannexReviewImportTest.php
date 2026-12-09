<?php

declare(strict_types=1);

namespace Tests\Feature\Reviews;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Channels\Services\ChannelPuller;
use App\Domain\Channels\Support\ImportCadence;
use App\Domain\Guests\Models\Guest;
use App\Domain\Integrations\Contracts\ChannelAdapterInterface;
use App\Domain\Integrations\Providers\Channels\ChannexChannelAdapter;
use App\Domain\Integrations\Providers\Channels\HostexChannelAdapter;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reviews\Jobs\ImportChannelReviews;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Models\ReviewPreference;
use App\Domain\Reviews\Services\ChannelReviewImporter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Guests' reviews from Channex's Reviews API, into the Reviews screen.
 *
 * Every request is faked; nothing here reaches Channex.
 */
class ChannexReviewImportTest extends TestCase
{
    use RefreshDatabase;

    private const PROPERTY = '716305c4-561a-4561-a187-7f5b8aeb5920';

    private const OTHER_PROPERTY = '1c6aa2bb-08a1-4a6c-9a4d-6f1c6d1f42b1';

    private Organization $organization;

    private Property $property;

    private Listing $listing;

    private ChannelAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);
        $this->property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Harbour Loft',
            'currency' => 'EUR',
        ]);
        $this->listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'currency' => 'EUR',
        ]);
        $this->account = $this->channex();
        $this->link($this->account, $this->listing, 'room-type-1', self::PROPERTY);

        Http::preventStrayRequests();
    }

    public function test_reviews_come_in_mapped_onto_their_booking_and_are_never_counted_twice(): void
    {
        $reservation = $this->reservation('HMABC12345');

        $this->fakeReviews([self::PROPERTY => [
            $this->row('rev-airbnb', [
                'ota' => 'AirBNB',
                'ota_reservation_id' => 'HMABC12345',
                'overall_score' => 9.5,
                'scores' => [['category' => 'clean', 'score' => 10], ['category' => 'location', 'score' => 9]],
                'content' => 'Bright flat, lovely view of the harbour.',
                'guest_name' => 'Alex Example',
            ]),
            $this->row('rev-booking', [
                'ota' => 'BookingCom',
                'ota_reservation_id' => 'BDC-NOT-HERE',
                'overall_score' => 8.8,
                'content' => 'Good location.',
                'is_replied' => true,
                'reply' => 'Thank you, see you again.',
            ]),
            $this->row('rev-hidden', [
                'ota' => 'AirBNB',
                'overall_score' => 10,
                'is_hidden' => true,
            ]),
        ]]);

        $importer = $this->app->make(ChannelReviewImporter::class);
        $first = $importer->pull($this->account, new ChannexChannelAdapter, null);

        $this->assertSame(3, $first['seen']);
        $this->assertSame(3, $first['recorded']);

        $airbnb = Review::query()->where('external_id', 'rev-airbnb')->sole();
        $this->assertSame('channex', $airbnb->source);
        $this->assertSame('airbnb', $airbnb->ota);
        $this->assertSame('Airbnb', $airbnb->channelLabel());
        $this->assertSame(10, (int) $airbnb->rating_scale);
        $this->assertEquals(9.5, (float) $airbnb->rating_value);
        $this->assertSame(['clean' => 10, 'location' => 9], array_map('intval', $airbnb->category_ratings));
        $this->assertSame($reservation->getKey(), $airbnb->reservation_id);
        $this->assertSame($reservation->guest_id, $airbnb->guest_id);
        $this->assertSame($this->property->getKey(), $airbnb->property_id);
        $this->assertSame('Alex Example', $airbnb->metadata['reviewer_name'] ?? null);
        $this->assertNull($airbnb->response);
        $this->assertFalse($airbnb->hidden_on_channel);
        $this->assertSame($this->account->getKey(), $airbnb->channel_account_id);

        // No booking here: placed on the property its Channex property is
        // linked to. Replied on Booking.com already, so that is the response.
        $booking = Review::query()->where('external_id', 'rev-booking')->sole();
        $this->assertNull($booking->reservation_id);
        $this->assertSame($this->property->getKey(), $booking->property_id);
        $this->assertSame('booking.com', $booking->ota);
        $this->assertEquals(8.8, (float) $booking->rating_value);
        $this->assertSame('Thank you, see you again.', $booking->response);
        $this->assertSame(Review::REPLY_POSTED, $booking->reply_status);

        $hidden = Review::query()->where('external_id', 'rev-hidden')->sole();
        $this->assertTrue($hidden->hidden_on_channel);

        // A second read of the same reviews changes nothing in the count.
        $second = $importer->pull($this->account->fresh(), new ChannexChannelAdapter, null);

        $this->assertSame(0, $second['recorded']);
        $this->assertSame(3, $second['updated']);
        $this->assertSame(3, Review::query()->count());

        // Channex is asked for this property's reviews, with its documented
        // key header.
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($request->url(), '/api/v1/reviews?')
                && ($query['filter']['property_id'] ?? null) === self::PROPERTY
                && $request->hasHeader('user-api-key');
        });
    }

    public function test_a_review_airbnb_stops_hiding_is_brought_up_to_date(): void
    {
        $this->fakeReviews([self::PROPERTY => [$this->row('rev-1', ['ota' => 'AirBNB', 'is_hidden' => true, 'overall_score' => 10])]]);
        $this->app->make(ChannelReviewImporter::class)->pull($this->account, new ChannexChannelAdapter, null);
        $this->assertTrue(Review::query()->sole()->hidden_on_channel);

        $this->fakeReviews([self::PROPERTY => [$this->row('rev-1', ['ota' => 'AirBNB', 'is_hidden' => false, 'overall_score' => 10, 'content' => 'Now public.'])]]);
        $this->app->make(ChannelReviewImporter::class)->pull($this->account->fresh(), new ChannexChannelAdapter, null);

        $review = Review::query()->sole();
        $this->assertFalse($review->hidden_on_channel);
        $this->assertSame('Now public.', $review->public_comment);
    }

    public function test_the_reviews_stage_runs_hourly_and_is_part_of_the_pull(): void
    {
        $this->assertSame(60, ImportCadence::INTERVALS['reviews']);

        $this->fakeChannex(reviews: Http::response($this->page([$this->row('rev-1', ['overall_score' => 9.4])])));

        $outcome = $this->app->make(ChannelPuller::class)->pull($this->account);

        $this->assertSame(1, $outcome['reviews']['recorded'] ?? null, json_encode($outcome['reviews'] ?? null));
        $this->assertSame('completed', $outcome['status']);
        $this->assertSame(1, Review::query()->count());
    }

    public function test_without_the_messages_and_reviews_app_the_stage_is_skipped_and_names_the_app(): void
    {
        $this->fakeChannex(reviews: Http::response(['errors' => ['code' => 'forbidden', 'title' => 'Forbidden']], 403));

        $outcome = $this->app->make(ChannelPuller::class)->pull($this->account);

        $this->assertStringContainsString('Messages & Reviews', (string) ($outcome['reviews']['skipped'] ?? ''));
        // A setting in Channex, not a fault: the rest of the pull stands.
        $this->assertSame('completed', $outcome['status']);
        $this->assertSame(0, Review::query()->count());
    }

    public function test_one_property_without_the_app_is_named_and_the_others_still_come_in(): void
    {
        $second = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'name' => 'Garden Studio']);
        $secondListing = Listing::factory()->published()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $second->getKey()]);
        $this->link($this->account, $secondListing, 'room-type-2', self::OTHER_PROPERTY);

        Http::fake(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return ($query['filter']['property_id'] ?? null) === self::OTHER_PROPERTY
                ? Http::response(['errors' => ['code' => 'forbidden']], 403)
                : Http::response($this->page([$this->row('rev-1', ['overall_score' => 9.6])]));
        });

        $report = $this->app->make(ChannelReviewImporter::class)->pull($this->account, new ChannexChannelAdapter, null);

        $this->assertSame(1, $report['recorded']);
        $this->assertCount(1, $report['issues']);
        $this->assertStringContainsString('Garden Studio', $report['issues'][0]);
        $this->assertStringContainsString('Messages & Reviews', $report['issues'][0]);
    }

    public function test_only_the_chosen_properties_reviews_are_brought_in(): void
    {
        $other = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'name' => 'Not chosen']);
        ReviewPreference::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_ids' => [$other->getKey()],
        ]);

        $this->fakeReviews([self::PROPERTY => [$this->row('rev-1', ['overall_score' => 9.6])]]);

        $report = $this->app->make(ChannelReviewImporter::class)->pull($this->account, new ChannexChannelAdapter, null);

        $this->assertSame(1, $report['outside_selection']);
        $this->assertSame(0, Review::query()->count());
    }

    public function test_the_job_a_review_webhook_runs_brings_that_one_review_in_now(): void
    {
        $this->reservation('HMWEBHOOK1');

        Http::fake([
            '*/api/v1/reviews/rev-hook' => Http::response(['data' => [
                'type' => 'review',
                'id' => 'rev-hook',
                'attributes' => $this->row('rev-hook', ['ota' => 'AirBNB', 'ota_reservation_id' => 'HMWEBHOOK1', 'overall_score' => 9.2])['attributes'],
                'relationships' => ['property' => ['data' => ['type' => 'property', 'id' => self::PROPERTY]]],
            ]]),
        ]);

        // As the webhook handler is told to dispatch it: the connection, the
        // review id from the payload, and Channex's property id.
        ImportChannelReviews::dispatchSync($this->account->getKey(), 'rev-hook', self::PROPERTY);

        $review = Review::query()->sole();
        $this->assertSame('rev-hook', $review->external_id);
        $this->assertNotNull($review->reservation_id);

        Http::assertSentCount(1);
    }

    public function test_the_job_without_a_review_id_reads_that_property(): void
    {
        $this->fakeReviews([self::PROPERTY => [$this->row('rev-a', ['overall_score' => 9]), $this->row('rev-b', ['overall_score' => 8])]]);

        ImportChannelReviews::dispatchSync($this->account->getKey(), null, self::PROPERTY);

        $this->assertSame(2, Review::query()->count());
    }

    public function test_capabilities_say_who_reads_reviews_and_who_posts_replies(): void
    {
        $channex = new ChannexChannelAdapter;
        $this->assertTrue($channex->supports(ChannelAdapterInterface::CAPABILITY_REVIEWS));
        $this->assertTrue($channex->supports(ChannelAdapterInterface::CAPABILITY_REVIEW_REPLIES));

        // Hostex hands reviews over but takes no reply from here.
        $hostex = $this->app->make(HostexChannelAdapter::class);
        $this->assertFalse($hostex->supports(ChannelAdapterInterface::CAPABILITY_REVIEW_REPLIES));
        $result = $hostex->replyToReview($this->account, 'any', 'Thanks!');
        $this->assertFalse($result->successful);
        $this->assertSame('unsupported_capability', $result->errorCode);
    }

    // ------------------------------------------------------------------

    private function channex(): ChannelAccount
    {
        return ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'channex',
            'name' => 'Channex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'test-key'],
            'import_reservations' => true,
            'sync_messages' => false,
            // The one-time import of existing bookings has already happened.
            'settings' => ['channex_bookings_imported_at' => now()->toIso8601String()],
        ]);
    }

    private function link(ChannelAccount $account, Listing $listing, string $roomType, string $channexProperty): void
    {
        ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $account->getKey(),
            'listing_id' => $listing->getKey(),
            'property_id' => $listing->property_id,
            'external_listing_id' => $roomType,
            'is_active' => true,
            'metadata' => ['channex' => ['property_id' => $channexProperty]],
        ]);
    }

    private function reservation(string $code): Reservation
    {
        $guest = Guest::query()->create([
            'organization_id' => $this->organization->getKey(),
            'first_name' => 'Alex',
            'last_name' => 'Example',
            'email' => 'alex-'.Str::lower(Str::random(6)).'@example.test',
        ]);

        $checkIn = CarbonImmutable::today()->subDays(10);

        return Reservation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'guest_id' => $guest->getKey(),
            'channel_account_id' => $this->account->getKey(),
            'external_reservation_id' => $code,
            'confirmation_code' => 'T-'.Str::upper(Str::random(8)),
            'status' => 'confirmed',
            'source' => 'airbnb',
            'check_in_date' => $checkIn,
            'check_out_date' => $checkIn->addDays(3),
            'nights' => 3,
            'adults' => 2,
            'currency' => 'EUR',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function row(string $id, array $attributes = []): array
    {
        return [
            'type' => 'review',
            'id' => $id,
            'attributes' => $attributes + [
                'id' => $id,
                'content' => 'A fine stay.',
                'guest_name' => 'Sam Sample',
                'is_hidden' => false,
                'is_replied' => false,
                'ota' => 'AirBNB',
                'ota_reservation_id' => null,
                'overall_score' => 10,
                'received_at' => now()->subDays(2)->format('Y-m-d\TH:i:s.u'),
                'reply' => null,
                'scores' => [],
                'tags' => [],
            ],
            'relationships' => ['property' => ['data' => ['type' => 'property', 'id' => self::PROPERTY]]],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function page(array $rows): array
    {
        return ['data' => $rows, 'meta' => ['total' => count($rows), 'limit' => 100, 'page' => 1]];
    }

    /**
     * Reviews per Channex property, answered on the list endpoint.
     *
     * @param  array<string, list<array<string, mixed>>>  $byProperty
     */
    private function fakeReviews(array $byProperty): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($byProperty) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response($this->page($byProperty[$query['filter']['property_id'] ?? ''] ?? []));
        });
    }

    /**
     * Every Channex endpoint a pull reads, empty, with the reviews answer
     * given.
     */
    private function fakeChannex(mixed $reviews): void
    {
        $empty = Http::response($this->page([]));

        Http::fake([
            '*/api/v1/reviews*' => $reviews,
            '*/message_threads*' => $empty,
            '*/booking_revisions/feed*' => $empty,
            '*/booking_revisions*' => $empty,
            '*/live_feed*' => $empty,
            '*/properties*' => $empty,
            '*/room_types*' => $empty,
            '*/rate_plans*' => $empty,
            '*/restrictions*' => Http::response(['data' => []]),
            '*/availability*' => Http::response(['data' => []]),
        ]);
    }
}
