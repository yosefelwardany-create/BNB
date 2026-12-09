<?php

declare(strict_types=1);

namespace Tests\Feature\Reviews;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reviews\Exceptions\ReviewReplyRefused;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Services\ReviewService;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Replying to a guest's review on the channel it came from.
 *
 * A reply becomes the response only once the channel accepts it; a review is
 * answered once; a review Airbnb is hiding is not answered at all; and a
 * channel that takes no replies keeps the reply here, saying so. Every
 * request is faked.
 */
class ReviewRepliesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private User $admin;

    private ChannelAccount $channex;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);
        $this->property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Harbour Loft',
        ]);
        Listing::factory()->published()->create([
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

        Http::preventStrayRequests();
    }

    public function test_a_reply_is_posted_to_channex_and_only_then_marked_responded(): void
    {
        $review = $this->review();
        $this->fakeChannex(reply: Http::response(['data' => ['type' => 'review', 'id' => 'rev-1', 'attributes' => ['is_replied' => true, 'reply' => 'Thank you, Alex!']]]));

        $this->actingAsUser($this->admin, $this->organization)
            ->postJson("/api/v1/reviews/{$review->getKey()}/response", ['response' => 'Thank you, Alex!'])
            ->assertOk()
            ->assertJsonPath('data.reply_status', 'posted')
            ->assertJsonPath('data.response', 'Thank you, Alex!')
            ->assertJsonPath('data.posts_to_channel', true)
            ->assertJsonPath('data.reply_note', null);

        // Channex's documented body, exactly.
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/v1/reviews/rev-1/reply')
            && $request->data() === ['reply' => ['reply' => 'Thank you, Alex!']]);

        $fresh = $review->fresh();
        $this->assertSame(Review::RESPONDED, $fresh->status);
        $this->assertNotNull($fresh->reply_posted_at);
        $this->assertSame($this->admin->getKey(), $fresh->responded_by_id);
    }

    public function test_a_refused_reply_is_failed_with_the_reason_and_not_marked_responded(): void
    {
        $review = $this->review();
        $this->fakeChannex(reply: Http::response(['errors' => ['code' => 'validation_error', 'title' => 'Reply is too long']], 422));

        $this->actingAsUser($this->admin, $this->organization)
            ->postJson("/api/v1/reviews/{$review->getKey()}/response", ['response' => 'Thank you!'])
            ->assertOk()
            ->assertJsonPath('data.reply_status', 'failed')
            ->assertJsonPath('data.response', null)
            ->assertJsonPath('data.has_response', false);

        $fresh = $review->fresh();
        $this->assertNull($fresh->responded_at);
        $this->assertNotEmpty($fresh->reply_error);

        // A failed reply may be tried again, and then lands.
        $this->fakeChannex(reply: Http::response(['data' => ['type' => 'review', 'id' => 'rev-1', 'attributes' => ['is_replied' => true]]]));
        $after = $this->app->make(ReviewService::class)->respond($fresh, 'Thank you!', $this->admin);
        $this->assertSame(Review::REPLY_POSTED, $after->reply_status);
    }

    public function test_a_review_is_never_answered_twice(): void
    {
        $review = $this->review();
        $this->fakeChannex(reply: Http::response(['data' => ['type' => 'review', 'id' => 'rev-1', 'attributes' => ['is_replied' => true]]]));

        $this->app->make(ReviewService::class)->respond($review, 'First and only.', $this->admin);

        $this->actingAsUser($this->admin, $this->organization)
            ->postJson("/api/v1/reviews/{$review->getKey()}/response", ['response' => 'A second reply.'])
            ->assertStatus(422);

        $this->assertSame(1, $this->posts());
        $this->assertSame('First and only.', $review->fresh()->response);
    }

    public function test_a_review_already_answered_on_the_channel_is_not_answered_again(): void
    {
        $review = $this->review();
        // Answered on Airbnb itself since the last import.
        $this->fakeChannex(current: ['is_replied' => true, 'reply' => 'Answered on Airbnb.']);

        $after = $this->app->make(ReviewService::class)->respond($review, 'From here.', $this->admin);

        $this->assertSame(0, $this->posts());
        $this->assertSame('Answered on Airbnb.', $after->response);
        $this->assertSame(Review::REPLY_POSTED, $after->reply_status);
    }

    public function test_a_review_airbnb_is_hiding_is_not_answered(): void
    {
        $review = $this->review(['hidden_on_channel' => true]);
        Http::fake();

        try {
            $this->app->make(ReviewService::class)->respond($review, 'Too early.', $this->admin);
            $this->fail('A reply to a hidden review was accepted.');
        } catch (ReviewReplyRefused $e) {
            $this->assertStringContainsString('hidden until you have reviewed the guest', $e->getMessage());
        }

        Http::assertNothingSent();
        $this->assertNull($review->fresh()->response);

        $this->actingAsUser($this->admin, $this->organization)
            ->getJson("/api/v1/reviews/{$review->getKey()}")
            ->assertJsonPath('data.hidden_on_channel', true);
    }

    public function test_a_review_channex_says_is_hidden_is_marked_hidden_and_not_posted(): void
    {
        $review = $this->review();
        $this->fakeChannex(current: ['is_hidden' => true]);

        $after = $this->app->make(ReviewService::class)->respond($review, 'Too early.', $this->admin);

        $this->assertSame(0, $this->posts());
        $this->assertTrue($after->hidden_on_channel);
        $this->assertNull($after->response);
    }

    public function test_a_channel_that_takes_no_replies_keeps_the_reply_here_and_says_so(): void
    {
        $hostex = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'hostex',
            'name' => 'Hostex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'test-key'],
        ]);
        $review = $this->review(['source' => 'hostex', 'channel_account_id' => $hostex->getKey(), 'ota' => 'airbnb']);
        Http::fake();

        $this->actingAsUser($this->admin, $this->organization)
            ->getJson("/api/v1/reviews/{$review->getKey()}")
            ->assertJsonPath('data.posts_to_channel', false)
            ->assertJsonPath('data.reply_note', 'Saved here only, not on Airbnb');

        $this->actingAsUser($this->admin, $this->organization)
            ->postJson("/api/v1/reviews/{$review->getKey()}/response", ['response' => 'Thanks for staying.'])
            ->assertOk()
            ->assertJsonPath('data.reply_status', 'local')
            ->assertJsonPath('data.response', 'Thanks for staying.')
            ->assertJsonPath('data.reply_note', 'Saved here only, not on Airbnb');

        Http::assertNothingSent();
    }

    public function test_a_review_typed_in_by_hand_is_answered_here_as_before(): void
    {
        $review = $this->app->make(ReviewService::class)->import([
            'source' => 'direct',
            'property_id' => $this->property->getKey(),
            'rating' => 5,
            'rating_scale' => 5,
            'public_comment' => 'Emailed in.',
        ]);
        Http::fake();

        $after = $this->app->make(ReviewService::class)->respond($review, 'Thank you.', $this->admin);

        $this->assertSame('Thank you.', $after->response);
        $this->assertNull($after->reply_status);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function review(array $overrides = []): Review
    {
        return Review::query()->forceCreate($overrides + [
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'source' => 'channex',
            'external_id' => 'rev-1',
            'channel_account_id' => $this->channex->getKey(),
            'ota' => 'airbnb',
            'direction' => Review::GUEST_TO_HOST,
            'rating' => 10,
            'rating_value' => 9.6,
            'rating_scale' => 10,
            'public_comment' => 'Lovely stay.',
            'status' => Review::PUBLISHED,
            'submitted_at' => now()->subDay(),
            'metadata' => ['reviewer_name' => 'Alex Example'],
        ]);
    }

    /**
     * Channex answering a read of review rev-1, and a reply to it.
     *
     * @param  array<string, mixed>  $current
     */
    private function fakeChannex(array $current = [], mixed $reply = null): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            '*/api/v1/reviews/rev-1/reply' => $reply ?? Http::response(['data' => ['type' => 'review', 'id' => 'rev-1', 'attributes' => ['is_replied' => true]]]),
            '*/api/v1/reviews/rev-1' => Http::response(['data' => [
                'type' => 'review',
                'id' => 'rev-1',
                'attributes' => $current + [
                    'id' => 'rev-1',
                    'content' => 'Lovely stay.',
                    'is_hidden' => false,
                    'is_replied' => false,
                    'ota' => 'AirBNB',
                    'overall_score' => 9.6,
                    'reply' => null,
                    'received_at' => now()->subDay()->format('Y-m-d\TH:i:s.u'),
                ],
            ]]),
        ]);
    }

    private function posts(): int
    {
        return Http::recorded()->filter(fn (array $pair): bool => $pair[0]->method() === 'POST')->count();
    }
}
