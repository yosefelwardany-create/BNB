<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Agents\Jobs\ReplyToGuestAutomatically;
use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Channels\Models\ChannelWebhookEvent;
use App\Domain\Channels\Services\ChannelPuller;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reviews\Jobs\ImportChannelReviews;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Airbnb inquiries that used to go missing.
 *
 * A thread for a property with several rooms, whose live-feed event could not
 * be read and whose system line named no room, was counted and dropped. One
 * whose room was only in the system line was put on the room but never kept
 * as an inquiry. A busy account could have more new inquiries than the one
 * page of the live feed that was read. Every guest name, thread and id here is
 * made up; Channex is faked and nobody receives anything.
 */
class ChannexInquirySyncTest extends TestCase
{
    use RefreshDatabase;

    private const PROPERTY = 'c0ffee00-0000-4000-8000-000000000001';

    private const GREY = 'c0ffee00-0000-4000-8000-0000000000a1';

    private const BLUE = 'c0ffee00-0000-4000-8000-0000000000b1';

    private const THREAD = 'c0ffee00-0000-4000-8000-0000000000f1';

    private const EVENT = 'c0ffee00-0000-4000-8000-0000000000e1';

    private const SECRET = 'a-made-up-secret-for-these-tests-0123456789';

    private Organization $organization;

    private ChannelAccount $account;

    private Property $property;

    private Listing $grey;

    private Listing $blue;

