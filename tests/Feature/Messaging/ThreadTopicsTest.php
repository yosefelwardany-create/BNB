<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Integrations\DataObjects\AIClassification;
use App\Domain\Integrations\DataObjects\AIMessageContext;
use App\Domain\Integrations\Providers\AI\EchoAIProvider;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Jobs\ClassifyConversation;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The inbox in Airbnb's order, and threads filed by what they are about.
 *
 * The inbox used to put the guest who had waited longest on top, so a thread
 * nobody had answered for 169 days sat above today's messages. Newest
 * activity is on top now, and "waiting longest" is a sort staff can choose.
 *
 * Threads are filed under money claim, complaint, check-in issue, extension
 * or change, and review risk by what the guest wrote, with the words that
 * put them there, so staff can see why and trust the filter.
 */
class ThreadTopicsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Listing $listing;

    private User $staff;

    private ConversationService $conversations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'CAD', 'timezone' => 'America/Toronto']);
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

    // -----------------------------------------------------------------------
    // Order
    // -----------------------------------------------------------------------

    public function test_the_newest_message_is_on_top_whatever_was_read_or_answered(): void
    {
        $old = $this->thread('Ana', 'Is parking free?', CarbonImmutable::now()->subDays(169));
        $answered = $this->thread('Bea', 'Thanks!', CarbonImmutable::now()->subDays(2));
        $this->replyAt($answered, CarbonImmutable::now()->subDays(2)->addMinute());
        $newest = $this->thread('Cris', 'We just landed.', CarbonImmutable::now()->subHour());

        $ids = $this->asStaff()->getJson('/api/v1/conversations')->assertOk()->json('data.*.id');

        $this->assertSame([$newest->getKey(), $answered->getKey(), $old->getKey()], $ids);
    }

    public function test_waiting_longest_oldest_and_unread_first_are_sorts_staff_choose(): void
    {
        $old = $this->thread('Ana', 'Is parking free?', CarbonImmutable::now()->subDays(169));
        $answered = $this->thread('Bea', 'Thanks!', CarbonImmutable::now()->subDays(2));
        $this->replyAt($answered, CarbonImmutable::now()->subDays(2)->addMinute());
        $this->conversations->markRead($answered->fresh());
        $newest = $this->thread('Cris', 'We just landed.', CarbonImmutable::now()->subHour());

        $this->asStaff();
        $this->assertSame([$old->getKey(), $newest->getKey(), $answered->getKey()], $this->getJson('/api/v1/conversations?sort=waiting')->json('data.*.id'));
        $this->assertSame([$old->getKey(), $answered->getKey(), $newest->getKey()], $this->getJson('/api/v1/conversations?sort=oldest')->json('data.*.id'));
        $this->assertSame([$newest->getKey(), $old->getKey(), $answered->getKey()], $this->getJson('/api/v1/conversations?sort=unread')->json('data.*.id'));
    }

    // -----------------------------------------------------------------------
    // Rules
    // -----------------------------------------------------------------------

    public function test_a_guest_asking_for_money_back_is_a_money_claim_with_the_reason_shown(): void
    {
        $thread = $this->thread('Ana', 'The flat was dirty when we arrived. I would like a partial refund please.');

        $row = $this->asStaff()->getJson('/api/v1/conversations?filter=money_claim')->assertOk()->json('data.0');

        $this->assertSame($thread->getKey(), $row['id']);
        $topics = collect($row['topics'])->keyBy('key');
        $this->assertSame('Mentions partial refund', $topics['money_claim']['reason']);
        $this->assertSame('Mentions dirty', $topics['complaint']['reason']);
        $this->assertSame('Money claim', $topics['money_claim']['label']);
        // A booked stay with a complaint is a review at risk.
        $this->assertSame('Complaint about the stay', $topics['review_risk']['reason']);
    }

    public function test_only_what_the_guest_wrote_counts(): void
    {
        $thread = $this->thread('Ana', 'What time is check-out?');
        $this->conversations->send($thread, ['body' => 'Eleven. If anything was damaged we would refund the deposit, of course.']);

        $this->assertSame([], $this->classified($thread)->topics);
    }

    public function test_check_in_problems_and_change_requests_are_found(): void
    {
        $locked = $this->thread('Ana', 'Hi, we are locked out, the code does not work!');
        $extend = $this->thread('Bea', 'Could we stay one more night? Loving it.');

        $this->assertSame(['check_in_issue'], $this->classified($locked)->topics);
        $this->assertSame('Mentions locked out', $this->classified($locked)->topic_reasons['check_in_issue']);
        $this->assertSame(['change_request'], $this->classified($extend)->topics);
        $this->assertSame('Mentions one more night', $this->classified($extend)->topic_reasons['change_request']);
    }

    public function test_an_unhappy_tone_on_a_stay_is_a_review_risk(): void
    {
        $thread = $this->thread('Ana', 'Honestly quite disappointed with the view.');

        $this->assertSame(['review_risk'], $this->classified($thread)->topics);
        $this->assertSame('Unhappy tone: mentions disappointed', $this->classified($thread)->topic_reasons['review_risk']);
    }

    public function test_a_word_inside_another_word_is_not_a_match(): void
    {
        // "codeine" is not a door code; "keyboard" is not a key.
        $thread = $this->thread('Ana', 'Is there a pharmacy for codeine? And a keyboard I could borrow?');

        $this->assertSame([], $this->classified($thread)->topics);
    }

    // -----------------------------------------------------------------------
    // The AI, for what the rules cannot see
    // -----------------------------------------------------------------------

    public function test_the_ai_files_what_no_rule_finds_and_says_so(): void
    {
        $this->liveAi(new AIClassification(intent: 'complaint', urgency: 'high', sentiment: 'negative', confidence: 0.9));

        $thread = $this->thread('Ana', 'The view from the balcony is nothing like the photos.');
        $classified = $this->classified($thread);

        $this->assertSame(['complaint', 'review_risk'], $classified->topics);
        $this->assertSame('Read by AI as a complaint', $classified->topic_reasons['complaint']);
    }

    public function test_the_ai_is_not_asked_when_a_rule_already_decided(): void
    {
        $ai = $this->liveAi(new AIClassification(intent: 'other', urgency: 'low', sentiment: 'neutral', confidence: 0.9));

        $this->classified($this->thread('Ana', 'We would like a refund.'));

        $this->assertSame(0, $ai->calls);
    }

    // -----------------------------------------------------------------------
    // When it runs
    // -----------------------------------------------------------------------

    public function test_a_new_guest_message_is_classified_in_the_background(): void
    {
        Queue::fake([ClassifyConversation::class]);

        $thread = $this->thread('Ana', 'I want a refund.');

        Queue::assertPushed(ClassifyConversation::class, fn (ClassifyConversation $job) => $job->conversationId === $thread->getKey());
        $this->assertNull($thread->fresh()->classified_at);
    }

    public function test_imported_messages_are_classified_too_and_nothing_else_happens(): void
    {
        // A thread from before go-live: imported without events or replies.
        $thread = $this->conversations->forReservation($this->book('Ana'));
        $this->conversations->recordInbound($thread, ['body' => 'The heating is broken and I want compensation.'], dispatchEvent: false, allowAutomaticReply: false);

        $fresh = $thread->fresh();
        $this->assertSame(['money_claim', 'complaint', 'review_risk'], $fresh->topics);
        // Filing is not flagging: no hand-off, no notification.
        $this->assertNull($fresh->needs_human_at);
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_the_backfill_files_existing_threads_and_is_safe_to_run_again(): void
    {
        Queue::fake([ClassifyConversation::class]);
        $claim = $this->thread('Ana', 'Can I get my deposit back?');
        $quiet = $this->thread('Bea', 'See you soon.');

        $this->artisan('messages:classify-threads')->expectsOutputToContain('Classified 2 threads; 1 filed')->assertSuccessful();
        $this->assertSame(['money_claim'], $claim->fresh()->topics);
        $this->assertSame([], $quiet->fresh()->topics);

        // Nothing new since: nothing to do.
        $this->artisan('messages:classify-threads')->expectsOutputToContain('Classified 0 threads')->assertSuccessful();
        $this->artisan('messages:classify-threads --force')->expectsOutputToContain('Classified 2 threads')->assertSuccessful();
    }

    // -----------------------------------------------------------------------
    // Filters and counts
    // -----------------------------------------------------------------------

    public function test_a_topic_filter_leaves_out_threads_filed_away(): void
    {
        $open = $this->thread('Ana', 'I want a refund.');
        $settled = $this->thread('Bea', 'I want a refund too.');
        $this->conversations->archive($settled);

        $ids = $this->asStaff()->getJson('/api/v1/conversations?filter=money_claim')->json('data.*.id');

        $this->assertSame([$open->getKey()], $ids);
        $this->assertSame(1, $this->getJson('/api/v1/conversations/summary')->json('data.money_claim'));
    }

    public function test_inquiries_are_read_from_the_reservation_not_the_words(): void
    {
        $inquiry = $this->thread('Ana', 'Is the Grey room free in January?', null, ReservationStatus::Inquiry);
        $this->thread('Bea', 'Is the Grey room free in January?');

        $this->asStaff();
        $this->assertSame([$inquiry->getKey()], $this->getJson('/api/v1/conversations?filter=inquiry')->json('data.*.id'));
        $this->assertSame(1, $this->getJson('/api/v1/conversations/summary')->json('data.inquiry'));

        // Booked: no longer an inquiry, with nothing to reclassify.
        $inquiry->reservation->forceFill(['status' => ReservationStatus::Confirmed])->save();
        $this->assertSame([], $this->getJson('/api/v1/conversations?filter=inquiry')->json('data'));
    }

    public function test_property_and_day_range_narrow_the_list_on_the_account_clock(): void
    {
        $other = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'currency' => 'CAD'])->getKey(),
            'currency' => 'CAD',
            'minimum_nights' => 1,
        ]);
        // 02:00 UTC on 3 Dec is still 2 Dec in Toronto.
        $here = $this->thread('Ana', 'Hello', CarbonImmutable::parse('2026-12-03 02:00:00', 'UTC'));
        $there = $this->thread('Bea', 'Hello', CarbonImmutable::parse('2026-12-03 15:00:00', 'UTC'), listing: $other);

        $this->asStaff();
        $this->assertSame('America/Toronto', $this->organization->fresh()->timezone);
        $this->assertSame([$here->getKey(), $there->getKey()], collect($this->getJson('/api/v1/conversations')->json('data'))->sortBy('last_message_at')->pluck('id')->values()->all());
        $this->assertSame([$here->getKey()], $this->getJson('/api/v1/conversations?property_id='.$this->listing->property_id)->json('data.*.id'));
        $this->assertSame([$here->getKey()], $this->getJson('/api/v1/conversations?from=2026-12-02&to=2026-12-02')->json('data.*.id'));
        $this->assertSame([$there->getKey()], $this->getJson('/api/v1/conversations?from=2026-12-03&to=2026-12-03')->json('data.*.id'));
    }

    public function test_the_summary_counts_every_topic_in_one_statement(): void
    {
        $this->thread('Ana', 'We are locked out and want compensation.');
        $this->asStaff();

        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            if (str_contains($query->sql, 'conversations')) {
                $sql[] = $query->sql;
            }
        });

        $summary = $this->getJson('/api/v1/conversations/summary')->assertOk()->json('data');

        $this->assertCount(1, $sql);
        $this->assertSame(1, $summary['money_claim']);
        $this->assertSame(1, $summary['check_in_issue']);
        $this->assertSame(0, $summary['change_request']);
    }

    // -----------------------------------------------------------------------

    private function asStaff(): static
    {
        return $this->actingAsUser($this->staff, $this->organization);
    }

    private function replyAt(Conversation $thread, CarbonImmutable $at): void
    {
        CarbonImmutable::setTestNow($at);
        $this->conversations->send($thread->fresh(), ['body' => 'You are welcome.']);
        CarbonImmutable::setTestNow();
    }

    private function classified(Conversation $thread): Conversation
    {
        return $thread->fresh();
    }

    private function thread(
        string $first,
        string $body,
        ?CarbonImmutable $at = null,
        ReservationStatus $status = ReservationStatus::Confirmed,
        ?Listing $listing = null,
    ): Conversation {
        $thread = $this->conversations->forReservation($this->book($first, status: $status, listing: $listing));

        if ($at !== null) {
            CarbonImmutable::setTestNow($at);
        }

        $this->conversations->recordInbound($thread, ['body' => $body]);
        CarbonImmutable::setTestNow();

        return $thread->fresh();
    }

    private function book(string $first, ReservationStatus $status = ReservationStatus::Confirmed, ?Listing $listing = null): Reservation
    {
        static $offset = 20;
        $start = CarbonImmutable::now()->startOfDay()->addDays($offset += 5);

        return $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing ?? $this->listing,
            checkIn: $start,
            checkOut: $start->addDays(3),
            adults: 2,
            status: $status,
            guestAttributes: [
                'first_name' => $first,
                'last_name' => 'Example',
                'email' => mb_strtolower($first).'@example.test',
            ],
            bookedAt: CarbonImmutable::now(),
        ));
    }

    /** A live AI that answers every thread with the given judgement, and counts. */
    private function liveAi(AIClassification $answer): object
    {
        $ai = new class($answer) extends EchoAIProvider
        {
            public int $calls = 0;

            public function __construct(private readonly AIClassification $answer) {}

            public function key(): string
            {
                return 'claude';
            }

            public function isLive(): bool
            {
                return true;
            }

            public function classify(AIMessageContext $context): AIClassification
            {
                $this->calls++;

                return $this->answer;
            }
        };

        $this->mock(AIProviderRegistry::class, fn ($mock) => $mock->shouldReceive('default')->andReturn($ai));

        return $ai;
    }
}
