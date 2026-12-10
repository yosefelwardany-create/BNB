<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Agents\DataObjects\AgentAnswer;
use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Agents\Jobs\ReplyToGuestAutomatically;
use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Agents\Services\AgentGates;
use App\Domain\Agents\Services\GuestAgent;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Messaging\Services\Handoffs;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Which guest message a hand-over to a person was about, and what in it to
 * mark.
 *
 * The agent holds or fails a reply and the thread says "needs help". Which
 * message it was stuck on, and why, was a hunt. The opened thread now says:
 * the words the property always hands over, marked like a topic's; or, when
 * the agent was unsure, the whole message, lightly.
 *
 * The real job and the agent's real gate sentences make the hand-overs here;
 * only the model's answer is scripted, and the channel is faked, so nothing
 * reaches anyone.
 */
class HandoffEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private Conversation $thread;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(['https://api.hostex.io/*' => Http::response(['error_code' => 200, 'data' => []])]);

        $this->organization = $this->createOrganization();
        $this->actingAsUser($this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]), $this->organization);
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        app(AgentBriefStore::class)->save($this->property, [
            'enabled' => true,
            'automatic_guest_replies' => true,
            'auto_send' => ['amenity'],
            'may_do' => ['send_message'],
            'escalate' => ['neighbour'],
        ]);
        $account = ChannelAccount::create([
            'organization_id' => $this->organization->getKey(), 'channel' => 'hostex', 'name' => 'Test',
            'status' => 'connected', 'credentials' => ['access_token' => 'test-token'],
        ]);
        $listing = Listing::factory()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey()]);
        ChannelListing::create([
            'organization_id' => $this->organization->getKey(), 'channel_account_id' => $account->getKey(),
            'property_id' => $this->property->getKey(), 'listing_id' => $listing->getKey(),
            'external_listing_id' => 'listing-1', 'status' => 'listed',
        ]);
        $this->travel(1)->seconds();

        $this->thread = Conversation::create([
            'organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey(),
            'channel_account_id' => $account->getKey(), 'channel' => 'hostex', 'external_thread_id' => 'thread-1',
            'participant_type' => 'guest', 'status' => 'open',
        ]);
    }

    public function test_a_word_the_property_always_hands_over_is_marked_in_the_message_that_had_it(): void
    {
        $this->guestSays('Is there parking nearby?');
        $this->travel(1)->minutes();
        $message = $this->guestSays('Our NEIGHBOUR upstairs is very loud tonight.');

        $this->heldBecause($message, 'amenity', 0.99);

        $this->assertSame('This property escalates anything mentioning "neighbour".', $this->thread->fresh()->needs_human_reason);
        $this->assertSame([
            'message_id' => $message->getKey(),
            'start' => 4,
            'length' => 9,
            'text' => 'NEIGHBOUR',
            'kind' => 'words',
        ], $this->evidence());
    }

    /**
     * @return array<string, array{0: string, 1: float, 2: string}>
     */
    public static function wholeMessage(): array
    {
        return [
            'below the confidence floor' => ['amenity', 0.4, 'unsure'],
            'could not tell what was asked' => ['other', 0.99, 'unsure'],
            'a kind of answer the property does not send alone' => ['directions', 0.99, 'held'],
        ];
    }

    #[DataProvider('wholeMessage')]
    public function test_without_a_word_to_point_at_the_whole_message_is_marked_and_says_why(string $intent, float $confidence, string $kind): void
    {
        $message = $this->guestSays('Hmm, and what about the thing from before?');

        $this->heldBecause($message, $intent, $confidence);

        $this->assertSame([
            'message_id' => $message->getKey(),
            'start' => null,
            'length' => null,
            'text' => null,
            'kind' => $kind,
        ], $this->evidence());
    }

    public function test_a_reply_that_failed_marks_the_message_it_was_for(): void
    {
        $message = $this->guestSays('Is there wifi?');
        $this->instance(GuestAgent::class, Mockery::mock(GuestAgent::class)
            ->shouldReceive('answer')->once()->andThrow(new RuntimeException('No model could be reached.'))
            ->getMock());

        $this->runReply($message);

        $this->assertSame($message->getKey(), $this->evidence()['message_id']);
        $this->assertSame('failed', $this->evidence()['kind']);
    }

    public function test_a_hand_over_about_no_one_message_marks_nothing(): void
    {
        $this->guestSays('Hello, is the flat free in May?');
        app(Handoffs::class)->flag($this->thread->fresh(), 'Which room this guest is asking about could not be worked out.');

        $this->assertNull($this->evidence());
        $this->assertSame('Which room this guest is asking about could not be worked out.', $this->thread()['needs_human']['reason']);
    }

    public function test_the_mark_goes_with_the_opened_thread_and_never_with_the_list(): void
    {
        $message = $this->guestSays('Our neighbour is loud.');
        $this->heldBecause($message, 'amenity', 0.99);

        $row = $this->getJson('/api/v1/conversations?filter=needs_help')->assertOk()->json('data.0');

        $this->assertSame($this->thread->getKey(), $row['id']);
        $this->assertArrayNotHasKey('evidence', $row['needs_human']);
        $this->assertSame('words', $this->evidence()['kind']);
    }

    // -----------------------------------------------------------------------

    private function guestSays(string $body): Message
    {
        return app(ConversationService::class)->recordInbound($this->thread->fresh(), ['body' => $body, 'sent_at' => now()], dispatchEvent: false);
    }

    /** The agent drafts an answer and the property's own gates hold it. */
    private function heldBecause(Message $message, string $intent, float $confidence): void
    {
        $reason = app(AgentGates::class)->reasonToHold(
            AgentBrief::fromSettings($this->property->fresh()->settings), $intent, $message->body, $confidence, [],
        );
        $this->assertNotNull($reason);

        $this->instance(GuestAgent::class, Mockery::mock(GuestAgent::class)
            ->shouldReceive('answer')->once()
            ->andReturn(new AgentAnswer('A draft.', $intent, $confidence, false, $reason, isSimulated: false, provider: 'claude'))
            ->getMock());

        $this->runReply($message);
    }

    private function runReply(Message $message): void
    {
        $since = $message->conversation->property->settings['agent']['automatic_replies_since'];
        app()->call([new ReplyToGuestAutomatically($message->getKey(), $message->organization_id, $since), 'handle']);
    }

    /** @return array<string, mixed> */
    private function thread(): array
    {
        return $this->getJson("/api/v1/conversations/{$this->thread->getKey()}")->assertOk()->json('data');
    }

    /** @return array<string, mixed>|null */
    private function evidence(): ?array
    {
        return $this->thread()['needs_human']['evidence'];
    }
}
