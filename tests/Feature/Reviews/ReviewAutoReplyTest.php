<?php

declare(strict_types=1);

namespace Tests\Feature\Reviews;

use App\Domain\Agents\Enums\AgentCapability;
use App\Domain\Agents\Models\AgentAction;
use App\Domain\Agents\Services\ScriptedAIProvider;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Guests\Models\Guest;
use App\Domain\Integrations\DataObjects\AIClassification;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\ThreadTopics;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reviews\Jobs\ConsiderReviewReply;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Models\ReviewReplySetting;
use App\Domain\Reviews\Services\ReviewAutoReplies;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The bot's replies to reviews: Off, Draft for approval, Automatic.
 *
 * Automatic posts on its own only when nothing about the stay looks wrong;
 * each reason something can look wrong has its own test, and each must queue
 * the draft for a person with that reason on it. Every request is faked.
 */
class ReviewAutoReplyTest extends TestCase
{
    use RefreshDatabase;

    private const DRAFT = 'Thank you, Alex, it was a pleasure to host you at Harbour Loft.';

    private Organization $organization;

    private Property $property;

    private User $admin;

    private ChannelAccount $channex;

    private Reservation $reservation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);
        $this->property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Harbour Loft',
        ]);
        $listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
        ]);
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->channex = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'channex',
            'name' => 'Channex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'test-key'],
        ]);

        $guest = Guest::query()->create([
            'organization_id' => $this->organization->getKey(),
            'first_name' => 'Alex',
            'last_name' => 'Example',
            'email' => 'alex@example.test',
        ]);
        $checkIn = CarbonImmutable::today()->subDays(6);
        $this->reservation = Reservation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $listing->getKey(),
            'guest_id' => $guest->getKey(),
            'channel_account_id' => $this->channex->getKey(),
            'external_reservation_id' => 'HMAUTO0001',
            'confirmation_code' => 'T-'.Str::upper(Str::random(8)),
            'status' => 'checked_out',
            'source' => 'airbnb',
            'check_in_date' => $checkIn,
            'check_out_date' => $checkIn->addDays(3),
            'nights' => 3,
            'adults' => 2,
            'currency' => 'EUR',
        ]);

        $this->fakeChannex();
    }

    // ------------------------------------------------------------------
    // The three modes
    // ------------------------------------------------------------------

    public function test_every_property_starts_off_and_off_does_nothing(): void
    {
        $this->liveAi();

        $this->assertSame(ReviewReplySetting::OFF, ReviewReplySetting::modeFor($this->property->getKey()));
        $this->assertSame(0, ReviewReplySetting::query()->count(), 'Nothing switches the bot on by itself.');

        $this->assertNull($this->handle($this->review()));
        $this->assertSame(0, AgentAction::query()->count());
        $this->assertSame(0, $this->posts());

        // Switched off again after being on: nothing either.
        $this->mode(ReviewReplySetting::AUTOMATIC);
        $this->mode(ReviewReplySetting::OFF);
        $this->assertNull($this->handle($this->review('rev-2')));
        $this->assertSame(0, $this->posts());
    }

    public function test_draft_mode_queues_the_reply_for_a_person_and_tells_them(): void
    {
        $this->liveAi();
        $this->mode(ReviewReplySetting::DRAFT);

        $action = $this->handle($this->review());

        $this->assertNotNull($action);
        $this->assertSame(AgentCapability::ReplyToReview, $action->capability);
        $this->assertSame(AgentAction::STATUS_PROPOSED, $action->status);
        $this->assertSame(self::DRAFT, $action->arguments['reply']);
        $this->assertSame(['draft_mode'], array_column($action->arguments['_reasons'], 'code'));
        $this->assertSame(0, $this->posts());

        $notification = Notification::query()->where('type', 'review.reply_waiting')->sole();
        $this->assertSame($this->admin->getKey(), $notification->user_id);
        $this->assertStringContainsString('/reviews?review=', (string) $notification->url);
    }

    public function test_automatic_posts_on_its_own_when_the_stay_had_no_issue(): void
    {
        $this->liveAi();
        $this->mode(ReviewReplySetting::AUTOMATIC);
        // A quiet conversation with the guest, nothing wrong in it.
        $this->conversation();

        $review = $this->review();
        $action = $this->handle($review);

        $this->assertSame(AgentAction::STATUS_EXECUTED, $action->status);
        $this->assertTrue($action->was_autonomous);
        $this->assertSame(1, $this->posts());
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->data() === ['reply' => ['reply' => self::DRAFT]]);

        $fresh = $review->fresh();
        $this->assertSame(Review::REPLY_POSTED, $fresh->reply_status);
        $this->assertSame(self::DRAFT, $fresh->response);
        $this->assertSame('bot', $fresh->metadata['reply_posted_by'] ?? null);
        $this->assertSame(0, Notification::query()->where('type', 'review.reply_waiting')->count());
    }

    public function test_a_new_review_from_the_import_is_offered_to_the_bot_only_when_a_mode_is_on(): void
    {
        Queue::fake();
        $replies = $this->app->make(ReviewAutoReplies::class);

        $replies->consider($this->review());
        Queue::assertNotPushed(ConsiderReviewReply::class);

        $this->mode(ReviewReplySetting::DRAFT);
        $replies->consider($this->review('rev-2'));
        Queue::assertPushed(ConsiderReviewReply::class, fn (ConsiderReviewReply $job): bool => $job->organizationId === $this->organization->getKey());
        Queue::assertPushed(ConsiderReviewReply::class, 1);
    }

    public function test_reviews_left_before_the_bot_was_switched_on_are_not_answered(): void
    {
        $this->liveAi();
        $review = $this->review();
        $this->travel(5)->minutes();
        $this->mode(ReviewReplySetting::AUTOMATIC);

        $this->assertNull($this->handle($review));
        $this->assertSame(0, $this->posts());
    }

    public function test_each_review_is_looked_at_once(): void
    {
        $this->liveAi();
        $this->mode(ReviewReplySetting::DRAFT);
        $review = $this->review();

        $this->assertNotNull($this->handle($review));
        $this->assertNull($this->handle($review));
        $this->assertSame(1, AgentAction::query()->count());
    }

    // ------------------------------------------------------------------
    // Never: hidden, or already answered
    // ------------------------------------------------------------------

    public function test_the_bot_never_answers_a_review_airbnb_is_hiding(): void
    {
        $this->liveAi();
        $this->mode(ReviewReplySetting::AUTOMATIC);

        $this->assertNull($this->handle($this->review('rev-1', ['hidden_on_channel' => true])));
        $this->assertSame(0, AgentAction::query()->count());
        $this->assertSame(0, $this->posts());
    }

    public function test_the_bot_never_answers_a_review_already_replied_to(): void
    {
        $this->liveAi();
        $this->mode(ReviewReplySetting::AUTOMATIC);

        $review = $this->review('rev-1', [
            'response' => 'Answered on Airbnb.',
            'responded_at' => now(),
            'reply_status' => Review::REPLY_POSTED,
            'status' => Review::RESPONDED,
        ]);

        $this->assertNull($this->handle($review));
        $this->assertSame(0, AgentAction::query()->count());
        $this->assertSame(0, $this->posts());
    }

    // ------------------------------------------------------------------
    // Automatic, with an issue: queued, with the reason
    // ------------------------------------------------------------------

    public function test_automatic_queues_a_score_below_nine_out_of_ten(): void
    {
        $this->assertQueuedBecause('low_rating', fn (): Review => $this->review('rev-1', ['rating' => 9, 'rating_value' => 8.8]));
    }

    public function test_automatic_queues_a_score_below_four_and_a_half_out_of_five(): void
    {
        $this->assertQueuedBecause('low_rating', fn (): Review => $this->review('rev-1', ['rating' => 4, 'rating_value' => 4.0, 'rating_scale' => 5]));
    }

    public function test_automatic_queues_wording_that_reads_as_a_complaint(): void
    {
        $this->assertQueuedBecause('negative_text', fn (): Review => $this->review('rev-1', ['public_comment' => 'Great view, but the bathroom was dirty.']));
    }

    public function test_automatic_queues_wording_the_ai_reads_as_negative(): void
    {
        // Nothing on the word lists: only the provider's reading catches it.
        $this->liveAi(sentiment: 'negative');

        $this->assertQueuedBecause('negative_text', fn (): Review => $this->review('rev-1', ['public_comment' => 'We expected more for the price.']), live: false);
    }

    public function test_automatic_queues_a_stay_whose_conversation_was_handed_to_a_person(): void
    {
        $this->assertQueuedBecause('handed_to_person', function (): Review {
            $this->conversation(['needs_human_at' => now()->subDays(3), 'needs_human_reason' => 'Asked about a refund.']);

            return $this->review();
        });
    }

    public function test_automatic_queues_a_stay_where_a_bot_reply_was_held(): void
    {
        $this->assertQueuedBecause('bot_reply_held', function (): Review {
            $this->guestMessage($this->conversation(), 'held');

            return $this->review();
        });
    }

    public function test_automatic_queues_a_stay_where_a_bot_reply_failed(): void
    {
        $this->assertQueuedBecause('bot_reply_failed', function (): Review {
            $this->guestMessage($this->conversation(), 'failed');

            return $this->review();
        });
    }

    public function test_automatic_queues_a_stay_filed_as_a_money_claim(): void
    {
        $this->assertQueuedBecause('money_claim', function (): Review {
            $this->conversation(['topics' => [ThreadTopics::MONEY_CLAIM]]);

            return $this->review();
        });
    }

    public function test_automatic_queues_a_stay_filed_as_a_complaint(): void
    {
        $this->assertQueuedBecause('complaint', function (): Review {
            $this->conversation(['topics' => [ThreadTopics::COMPLAINT]]);

            return $this->review();
        });
    }

    public function test_automatic_queues_a_stay_with_a_refund(): void
    {
        $this->assertQueuedBecause('refund', function (): Review {
            $this->reservation->forceFill(['paid_total' => 30000, 'refunded_total' => 5000])->save();

            return $this->review();
        });
    }

    public function test_automatic_queues_a_stay_the_host_cancelled(): void
    {
        $this->assertQueuedBecause('host_cancelled', function (): Review {
            $this->reservation->forceFill(['status' => 'cancelled', 'cancelled_by' => 'host', 'cancelled_at' => now()])->save();

            return $this->review();
        });
    }

    public function test_automatic_queues_a_stay_tagged_as_an_incident(): void
    {
        $this->assertQueuedBecause('incident', function (): Review {
            $this->reservation->tagWith(['Incident']);

            return $this->review();
        });
    }

    public function test_automatic_queues_a_review_not_linked_to_a_booking(): void
    {
        $this->assertQueuedBecause('no_stay', fn (): Review => $this->review('rev-1', ['reservation_id' => null, 'guest_id' => null]));
    }

    public function test_without_a_live_ai_the_draft_is_a_template_and_waits(): void
    {
        $this->mode(ReviewReplySetting::AUTOMATIC);

        $action = $this->handle($this->review());

        $this->assertSame(AgentAction::STATUS_PROPOSED, $action->status);
        $this->assertContains('no_live_ai', array_column($action->arguments['_reasons'], 'code'));
        $this->assertStringContainsString('Harbour Loft', $action->arguments['reply']);
        $this->assertSame(0, $this->posts());
    }

    public function test_the_reasons_are_shown_on_the_queued_reply(): void
    {
        $this->liveAi();
        $this->mode(ReviewReplySetting::AUTOMATIC);
        $review = $this->review('rev-1', ['rating' => 8, 'rating_value' => 8.0]);
        $this->handle($review);

        $this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/reviews')
            ->assertOk()
            ->assertJsonPath('data.0.auto_reply.is_open', true)
            ->assertJsonPath('data.0.auto_reply.reply', self::DRAFT)
            ->assertJsonPath('data.0.auto_reply.reasons.0.code', 'low_rating')
            ->assertJsonPath('data.0.auto_reply.reasons.0.label', 'Scored 8 out of 10, below 9.');
    }

    // ------------------------------------------------------------------
    // A person decides
    // ------------------------------------------------------------------

    public function test_approval_posts_exactly_the_text_shown_and_only_once(): void
    {
        $this->liveAi();
        $this->mode(ReviewReplySetting::DRAFT);
        $review = $this->review();
        $this->handle($review);

        $edited = 'Thank you, Alex. We are glad the harbour view made the trip.';

        $this->actingAsUser($this->admin, $this->organization)
            ->postJson("/api/v1/reviews/{$review->getKey()}/draft/approve", ['reply' => $edited])
            ->assertOk()
            ->assertJsonPath('data.reply_status', 'posted')
            ->assertJsonPath('data.response', $edited)
            ->assertJsonPath('data.auto_reply.status', AgentAction::STATUS_EXECUTED);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->data() === ['reply' => ['reply' => $edited]]);

        $action = AgentAction::query()->sole();
        $this->assertSame($edited, $action->arguments['reply']);
        $this->assertSame(self::DRAFT, $action->arguments['_drafted']);
        $this->assertSame($this->admin->getKey(), $action->approved_by_id);

        // Pressed again: refused, and nothing more is sent.
        $this->actingAsUser($this->admin, $this->organization)
            ->postJson("/api/v1/reviews/{$review->getKey()}/draft/approve", ['reply' => $edited])
            ->assertStatus(422);

        $this->assertSame(1, $this->posts());
    }

    public function test_an_approval_the_channel_refuses_is_failed_with_the_reason(): void
    {
        $this->liveAi();
        $this->mode(ReviewReplySetting::DRAFT);
        $review = $this->review();
        $this->handle($review);
        $this->fakeChannex(reply: Http::response(['errors' => ['code' => 'validation_error', 'title' => 'Reply is too long']], 422));

        $this->actingAsUser($this->admin, $this->organization)
            ->postJson("/api/v1/reviews/{$review->getKey()}/draft/approve", ['reply' => self::DRAFT])
            ->assertOk()
            ->assertJsonPath('data.reply_status', 'failed')
            ->assertJsonPath('data.response', null)
            ->assertJsonPath('data.auto_reply.status', AgentAction::STATUS_FAILED);
    }

    public function test_turning_a_draft_down_sends_nothing(): void
    {
        $this->liveAi();
        $this->mode(ReviewReplySetting::DRAFT);
        $review = $this->review();
        $this->handle($review);

        $this->actingAsUser($this->admin, $this->organization)
            ->postJson("/api/v1/reviews/{$review->getKey()}/draft/reject", ['because' => 'I will write this one myself.'])
            ->assertOk()
            ->assertJsonPath('data.auto_reply.status', AgentAction::STATUS_REJECTED);

        $this->assertSame(0, $this->posts());
        $this->assertNull($review->fresh()->response);
    }

    public function test_replying_by_hand_closes_the_waiting_draft(): void
    {
        $this->liveAi();
        $this->mode(ReviewReplySetting::DRAFT);
        $review = $this->review();
        $action = $this->handle($review);

        $this->actingAsUser($this->admin, $this->organization)
            ->postJson("/api/v1/reviews/{$review->getKey()}/response", ['response' => 'Written by hand.'])
            ->assertOk()
            ->assertJsonPath('data.reply_status', 'posted');

        $this->assertSame(AgentAction::STATUS_REJECTED, $action->fresh()->status);

        $this->actingAsUser($this->admin, $this->organization)
            ->postJson("/api/v1/reviews/{$review->getKey()}/draft/approve", ['reply' => self::DRAFT])
            ->assertStatus(422);

        $this->assertSame(1, $this->posts());
    }

    // ------------------------------------------------------------------

    /**
     * Automatic, a live AI, and one thing wrong with the stay: the draft
     * waits for a person with that reason, and nothing is posted.
     *
     * @param  callable(): Review  $arrange
     */
    private function assertQueuedBecause(string $code, callable $arrange, bool $live = true): void
    {
        if ($live) {
            $this->liveAi();
        }

        $this->mode(ReviewReplySetting::AUTOMATIC);

        $action = $this->handle($arrange());

        $this->assertNotNull($action, 'The bot did nothing at all.');
        $this->assertSame(AgentAction::STATUS_PROPOSED, $action->status);
        $this->assertFalse($action->was_autonomous);
        $this->assertContains($code, array_column($action->arguments['_reasons'] ?? [], 'code'), json_encode($action->arguments['_reasons'] ?? []));
        $this->assertNotEmpty($action->arguments['queued_because'] ?? null);
        $this->assertSame(0, $this->posts(), 'Posted despite: '.$code);
        $this->assertSame(1, Notification::query()->where('type', 'review.reply_waiting')->count());
    }

    private function handle(Review $review): ?AgentAction
    {
        return $this->app->make(ReviewAutoReplies::class)->handle($review);
    }

    private function mode(string $mode): void
    {
        ReviewReplySetting::choose($this->property, $mode, $this->admin->getKey());
        // Reviews left from now on.
        $this->travel(1)->minutes();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function review(string $id = 'rev-1', array $overrides = []): Review
    {
        return Review::query()->forceCreate($overrides + [
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'reservation_id' => $this->reservation->getKey(),
            'guest_id' => $this->reservation->guest_id,
            'source' => 'channex',
            'external_id' => $id,
            'channel_account_id' => $this->channex->getKey(),
            'ota' => 'airbnb',
            'direction' => Review::GUEST_TO_HOST,
            'rating' => 10,
            'rating_value' => 9.6,
            'rating_scale' => 10,
            'public_comment' => 'Bright flat with a lovely view of the harbour.',
            'status' => Review::PUBLISHED,
            'submitted_at' => now(),
            'metadata' => ['reviewer_name' => 'Alex Example'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function conversation(array $attributes = []): Conversation
    {
        return Conversation::query()->forceCreate($attributes + [
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'reservation_id' => $this->reservation->getKey(),
            'channel' => 'channex',
            'subject' => 'Stay at Harbour Loft',
            'external_thread_id' => 'thread-'.Str::lower(Str::random(6)),
            'status' => 'open',
        ]);
    }

    private function guestMessage(Conversation $conversation, string $automaticReply): void
    {
        $conversation->messages()->create([
            'organization_id' => $this->organization->getKey(),
            'author_type' => 'guest',
            'transport' => 'channel',
            'direction' => 'inbound',
            'body' => 'What time is check-in?',
            'status' => 'received',
            'is_internal_note' => false,
            'metadata' => ['automatic_reply' => ['status' => $automaticReply, 'detail' => 'For the test.']],
        ]);
    }

    /**
     * A live AI that writes {@see DRAFT} and reads reviews with the given
     * sentiment.
     */
    private function liveAi(string $sentiment = 'neutral'): void
    {
        $provider = new class(self::DRAFT, $sentiment) extends ScriptedAIProvider
        {
            public function __construct(string $reply, private readonly string $sentiment)
            {
                parent::__construct($reply);
            }

            public function analyseReview(string $reviewText, ?int $rating = null): AIClassification
            {
                return new AIClassification(
                    intent: 'review',
                    urgency: 'low',
                    sentiment: $this->sentiment,
                    confidence: 0.9,
                    provider: $this->key(),
                );
            }
        };

        $this->app->make(AIProviderRegistry::class)->register('scripted', static fn () => $provider);
        $this->app->make('config')->set('pms.providers.ai', 'scripted');
    }

    /**
     * Channex answering a read of any review (public, not replied) and a
     * reply to it.
     */
    private function fakeChannex(mixed $reply = null): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            '*/api/v1/reviews/*/reply' => $reply ?? Http::response(['data' => ['type' => 'review', 'attributes' => ['is_replied' => true]]]),
            '*/api/v1/reviews/*' => fn (Request $request) => Http::response(['data' => [
                'type' => 'review',
                'id' => basename((string) parse_url($request->url(), PHP_URL_PATH)),
                'attributes' => [
                    'content' => 'Bright flat with a lovely view of the harbour.',
                    'is_hidden' => false,
                    'is_replied' => false,
                    'ota' => 'AirBNB',
                    'overall_score' => 9.6,
                    'reply' => null,
                    'received_at' => now()->format('Y-m-d\TH:i:s.u'),
                ],
            ]]),
        ]);
    }

    private function posts(): int
    {
        return Http::recorded()->filter(fn (array $pair): bool => $pair[0]->method() === 'POST')->count();
    }
}
