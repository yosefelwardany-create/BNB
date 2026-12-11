<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Agents\Jobs\ReplyToGuestAutomatically;
use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Channels\Jobs\PreapproveInquiryAutomatically;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Channels\Services\ChannelPuller;
use App\Domain\Channels\Services\InquiryAutoApproval;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Payments\Models\Payment;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Airbnb inquiries and pre-approvals, through Channex.
 *
 * An inquiry has no booking, so it never came through the bookings feed, and
 * its thread named no booking to be placed by. With more than one room linked
 * the thread could not be placed at all and was dropped: a guest asking about
 * the Grey room on a Saturday never appeared anywhere. Channex's live feed
 * holds an "inquiry" event for each one, naming the room type, the dates and
 * the thread; the thread names the event back.
 */
class ChannexInquiryTest extends TestCase
{
    use RefreshDatabase;

    private const PROPERTY = '7a709089-9dc8-4af2-be00-da5522a8ccb7';

    private const GREY = '55abfc8e-b65f-44ec-a6b7-e07dc96a8984';

    private const RED = '9529e15b-c6e4-4207-aa10-1b95b063fd14';

    private const EVENT = '1e230202-1a7e-4e13-9a7c-5e484398a883';

    private const THREAD = '09138e35-b33e-49d5-8f4b-fbb801ffa4c5';

    private Organization $organization;

    private ChannelAccount $account;

    private Listing $grey;

    private bool $faked = false;

    /** @var array<string, mixed> */
    private array $event = [];

    /** @var list<array<string, mixed>> */
    private array $revisions = [];

    private CarbonImmutable $lastMessageAt;

    /** Whether the guest wrote the thread's last message, unanswered. */
    private bool $guestLast = false;

