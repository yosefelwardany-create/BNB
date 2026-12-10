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
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Organization\Models\Organization;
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
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The guest's own words behind each topic, so the thread can mark them.
 *
 * A topic chip says "Complaint"; staff then had to read the whole thread to
 * find where. Classifying now records which guest message, and where in it,
 * the words that filed the thread are: from the word rules, the match; from
 * the AI, its quote, kept only when the guest really wrote it. They travel
 * with the opened thread, never with the list.
 *
 * Every guest here is invented; nothing is sent to anyone.
 */
class TopicEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Listing $listing;

    private User $staff;

    private ConversationService $conversations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'CAD']);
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
    // From the word rules
    // -----------------------------------------------------------------------

    public function test_each_topic_points_at_its_words_in_the_newest_guest_message_that_has_them(): void
    {
        $thread = $this->conversations->forReservation($this->book('Marta'));
        $this->guestSays($thread, 'Hi! The towels were dirty.', '-3 hours');
        $this->staffSays($thread, 'So sorry. We will refund the cleaning fee.', '-2 hours');
        // Accented letters before the words: positions are characters, not bytes.
        $latest = $this->guestSays($thread, 'Olá — the kitchen is DIRTY too, and I would like a refund.', '-1 hour');

        $classified = $thread->fresh();
        $evidence = $classified->topic_evidence;

        $this->assertSame(['money_claim', 'complaint', 'review_risk'], $classified->topics);

        // The newest guest message with the words, not the first one, and
        // never the staff reply that also says "refund".
        $this->assertSame($latest->getKey(), $evidence['complaint']['message_id']);
        $this->assertSame('DIRTY', $evidence['complaint']['text']);
        $this->assertSame(mb_strpos($latest->body, 'DIRTY'), $evidence['complaint']['start']);
        $this->assertSame(5, $evidence['complaint']['length']);
        $this->assertSame('DIRTY', mb_substr($latest->body, $evidence['complaint']['start'], $evidence['complaint']['length']));
        $this->assertSame('Mentions dirty', $classified->topic_reasons['complaint']);

        $this->assertSame($latest->getKey(), $evidence['money_claim']['message_id']);
        $this->assertSame('refund', mb_substr($latest->body, $evidence['money_claim']['start'], $evidence['money_claim']['length']));

        // A review at risk because of the complaint points at the complaint.
        $this->assertSame('Complaint about the stay', $classified->topic_reasons['review_risk']);
        $this->assertSame($evidence['complaint'], $evidence['review_risk']);
    }

    public function test_the_reason_names_the_rule_and_the_mark_points_at_those_words(): void
    {
        // "partial refund" is the more specific rule; the guest wrote it in
        // the older message, so that is where the mark goes.
        $thread = $this->conversations->forReservation($this->book('Marta'));
        $older = $this->guestSays($thread, 'We would like a partial refund.', '-2 hours');
        $this->guestSays($thread, 'Any news on the refund?', '-1 hour');

        $classified = $thread->fresh();

        $this->assertSame('Mentions partial refund', $classified->topic_reasons['money_claim']);
        $this->assertSame($older->getKey(), $classified->topic_evidence['money_claim']['message_id']);
        $this->assertSame('partial refund', $classified->topic_evidence['money_claim']['text']);
    }

    public function test_a_review_risk_from_a_low_rating_points_at_no_words_and_says_what_it_rests_on(): void
    {
        $reservation = $this->book('Marta');
        $this->review($reservation, 3);
        $thread = $this->conversations->forReservation($reservation);
        $this->guestSays($thread, 'Thank you for everything.');

        $topics = collect($this->asStaff()->getJson("/api/v1/conversations/{$thread->getKey()}")
            ->assertOk()->json('data.topics'))->keyBy('key');

        $this->assertSame('Rated 3/5', $topics['review_risk']['reason']);
        $this->assertNull($topics['review_risk']['evidence']);
        $this->assertSame(['review_risk' => null], $thread->fresh()->topic_evidence);
    }

    public function test_the_words_come_with_the_opened_thread_and_never_with_the_list(): void
    {
        $thread = $this->conversations->forReservation($this->book('Marta'));
        $message = $this->guestSays($thread, 'We are locked out!');

        $topics = $this->asStaff()->getJson("/api/v1/conversations/{$thread->getKey()}")->assertOk()->json('data.topics');

        $this->assertSame([
            'message_id' => $message->getKey(),
            'start' => 7,
            'length' => 10,
            'text' => 'locked out',
            'kind' => 'words',
        ], $topics[0]['evidence']);

        $row = $this->getJson('/api/v1/conversations')->assertOk()->json('data.0');

        $this->assertSame('check_in_issue', $row['topics'][0]['key']);
        $this->assertArrayNotHasKey('evidence', $row['topics'][0]);
    }

    // -----------------------------------------------------------------------
    // From the AI
    // -----------------------------------------------------------------------

    public function test_the_ai_is_asked_for_the_words_and_its_quote_is_kept_when_the_guest_wrote_it(): void
    {
        $ai = $this->liveAi(new AIClassification(
            intent: 'complaint', urgency: 'high', sentiment: 'negative', confidence: 0.9,
            // Different case, and wrapped in quotation marks: still the guest's words.
            quote: '"NOTHING like the photos"',
        ));

        $thread = $this->conversations->forReservation($this->book('Marta'));
        $message = $this->guestSays($thread, 'Honestly the view is nothing like the photos.');

        $classified = $thread->fresh();

        $this->assertTrue($ai->contexts[0]->quoteEvidence, 'Filing a thread asks the AI for the words.');
        $this->assertSame(['complaint', 'review_risk'], $classified->topics);
        $this->assertSame('Read by AI as a complaint', $classified->topic_reasons['complaint']);
        // Equal, not identical: the database keeps a JSON object's keys in its own order.
        $this->assertEquals([
            'message_id' => $message->getKey(),
            'start' => mb_strpos($message->body, 'nothing'),
            'length' => 23,
            'text' => 'nothing like the photos',
        ], $classified->topic_evidence['complaint']);
        $this->assertSame($classified->topic_evidence['complaint'], $classified->topic_evidence['review_risk']);
    }

    public function test_a_quote_the_guest_never_wrote_is_dropped_and_the_topic_still_shows(): void
    {
        $this->liveAi(new AIClassification(
            intent: 'complaint', urgency: 'high', sentiment: 'negative', confidence: 0.9,
            quote: 'the balcony was filthy',
        ));

        $thread = $this->conversations->forReservation($this->book('Marta'));
        $this->guestSays($thread, 'Honestly the view is nothing like the photos.');

        $classified = $thread->fresh();

        $this->assertSame(['complaint', 'review_risk'], $classified->topics);
        $this->assertSame(['complaint' => null, 'review_risk' => null], $classified->topic_evidence);

        // The real registry again, for the property on the thread's page.
        $this->app->forgetInstance(AIProviderRegistry::class);
        $topics = collect($this->asStaff()->getJson("/api/v1/conversations/{$thread->getKey()}")
            ->assertOk()->json('data.topics'))->keyBy('key');

        $this->assertNull($topics['complaint']['evidence']);
        $this->assertSame('Read by AI as a complaint', $topics['complaint']['reason']);
    }

    // -----------------------------------------------------------------------
    // The backfill
    // -----------------------------------------------------------------------

    public function test_the_backfill_marks_threads_filed_before_without_filing_them_again_and_is_safe_to_rerun(): void
    {
        $byRules = $this->conversations->forReservation($this->book('Marta'));
        $message = $this->guestSays($byRules, 'The shower is broken.');
        $byAi = $this->conversations->forReservation($this->book('Tomas'));
        $this->guestSays($byAi, 'The view is nothing like the photos.');
        $quiet = $this->conversations->forReservation($this->book('Ines'));
        $this->guestSays($quiet, 'See you soon.');

        // As they were before the words were kept.
        $byRules->fresh()->forceFill(['topic_evidence' => null])->saveQuietly();
        $byAi->fresh()->forceFill([
            'topics' => ['complaint'],
            'topic_reasons' => ['complaint' => 'Read by AI as a complaint'],
            'topic_evidence' => null,
        ])->saveQuietly();
        $classifiedAt = $byAi->fresh()->classified_at;

        $this->artisan('messages:classify-threads --no-ai')
            ->expectsOutputToContain('Classified 0 threads')
            ->expectsOutputToContain('Marked the words behind the topics of 2 threads')
            ->assertSuccessful();

        $rules = $byRules->fresh();
        $this->assertSame(['complaint', 'review_risk'], $rules->topics);
        $this->assertSame($message->getKey(), $rules->topic_evidence['complaint']['message_id']);
        $this->assertSame('broken', $rules->topic_evidence['complaint']['text']);

        // Not filed again: the AI's topic is kept, with nothing to point at
        // until the AI may be asked.
        $ai = $byAi->fresh();
        $this->assertSame(['complaint'], $ai->topics);
        $this->assertSame('Read by AI as a complaint', $ai->topic_reasons['complaint']);
        $this->assertSame(['complaint' => null], $ai->topic_evidence);
        $this->assertEquals($classifiedAt, $ai->classified_at);
        $this->assertNull($quiet->fresh()->topic_evidence);

        // Everything looked at: nothing to do.
        $this->artisan('messages:classify-threads --no-ai')
            ->expectsOutputToContain('Classified 0 threads')
            ->expectsOutputToContain('Marked the words behind the topics of 0 threads')
            ->assertSuccessful();
        $this->assertSame($rules->topic_evidence, $byRules->fresh()->topic_evidence);
    }

    public function test_the_backfill_asks_the_ai_only_for_a_topic_the_ai_filed(): void
    {
        $byRules = $this->conversations->forReservation($this->book('Marta'));
        $this->guestSays($byRules, 'The shower is broken.');
        $byAi = $this->conversations->forReservation($this->book('Tomas'));
        $message = $this->guestSays($byAi, 'The view is nothing like the photos.');
        $byRules->fresh()->forceFill(['topic_evidence' => null])->saveQuietly();
        $byAi->fresh()->forceFill([
            'topics' => ['complaint'],
            'topic_reasons' => ['complaint' => 'Read by AI as a complaint'],
            'topic_evidence' => null,
        ])->saveQuietly();

        $ai = $this->liveAi(new AIClassification(
            intent: 'complaint', urgency: 'normal', sentiment: 'negative', confidence: 0.8,
            quote: 'nothing like the photos',
        ));

        $this->artisan('messages:classify-threads')
            ->expectsOutputToContain('Marked the words behind the topics of 2 threads')
            ->assertSuccessful();

        $this->assertSame(1, $ai->calls, 'The rules answered for the other thread.');
        $this->assertSame(['complaint'], $byAi->fresh()->topics);
        $this->assertSame($message->getKey(), $byAi->fresh()->topic_evidence['complaint']['message_id']);
        $this->assertSame('nothing like the photos', $byAi->fresh()->topic_evidence['complaint']['text']);

        $this->artisan('messages:classify-threads')
            ->expectsOutputToContain('Marked the words behind the topics of 0 threads')
            ->assertSuccessful();
        $this->assertSame(1, $ai->calls);
    }

    public function test_the_backfill_records_words_for_threads_it_files(): void
    {
        Queue::fake([ClassifyConversation::class]);
        $thread = $this->conversations->forReservation($this->book('Marta'));
        $message = $this->guestSays($thread, 'Could we stay one more night?');

        $this->artisan('messages:classify-threads')->expectsOutputToContain('Classified 1 threads')->assertSuccessful();

        $this->assertSame($message->getKey(), $thread->fresh()->topic_evidence['change_request']['message_id']);
        $this->assertSame('one more night', $thread->fresh()->topic_evidence['change_request']['text']);
    }

    // -----------------------------------------------------------------------

    private function asStaff(): static
    {
        return $this->actingAsUser($this->staff, $this->organization);
    }

    private function guestSays(Conversation $thread, string $body, ?string $when = null): Message
    {
        if ($when !== null) {
            CarbonImmutable::setTestNow(CarbonImmutable::now()->modify($when));
        }

        $message = $this->conversations->recordInbound($thread->fresh(), ['body' => $body]);
        CarbonImmutable::setTestNow();

        return $message;
    }

    private function staffSays(Conversation $thread, string $body, string $when): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->modify($when));
        $this->conversations->send($thread->fresh(), ['body' => $body]);
        CarbonImmutable::setTestNow();
    }

    private function review(Reservation $reservation, int $rating): Review
    {
        return Review::query()->forceCreate([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->listing->property_id,
            'reservation_id' => $reservation->getKey(),
            'guest_id' => $reservation->guest_id,
            'source' => 'manual',
            'external_id' => 'rev-'.$reservation->getKey(),
            'direction' => Review::GUEST_TO_HOST,
            'rating' => $rating,
            'rating_scale' => 5,
            'public_comment' => 'Fine.',
            'status' => Review::PUBLISHED,
            'submitted_at' => now(),
        ]);
    }

    private function book(string $first): Reservation
    {
        static $offset = 20;
        $start = CarbonImmutable::now()->startOfDay()->addDays($offset += 5);

        return $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $this->listing,
            checkIn: $start,
            checkOut: $start->addDays(3),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: [
                'first_name' => $first,
                'last_name' => 'Example',
                'email' => mb_strtolower($first).'@example.test',
            ],
            bookedAt: CarbonImmutable::now(),
        ));
    }

    /** A live AI that answers every thread with the given judgement, and keeps what it was asked. */
    private function liveAi(AIClassification $answer): object
    {
        $ai = new class($answer) extends EchoAIProvider
        {
            public int $calls = 0;

            /** @var list<AIMessageContext> */
            public array $contexts = [];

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
                $this->contexts[] = $context;

                return $this->answer;
            }
        };

        $this->mock(AIProviderRegistry::class, fn ($mock) => $mock->shouldReceive('default')->andReturn($ai));

        return $ai;
    }
}