    /** @var array<string, mixed> what Channex holds now */
    private array $channex = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'CAD']);
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'currency' => 'CAD']);
        $this->grey = Listing::factory()->published()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey(), 'currency' => 'CAD']);
        $this->blue = Listing::factory()->published()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey(), 'currency' => 'CAD']);

        $this->account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'channex',
            'name' => 'Channex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'test-key'],
            'import_reservations' => true,
            'sync_messages' => true,
            'webhook_secret' => self::SECRET,
        ]);

        // Two rooms in one Channex property: a thread cannot be placed by
        // being the only one.
        $this->link(self::GREY, $this->grey);
        $this->link(self::BLUE, $this->blue);

        $this->channex = [
            'events' => [],
            'threadMeta' => ['listing_id' => '1111'],
            'rows' => [$this->row('m-1', 'Is the room free in March?', 'guest', now()->subMinutes(5))],
            'lastMessageAt' => now()->subMinutes(5),
        ];
        $this->fakeChannex();
    }

    public function test_an_inquiry_whose_room_is_only_in_the_threads_system_line_is_kept_on_that_room(): void
    {
        // The live feed gives nothing; the thread names no event. Channex's
        // system line describes the inquiry, its payout under the name the
        // system line uses.
        $this->channex['rows'] = [
            $this->row('m-0', 'inquiry', 'system', now()->subMinutes(6), ['booking_details' => [
                'room_type_id' => self::BLUE,
                'checkin_date' => now()->addDays(20)->toDateString(),
                'checkout_date' => now()->addDays(24)->toDateString(),
                'currency' => 'CAD',
                'guest_name' => 'Rowan',
                'number_of_adults' => 2,
                'expected_payout_amount_accurate' => '640.50',
            ]]),
            $this->row('m-1', 'Is the room free in March?', 'guest', now()->subMinutes(5)),
        ];

        $outcome = $this->app->make(ChannelPuller::class)->pull($this->account);

        $inquiry = Reservation::query()->sole();
        $this->assertSame(ReservationStatus::Inquiry, $inquiry->status);
        $this->assertSame($this->blue->getKey(), $inquiry->listing_id);
        $this->assertSame(2, $inquiry->adults);
        $this->assertSame('64050', (string) $inquiry->source_metadata['payout_amount']);

        $conversation = Conversation::query()->sole();
        $this->assertSame($this->blue->getKey(), $conversation->listing_id);
        $this->assertSame($inquiry->getKey(), $conversation->reservation_id);
        $this->assertArrayNotHasKey('needs_room', $conversation->metadata ?? []);
        $this->assertSame(['Is the room free in March?'], $conversation->messages()->pluck('body')->all());
        $this->assertSame(0, $outcome['messages']['unmapped_threads']);
    }

    public function test_the_live_feeds_inquiry_accepts_the_payout_under_either_name(): void
    {
        $this->channex['events'] = [$this->event(self::EVENT, self::GREY, ['expected_payout_amount_accurate' => '811.20'])];

        $this->app->make(ChannelPuller::class)->pull($this->account);

        $this->assertSame('81120', (string) Reservation::query()->sole()->source_metadata['payout_amount']);
    }

    public function test_an_inquiry_that_cannot_be_placed_is_kept_on_its_property_and_handed_to_a_person(): void
    {
        Queue::fake([ReplyToGuestAutomatically::class]);
        $this->replyAutomatically();
        $this->goLiveAt(now()->subHour());

        $outcome = $this->app->make(ChannelPuller::class)->pull($this->account);

        $conversation = Conversation::query()->sole();
        $this->assertSame($this->property->getKey(), $conversation->property_id);
        $this->assertNull($conversation->listing_id);
        $this->assertArrayHasKey('needs_room', $conversation->metadata);
        $this->assertSame(['Is the room free in March?'], $conversation->messages()->pluck('body')->all());

        // A person is asked; the bot is not asked to answer about a room it
        // cannot name.
        $this->assertNotNull($conversation->needs_human_at);
        Queue::assertNotPushed(ReplyToGuestAutomatically::class);
        $this->assertSame(1, DB::table('notifications')->where('type', 'conversation.needs_room')->count());

        $this->assertSame(1, $outcome['messages']['unmapped_threads']);
        $this->assertSame(1, $outcome['messages']['needs_room_threads']);

        // Seen again on the next pull: told once, not every five minutes.
        $this->app->make(ChannelPuller::class)->pull($this->account->fresh());
        $this->assertSame(1, DB::table('notifications')->where('type', 'conversation.needs_room')->count());
    }

    public function test_one_from_before_go_live_is_kept_without_a_flag_or_a_notification(): void
    {
        $this->goLiveAt(now()->subMinute());

        $this->app->make(ChannelPuller::class)->pull($this->account);

        $conversation = Conversation::query()->sole();
        $this->assertArrayHasKey('needs_room', $conversation->metadata);
        $this->assertNull($conversation->needs_human_at);
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_a_later_pull_that_can_place_it_puts_it_on_its_room_and_its_inquiry(): void
    {
        $this->app->make(ChannelPuller::class)->pull($this->account);
        $this->assertNull(Conversation::query()->sole()->listing_id);

        // Channex's live feed now gives the inquiry, naming this thread.
        $this->channex['events'] = [$this->event(self::EVENT, self::GREY)];
        $this->app->make(ChannelPuller::class)->pull($this->account->fresh(), full: true);

        $conversation = Conversation::query()->sole();
        $inquiry = Reservation::query()->sole();
        $this->assertSame($this->grey->getKey(), $conversation->listing_id);
        $this->assertSame($inquiry->getKey(), $conversation->reservation_id);
        $this->assertArrayNotHasKey('needs_room', $conversation->metadata);
    }

    public function test_a_person_chooses_the_room_among_its_propertys_rooms(): void
    {
        $this->app->make(ChannelPuller::class)->pull($this->account);
        $conversation = Conversation::query()->sole();
        $elsewhere = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        $other = Listing::factory()->published()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $elsewhere->getKey()]);
        $this->actingAsUser($this->manager(), $this->organization);

        $this->postJson('/api/v1/conversations/'.$conversation->getKey().'/room', ['listing_id' => $other->getKey()])
            ->assertStatus(422);

        $this->postJson('/api/v1/conversations/'.$conversation->getKey().'/room', ['listing_id' => $this->grey->getKey()])
            ->assertOk()
            ->assertJsonPath('data.listing_id', $this->grey->getKey())
            ->assertJsonPath('data.needs_room', null);

        $this->assertArrayNotHasKey('needs_room', $conversation->fresh()->metadata);
    }

    public function test_a_read_only_login_cannot_choose_the_room(): void
    {
        $this->app->make(ChannelPuller::class)->pull($this->account);
        $conversation = Conversation::query()->sole();
        $this->actingAsUser($this->createUser($this->organization, [RoleRegistry::READ_ONLY]), $this->organization);

        $this->postJson('/api/v1/conversations/'.$conversation->getKey().'/room', ['listing_id' => $this->grey->getKey()])
            ->assertForbidden();
    }

    public function test_more_than_one_page_of_new_inquiries_is_read(): void
    {
        $events = [];
        for ($i = 0; $i < 51; $i++) {
            $events[] = $this->event(sprintf('c0ffee00-0000-4000-8000-%012d', 100 + $i), self::GREY, [], now()->addDays(10 + $i));
        }
        $this->channex['events'] = $events;

        $this->app->make(ChannelPuller::class)->pull($this->account);

        $this->assertSame(51, Reservation::query()->count());
        Http::assertSent(fn (Request $request): bool => str_contains(urldecode($request->url()), 'pagination[page]=2'));
    }

    public function test_a_page_with_an_inquiry_already_here_is_the_last_one_read(): void
    {
        $events = [];
        for ($i = 0; $i < 50; $i++) {
            $events[] = $this->event(sprintf('c0ffee00-0000-4000-8000-%012d', 200 + $i), self::GREY, [], now()->addDays(10 + $i));
        }
        $this->channex['events'] = $events;
        $this->app->make(ChannelPuller::class)->pull($this->account);
        $before = collect(Http::recorded())->filter(fn ($pair): bool => str_contains(urldecode($pair[0]->url()), 'pagination[page]=2'))->count();

        $this->app->make(ChannelPuller::class)->pull($this->account->fresh(), full: true);

        $after = collect(Http::recorded())->filter(fn ($pair): bool => str_contains(urldecode($pair[0]->url()), 'pagination[page]=2'))->count();
        $this->assertSame($before, $after);
    }

    public function test_new_threads_quiet_for_two_months_are_counted_not_silently_skipped(): void
    {
        $this->account->forceFill(['last_synced_at' => now()->subHour()])->save();
        $this->channex['lastMessageAt'] = now()->subDays(70);
        $this->channex['rows'] = [$this->row('m-1', 'An old question', 'guest', now()->subDays(70))];

        $outcome = $this->app->make(ChannelPuller::class)->pull($this->account->fresh());

        $this->assertSame(0, Conversation::query()->count());
        $this->assertSame(1, $outcome['messages']['quiet_threads_skipped']);
    }

    public function test_an_airbnb_thread_keeps_where_open_on_airbnb_goes(): void
    {
        // An inquiry has no booking, so no confirmation code: the host's inbox.
        $this->app->make(ChannelPuller::class)->pull($this->account);
        $this->assertEquals(
            ['kind' => 'inbox', 'url' => 'https://www.airbnb.com/hosting/inbox'],
            Conversation::query()->sole()->metadata['airbnb_link'],
        );

        // A thread that names Airbnb's own thread id goes straight to it.
        $this->channex['threadMeta'] = ['listing_id' => '1111', 'ota_message_thread_id' => '1234567890'];
        $this->channex['rows'][] = $this->row('m-2', 'Is parking free?', 'guest', now()->subMinute());
        $this->channex['lastMessageAt'] = now()->subMinute();
        $this->app->make(ChannelPuller::class)->pull($this->account->fresh());

        $this->assertEquals(
            ['kind' => 'thread', 'url' => 'https://www.airbnb.com/hosting/inbox/folder/all/thread/1234567890'],
            Conversation::query()->sole()->metadata['airbnb_link'],
        );
    }

    public function test_a_review_webhook_reads_that_review_from_channex_at_once(): void
    {
        $this->app->make(TenantContext::class)->clear();
        Bus::fake([ImportChannelReviews::class]);

        $this->webhook('review', ['id' => 'c0ffee00-0000-4000-8000-00000000r001'])->assertStatus(202);
        $this->webhook('updated_review', ['id' => 'c0ffee00-0000-4000-8000-00000000r002'])->assertStatus(202);

        Bus::assertDispatchedTimes(ImportChannelReviews::class, 2);
        Bus::assertDispatched(ImportChannelReviews::class, fn (ImportChannelReviews $job): bool => $job->channelAccountId === $this->account->getKey()
            && $job->externalReviewId === 'c0ffee00-0000-4000-8000-00000000r001'
            && $job->externalPropertyId === self::PROPERTY);
        $tenancy = $this->app->make(TenantContext::class);
        $this->assertSame(
            [ChannelWebhookEvent::PROCESSED],
            $tenancy->withoutScope(fn () => ChannelWebhookEvent::query()->withoutGlobalScope('organization')->pluck('status')->unique()->values()->all()),
        );
    }

    public function test_an_inquiry_webhook_brings_the_inquiry_in_at_once(): void
    {
        $this->app->make(TenantContext::class)->clear();

        $this->webhook('inquiry', [
            'status' => 'active',
            'live_feed_event_id' => self::EVENT,
            'message_thread_id' => self::THREAD,
            'booking_details' => $this->details(self::GREY),
        ])->assertStatus(202);

        $tenancy = $this->app->make(TenantContext::class);
        $reservation = $tenancy->withoutScope(fn () => Reservation::query()->withoutGlobalScope('organization')->sole());
        $this->assertSame('inquiry:'.self::EVENT, $reservation->external_reservation_id);
        $this->assertSame($this->grey->getKey(), $reservation->listing_id);
        $this->assertSame(ChannelWebhookEvent::PROCESSED, $tenancy->withoutScope(fn () => ChannelWebhookEvent::query()->withoutGlobalScope('organization')->sole()->status));

        // And its conversation is read, and lands on it.
        $conversation = $tenancy->withoutScope(fn () => Conversation::query()->withoutGlobalScope('organization')->sole());
        $this->assertSame($reservation->getKey(), $conversation->reservation_id);
    }

    public function test_a_change_request_webhook_reads_the_conversation_and_is_recorded(): void
    {
        $this->app->make(TenantContext::class)->clear();

        $this->webhook('alteration_request', ['id' => 'alt-1', 'resolved' => false])->assertStatus(202);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/message_threads'));
        $tenancy = $this->app->make(TenantContext::class);
        $this->assertSame(ChannelWebhookEvent::PROCESSED, $tenancy->withoutScope(fn () => ChannelWebhookEvent::query()->withoutGlobalScope('organization')->sole()->status));
    }

    // ------------------------------------------------------------------

    private function manager(): User
    {
        return $this->createUser($this->organization);
    }

    private function goLiveAt(\DateTimeInterface $at): void
    {
        DB::table('platform_settings')->updateOrInsert(
            ['key' => 'channels.act_on_messages_from'],
            ['value' => json_encode(['value' => CarbonImmutable::instance($at)->toIso8601String()]), 'updated_at' => now(), 'created_at' => now()],
        );
    }

    private function replyAutomatically(): void
    {
        $this->actingAsUser($this->createUser($this->organization), $this->organization);
        app(AgentBriefStore::class)->save($this->property, ['enabled' => true, 'automatic_guest_replies' => true, 'auto_send' => ['amenity'], 'may_do' => ['send_message']]);
        $settings = $this->property->fresh()->settings;
        $settings['agent']['automatic_replies_since'] = now()->subDays(3)->toIso8601String();
        $this->property->forceFill(['settings' => $settings])->save();
    }

    private function link(string $roomType, Listing $listing): void
    {
        ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $this->account->getKey(),
            'listing_id' => $listing->getKey(),
            'property_id' => $listing->property_id,
            'external_listing_id' => $roomType,
            'is_active' => true,
            'metadata' => ['channex' => ['property_id' => self::PROPERTY]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function details(string $roomType, array $extra = [], ?\DateTimeInterface $from = null): array
    {
        $from = CarbonImmutable::instance($from ?? now()->addDays(25));

        return array_merge([
            'checkin_date' => $from->toDateString(),
            'checkout_date' => $from->addDays(3)->toDateString(),
            'currency' => 'CAD',
            'guest_name' => 'Rowan',
            'number_of_adults' => 1,
            'number_of_guests' => 1,
            'property_id' => self::PROPERTY,
            'room_type_id' => $roomType,
        ], $extra);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function event(string $id, string $roomType, array $extra = [], ?\DateTimeInterface $from = null): array
    {
        return [
            'type' => 'live_feed_event',
            'id' => $id,
            'attributes' => [
                'event' => 'inquiry',
                'inserted_at' => now()->subDay()->utc()->format('Y-m-d\TH:i:s.u'),
                'property_id' => self::PROPERTY,
                'payload' => [
                    'status' => 'active',
                    'message_thread_id' => $id === self::EVENT ? self::THREAD : 'thread-'.$id,
                    'booking_details' => $this->details($roomType, $extra, $from),
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $meta
     * @return array<string, mixed>
     */
    private function row(string $id, string $text, string $sender, \DateTimeInterface $at, ?array $meta = null): array
    {
        $stamp = CarbonImmutable::instance($at)->utc()->format('Y-m-d\TH:i:s.u');

        return [
            'type' => 'message',
            'id' => $id,
            'attributes' => array_filter(['message' => $text, 'attachments' => [], 'sender' => $sender, 'inserted_at' => $stamp, 'updated_at' => $stamp, 'meta' => $meta], static fn ($v) => $v !== null),
        ];
    }

    private function fakeChannex(): void
    {
        $page = fn (array $rows, int $limit = 100): array => ['data' => $rows, 'meta' => ['total' => count($rows), 'limit' => $limit, 'page' => 1]];

        Http::preventStrayRequests();
        Http::fake([
            '*/message_threads/'.self::THREAD.'/messages*' => fn () => Http::response($page($this->channex['rows'])),
            '*/message_threads*' => fn () => Http::response($page([[
                'type' => 'message_thread',
                'id' => self::THREAD,
                'attributes' => [
                    'title' => 'Rowan',
                    'is_closed' => false,
                    'provider' => 'AirBNB',
                    'message_count' => count($this->channex['rows']),
                    'last_message_received_at' => CarbonImmutable::instance($this->channex['lastMessageAt'])->utc()->format('Y-m-d\TH:i:s.u'),
                    'meta' => $this->channex['threadMeta'],
                ],
                'relationships' => ['property' => ['data' => ['id' => self::PROPERTY, 'type' => 'property']]],
            ]])),
            '*/live_feed/*' => fn () => Http::response(['errors' => ['code' => 'not_found']], 404),
            '*/live_feed?*' => function (Request $request) use ($page) {
                $url = urldecode($request->url());
                if (! str_contains($url, 'filter[event]=inquiry')) {
                    return Http::response($page([]));
                }
                preg_match('/pagination\[page\]=(\d+)/', $url, $m);
                $number = (int) ($m[1] ?? 1);

                return Http::response($page(array_slice($this->channex['events'], ($number - 1) * 50, 50), 50));
            },
            '*/booking_revisions/feed*' => Http::response($page([])),
            '*/api/v1/booking_revisions?*' => Http::response($page([])),
            '*/properties*' => Http::response($page([])),
            '*/room_types*' => Http::response($page([])),
            '*/rate_plans*' => Http::response($page([])),
            '*/restrictions*' => Http::response(['data' => []]),
            '*/webhooks*' => Http::response($page([])),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function webhook(string $event, array $payload): TestResponse
    {
        $body = (string) json_encode([
            'event' => $event,
            'property_id' => self::PROPERTY,
            'user_id' => 'user-1',
            'timestamp' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'payload' => $payload + ['property_id' => self::PROPERTY],
        ]);

        return $this->call('POST', '/webhooks/channels/'.$this->account->getKey(), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HABITAT_WEBHOOK_SECRET' => self::SECRET,
        ], $body);
    }
}