    /** Whether the live-feed event names the guest; Channex's does not always. */
    private bool $eventNamesGuest = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'CAD']);

        $property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'currency' => 'CAD']);
        $this->grey = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'CAD',
        ]);
        $red = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'CAD',
        ]);

        $this->account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'channex',
            'name' => 'Channex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'test-key'],
            'import_reservations' => true,
            'sync_messages' => true,
            // Airbnb has the guest's money; this must not record any for an
            // inquiry, which nobody has paid.
            'collects_payment' => true,
        ]);

        // Two rooms in one Channex property, so a thread cannot be placed by
        // being the only one.
        $this->link(self::GREY, $this->grey);
        $this->link(self::RED, $red);

        Http::preventStrayRequests();
    }

    public function test_an_airbnb_inquiry_arrives_as_an_inquiry_with_its_guest_and_chat(): void
    {
        $this->fakeChannex();

        $outcome = $this->app->make(ChannelPuller::class)->pull($this->account);

        $reservation = Reservation::query()->where('external_reservation_id', 'inquiry:'.self::EVENT)->firstOrFail();

        $this->assertSame(ReservationStatus::Inquiry, $reservation->status);
        $this->assertSame($this->grey->getKey(), $reservation->listing_id);
        $this->assertSame(now()->addDays(25)->toDateString(), $reservation->check_in_date->toDateString());
        $this->assertSame(now()->addDays(55)->toDateString(), $reservation->check_out_date->toDateString());
        $this->assertSame('Delicia', $reservation->guest?->first_name);
        $this->assertSame('81120', (string) ($reservation->source_metadata['payout_amount'] ?? ''));

        // Nothing is held and nothing is paid: an inquiry is a question.
        $this->assertFalse($reservation->status->blocksInventory());
        $this->assertSame(0, ReservationNight::query()->where('reservation_id', $reservation->getKey())->count());
        $this->assertSame(0, Payment::query()->count());

        // The chat is in the inbox, on the inquiry, with both sides of it.
        $conversation = Conversation::query()->where('external_thread_id', self::THREAD)->firstOrFail();
        $this->assertSame($reservation->getKey(), $conversation->reservation_id);
        $this->assertSame($this->grey->getKey(), $conversation->listing_id);
        $this->assertSame(
            ['How long can a guest stay?', 'There is no maximum stay.'],
            $conversation->messages()->orderBy('sent_at')->pluck('body')->all(),
        );
        $this->assertSame(0, $outcome['messages']['unmapped_threads'] ?? null);
    }

    public function test_an_inquiry_is_called_by_the_guests_name_not_its_booking_code(): void
    {
        $this->fakeChannex();

        $this->app->make(ChannelPuller::class)->pull($this->account);

        $conversation = Conversation::query()->where('external_thread_id', self::THREAD)->with(['guest', 'reservation'])->firstOrFail();
        $this->assertSame('Delicia', $conversation->displayTitle());
        $this->assertStringNotContainsString($conversation->reservation->confirmation_code, $conversation->displayTitle());
    }

    public function test_an_inquiry_whose_event_names_nobody_takes_the_name_its_chat_gives(): void
    {
        $this->eventNamesGuest = false;
        $this->fakeChannex();

        $this->app->make(ChannelPuller::class)->pull($this->account);

        $reservation = Reservation::query()->where('external_reservation_id', 'inquiry:'.self::EVENT)->with('guest')->firstOrFail();
        $this->assertSame('Delicia', $reservation->guest?->display_name);

        $conversation = Conversation::query()->where('external_thread_id', self::THREAD)->firstOrFail();
        $this->assertSame('Delicia', $conversation->displayTitle());
    }

    public function test_a_reply_to_an_inquiry_goes_back_through_the_same_thread(): void
    {
        $this->fakeChannex();
        $this->app->make(ChannelPuller::class)->pull($this->account);
        $conversation = Conversation::query()->where('external_thread_id', self::THREAD)->firstOrFail();

        // Faked: Channex is never reached, so no guest receives this.
        $this->app->make(ConversationService::class)->send($conversation, ['body' => 'January is free.']);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/message_threads/'.self::THREAD.'/messages')
            && $request->data() === ['message' => ['message' => 'January is free.']]);
    }

    public function test_a_pre_approved_inquiry_is_marked_pre_approved(): void
    {
        $this->fakeChannex();
        $this->app->make(ChannelPuller::class)->pull($this->account);

        $this->fakeChannex(status: 'pre_approved');
        $this->app->make(ChannelPuller::class)->pull($this->account->fresh(), full: true);

        $this->assertSame(1, Reservation::query()->count());
        $this->assertSame(ReservationStatus::PreApproved, Reservation::query()->firstOrFail()->status);
    }

    public function test_a_new_inquiry_is_offered_to_the_agent_only_where_a_person_let_it_pre_approve(): void
    {
        Queue::fake([PreapproveInquiryAutomatically::class]);
        $this->fakeChannex();
        $this->app->make(ChannelPuller::class)->pull($this->account);

        Queue::assertNotPushed(PreapproveInquiryAutomatically::class);

        Reservation::query()->delete();
        $property = $this->grey->property;
        $property->forceFill(['settings' => [...($property->settings ?? []), 'agent' => [
            InquiryAutoApproval::ENABLED => true,
            InquiryAutoApproval::SINCE => now()->subDay()->toIso8601String(),
        ]]])->save();
        $this->app->make(ChannelPuller::class)->pull($this->account->fresh(), full: true);

        $inquiry = Reservation::query()->where('external_reservation_id', 'inquiry:'.self::EVENT)->firstOrFail();
        Queue::assertPushed(PreapproveInquiryAutomatically::class, fn (PreapproveInquiryAutomatically $job): bool => $job->reservationId === $inquiry->getKey());
    }

    public function test_an_inquiry_that_becomes_a_booking_stays_one_reservation(): void
    {
        $this->fakeChannex();
        $this->app->make(ChannelPuller::class)->pull($this->account);
        $inquiry = Reservation::query()->firstOrFail();

        // Delicia books the dates she asked about.
        $this->fakeChannex(revisions: [$this->revision()]);
        $this->app->make(ChannelPuller::class)->pull($this->account->fresh());

        $this->assertSame(1, Reservation::query()->count());
        $booking = Reservation::query()->firstOrFail();
        $this->assertSame($inquiry->getKey(), $booking->getKey());
        $this->assertSame(ReservationStatus::Confirmed, $booking->status);
        $this->assertSame('HMDELICIA1', $booking->external_confirmation_code);
        $this->assertSame(30, ReservationNight::query()->where('reservation_id', $booking->getKey())->count());
        $this->assertSame($booking->getKey(), Conversation::query()->firstOrFail()->reservation_id);
    }

    public function test_an_inquiry_already_booked_is_not_brought_back_as_a_second_reservation(): void
    {
        $this->fakeChannex(revisions: [$this->revision()]);

        $this->app->make(ChannelPuller::class)->pull($this->account);
        $this->app->make(ChannelPuller::class)->pull($this->account->fresh(), full: true);

        $this->assertSame(1, Reservation::query()->count());
        $this->assertSame(ReservationStatus::Confirmed, Reservation::query()->firstOrFail()->status);
    }

    public function test_an_inquiry_whose_stay_is_over_is_left_out(): void
    {
        $this->fakeChannex(checkIn: now()->subDays(40)->toDateString(), checkOut: now()->subDays(10)->toDateString());

        $this->app->make(ChannelPuller::class)->pull($this->account);

        $this->assertSame(0, Reservation::query()->count());
    }

    public function test_a_chat_new_here_is_read_in_full_though_older_than_the_last_pull(): void
    {
        // Pulled before, so this pull only looks back a day; the inquiry's
        // last message is three days old, and was dropped when it was new.
        $this->account->forceFill(['last_synced_at' => now()->subHour()])->save();
        $this->fakeChannex(lastMessageAt: now()->subDays(3));

        $this->app->make(ChannelPuller::class)->pull($this->account->fresh());

        $conversation = Conversation::query()->where('external_thread_id', self::THREAD)->firstOrFail();
        $this->assertSame(2, $conversation->messages()->count());
        $this->assertSame(Message::INBOUND, $conversation->messages()->orderBy('sent_at')->firstOrFail()->direction);
    }

    // ------------------------------------------------------------------

    /*
     * Inquiries and pre-approvals Habitat could not place before arrive with
     * this change, some a day or more old. They are imported so they can be
     * seen, and nothing is done with them: no automatic reply, no Needs help
     * flag, no notification. Only what arrives after go-live is acted on.
     */
    public function test_a_thread_from_before_go_live_is_shown_and_nothing_is_done_with_it(): void
    {
        Queue::fake([ReplyToGuestAutomatically::class]);
        $this->replyAutomaticallySince(now()->subDays(3));
        $this->goLiveAt(now()->subMinutes(30));
        $this->guestLast = true;
        $this->fakeChannex(status: 'pre_approved', lastMessageAt: now()->subHours(6));

        $this->app->make(ChannelPuller::class)->pull($this->account);

        // Visible: the pre-approval, its guest and the guest's message.
        $reservation = Reservation::query()->where('external_reservation_id', 'inquiry:'.self::EVENT)->firstOrFail();
        $this->assertSame(ReservationStatus::PreApproved, $reservation->status);
        $conversation = Conversation::query()->where('external_thread_id', self::THREAD)->firstOrFail();
        $this->assertSame($reservation->getKey(), $conversation->reservation_id);
        $this->assertSame(['Is the Grey room free in January?'], $conversation->messages()->pluck('body')->all());

        // And left alone.
        Queue::assertNotPushed(ReplyToGuestAutomatically::class);
        $this->assertNull($conversation->needs_human_at);
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_a_message_after_go_live_is_acted_on_as_before(): void
    {
        Queue::fake([ReplyToGuestAutomatically::class]);
        $this->replyAutomaticallySince(now()->subDays(3));
        $this->goLiveAt(now()->subHour());
        $this->guestLast = true;
        $this->fakeChannex(lastMessageAt: now()->subMinutes(2));

        $this->app->make(ChannelPuller::class)->pull($this->account);

        Queue::assertPushed(ReplyToGuestAutomatically::class, 1);
    }

    public function test_with_go_live_not_yet_recorded_nothing_already_written_is_acted_on(): void
    {
        Queue::fake([ReplyToGuestAutomatically::class]);
        $this->replyAutomaticallySince(now()->subDays(3));
        // A worker can run the new code a moment before the deploy records
        // go-live. Then only what arrives from now on counts.
        DB::table('platform_settings')->where('key', 'channels.act_on_messages_from')->delete();
        $this->guestLast = true;
        $this->fakeChannex(lastMessageAt: now()->subMinutes(2));

        $this->app->make(ChannelPuller::class)->pull($this->account);

        Queue::assertNotPushed(ReplyToGuestAutomatically::class);
    }

    private function goLiveAt(\DateTimeInterface $at): void
    {
        DB::table('platform_settings')->updateOrInsert(
            ['key' => 'channels.act_on_messages_from'],
            ['value' => json_encode(['value' => CarbonImmutable::instance($at)->toIso8601String()]), 'updated_at' => now(), 'created_at' => now()],
        );
    }

    private function replyAutomaticallySince(\DateTimeInterface $since): void
    {
        $property = $this->grey->property;
        $this->actingAsUser($this->createUser($this->organization), $this->organization);
        app(AgentBriefStore::class)->save($property, ['enabled' => true, 'automatic_guest_replies' => true, 'auto_send' => ['amenity'], 'may_do' => ['send_message']]);

        $settings = $property->fresh()->settings;
        $settings['agent']['automatic_replies_since'] = CarbonImmutable::instance($since)->toIso8601String();
        $property->forceFill(['settings' => $settings])->save();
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
     * Channex as it answered for Delicia's inquiry: no booking, the thread
     * pointing at the live feed's inquiry event, which names the room.
     *
     * @param  list<array<string, mixed>>  $revisions
     */
    private function fakeChannex(
        string $status = 'active',
        array $revisions = [],
        ?string $checkIn = null,
        ?string $checkOut = null,
        ?\DateTimeInterface $lastMessageAt = null,
    ): void {
        // What Channex holds now. A later call changes it; the fake is set
        // once, because the client keeps the first answer it was given.
        $this->event = $this->event($status, $checkIn ?? now()->addDays(25)->toDateString(), $checkOut ?? now()->addDays(55)->toDateString());
        $this->revisions = $revisions;
        $this->lastMessageAt = CarbonImmutable::instance($lastMessageAt ?? now()->subHour());

        if ($this->faked) {
            return;
        }
        $this->faked = true;

        $empty = Http::response($this->page([]));
        $stamp = fn (CarbonImmutable $at): string => $at->utc()->format('Y-m-d\TH:i:s.u');

        Http::fake([
            '*/message_threads/'.self::THREAD.'/messages*' => fn (Request $request) => $request->method() === 'POST'
                ? Http::response(['data' => ['type' => 'message', 'id' => 'sent-1', 'attributes' => ['message' => 'January is free.', 'sender' => 'property']]])
                : Http::response($this->page($this->guestLast
                    ? [$this->message('m-1', 'Is the Grey room free in January?', 'guest', $stamp($this->lastMessageAt))]
                    : [
                        $this->message('m-1', 'How long can a guest stay?', 'guest', $stamp($this->lastMessageAt->subHours(16))),
                        $this->message('m-2', 'There is no maximum stay.', 'property', $stamp($this->lastMessageAt)),
                    ])),
            '*/message_threads*' => fn () => Http::response($this->page([[
                'type' => 'message_thread',
                'id' => self::THREAD,
                'attributes' => [
                    'title' => 'Delicia',
                    'is_closed' => false,
                    'provider' => 'AirBNB',
                    'message_count' => $this->guestLast ? 1 : 2,
                    'last_message_received_at' => $stamp($this->lastMessageAt),
                    'meta' => ['listing_id' => '1745052372130400264', 'reservation_live_feed_event_id' => self::EVENT],
                ],
                'relationships' => [
                    'property' => ['data' => ['id' => self::PROPERTY, 'type' => 'property']],
                    'channel' => ['data' => ['id' => '548feb4d-9c5e-47ad-9451-0a8e9bdaa7b9', 'type' => 'channel']],
                ],
            ]])),
            '*/live_feed/'.self::EVENT => fn () => Http::response(['data' => $this->event]),
            '*/live_feed?*' => fn (Request $request) => str_contains(urldecode($request->url()), 'filter[event]=inquiry')
                ? Http::response($this->page([$this->event]))
                : $empty,
            '*/booking_revisions/feed*' => fn () => Http::response($this->page($this->revisions)),
            '*/api/v1/booking_revisions?*' => $empty,
            '*/ack' => Http::response(['meta' => ['message' => 'Success']]),
            '*/properties*' => $empty,
            '*/room_types*' => $empty,
            '*/rate_plans*' => $empty,
            '*/restrictions*' => Http::response(['data' => []]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function event(string $status, string $checkIn, string $checkOut): array
    {
        return [
            'type' => 'live_feed_event',
            'id' => self::EVENT,
            'attributes' => [
                'event' => 'inquiry',
                'inserted_at' => now()->subDay()->utc()->format('Y-m-d\TH:i:s.u'),
                'property_id' => self::PROPERTY,
                'channel_id' => '548feb4d-9c5e-47ad-9451-0a8e9bdaa7b9',
                'payload' => [
                    'status' => $status,
                    'message_thread_id' => self::THREAD,
                    'booking_details' => [
                        'checkin_date' => $checkIn,
                        'checkout_date' => $checkOut,
                        'currency' => 'CAD',
                        'guest_name' => $this->eventNamesGuest ? 'Delicia' : null,
                        'listing_id' => '1745052372130400264',
                        'listing_name' => 'Grey Private Room',
                        'nights' => 30,
                        'number_of_adults' => 1,
                        'number_of_children' => 0,
                        'number_of_guests' => 1,
                        'number_of_infants' => 0,
                        'number_of_pets' => 0,
                        'payout_amount' => '811.20',
                        'property_id' => self::PROPERTY,
                        'room_type_id' => self::GREY,
                    ],
                ],
            ],
        ];
    }

    /**
     * Delicia's booking of the dates she asked about.
     *
     * @return array<string, mixed>
     */
    private function revision(): array
    {
        return [
            'type' => 'booking_revision',
            'id' => 'rev-d1',
            'attributes' => [
                'id' => 'rev-d1',
                'booking_id' => 'b0000000-0000-4000-8000-0000000000d1',
                'property_id' => self::PROPERTY,
                'ota_reservation_code' => 'HMDELICIA1',
                'ota_name' => 'AirBNB',
                'status' => 'new',
                'arrival_date' => now()->addDays(25)->toDateString(),
                'departure_date' => now()->addDays(55)->toDateString(),
                'amount' => '900.00',
                'currency' => 'CAD',
                'customer' => ['name' => 'Delicia', 'surname' => 'Smith'],
                'rooms' => [['room_type_id' => self::GREY]],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function message(string $id, string $text, string $sender, string $at): array
    {
        return [
            'type' => 'message',
            'id' => $id,
            'attributes' => ['message' => $text, 'attachments' => [], 'sender' => $sender, 'inserted_at' => $at, 'updated_at' => $at],
            'relationships' => ['message_thread' => ['data' => ['id' => self::THREAD, 'type' => 'message_thread']]],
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
}
