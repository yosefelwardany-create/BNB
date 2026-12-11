<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\DataObjects\AgentAnswer;
use App\Domain\Agents\Jobs\ReplyToGuestAutomatically;
use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Agents\Services\BotReplyDiagnosis;
use App\Domain\Agents\Services\ConversationPause;
use App\Domain\Agents\Services\GuestAgent;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Messaging\Services\Handoffs;
use App\Domain\Messaging\Support\ThreadTopics;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * The agent, paused for one guest: while the thread is handed to a person,
 * at risk of a bad review, a complaint or a money claim, or paused by hand,
 * the agent drafts and holds instead of sending. A person may let it answer
 * again; only something new pauses it after that.
 *
 * Nothing reaches a guest: the channel is faked and every send is checked.
 * Names and messages are invented.
 */
class ConversationPauseTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $manager;

    private Property $property;

    private Conversation $thread;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(['https://api.hostex.io/*' => Http::response(['error_code' => 200, 'data' => []])]);

        $this->organization = $this->createOrganization();
        $this->manager = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN], ['first_name' => 'Ana', 'last_name' => 'Example']);
        $this->actingAsUser($this->manager, $this->organization);
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        app(AgentBriefStore::class)->save($this->property, [
            'enabled' => true, 'automatic_guest_replies' => true, 'auto_send' => ['amenity'], 'may_do' => ['send_message'], 'bot_name' => 'Alex',
        ]);
        $this->goLiveAt(now()->subDays(2));

        $account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(), 'channel' => 'hostex', 'name' => 'Test',
            'status' => 'connected', 'credentials' => ['access_token' => 'test-token'],
        ]);
        $listing = Listing::factory()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey()]);
        ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(), 'channel_account_id' => $account->getKey(),
            'property_id' => $this->property->getKey(), 'listing_id' => $listing->getKey(), 'external_listing_id' => 'listing-1', 'status' => 'listed',
        ]);
        $this->travel(1)->seconds();

        $this->thread = Conversation::query()->create([
            'organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey(),
            'channel_account_id' => $account->getKey(), 'channel' => 'hostex', 'external_thread_id' => 'thread-pause',
            'participant_type' => 'guest', 'status' => 'open',
        ]);
    }

    // ------------------------------------------------------------------
    // What pauses it
    // ------------------------------------------------------------------

    public function test_an_ordinary_thread_is_not_paused(): void
    {
        $state = $this->pauses()->state($this->thread->fresh());

        $this->assertFalse($state['paused']);
        $this->assertSame([], $state['reasons']);
        $this->assertTrue($state['answers_on_its_own']);
    }

    public function test_an_open_hand_off_pauses_it_with_the_hand_off_reason(): void
    {
        app(Handoffs::class)->flag($this->thread, 'The guest asked about bringing a dog.');

        $reasons = $this->pauses()->reasons($this->thread->fresh());

        $this->assertSame(['handoff'], array_column($reasons, 'key'));
        $this->assertSame('Handed to a person: The guest asked about bringing a dog.', $reasons[0]['text']);
        $this->assertNotNull($reasons[0]['since']);
    }

    public function test_the_flagged_topics_pause_it_and_the_others_do_not(): void
    {
        $this->topics([ThreadTopics::CHECK_IN_ISSUE => 'Mentions door code']);
        $this->assertFalse($this->pauses()->isPaused($this->thread->fresh()));

        $message = $this->guestWrites('I am really disappointed with the stay.');
        $this->topics([ThreadTopics::REVIEW_RISK => 'Unhappy tone: mentions disappointed'], $message);

        $this->assertSame(
            'Review risk: Unhappy tone: mentions disappointed',
            $this->pauses()->reasons($this->thread->fresh())[0]['text'],
        );

        $this->topics([ThreadTopics::MONEY_CLAIM => 'Mentions refund', ThreadTopics::COMPLAINT => 'Mentions dirty']);
        $this->assertSame(['complaint', 'money_claim'], array_column($this->pauses()->reasons($this->thread->fresh()), 'key'));
    }

    public function test_a_person_pauses_it_by_hand_with_a_note(): void
    {
        $this->asManager()->postJson($this->url('agent-pause'), ['note' => 'I am calling her about the heater.'])
            ->assertOk()
            ->assertJsonPath('data.paused', true)
            ->assertJsonPath('data.reasons.0.kind', 'manual')
            ->assertJsonPath('data.reasons.0.text', 'Paused by Ana Example: I am calling her about the heater.');

        $this->assertSame($this->manager->getKey(), $this->thread->fresh()->agent_paused_by_id);
    }

    // ------------------------------------------------------------------
    // Letting it answer again, and what pauses it after that
    // ------------------------------------------------------------------

    public function test_letting_it_answer_again_lifts_what_stands_and_records_who(): void
    {
        app(Handoffs::class)->flag($this->thread, 'Not sure about late check-out.');
        $message = $this->guestWrites('The flat is dirty, I want my money back.');
        $this->topics([ThreadTopics::COMPLAINT => 'Mentions dirty', ThreadTopics::MONEY_CLAIM => 'Mentions money back'], $message);
        $this->pauses()->pause($this->thread->fresh(), $this->manager, 'Wait for me.');
        $this->travel(1)->minutes();

        $this->asManager()->postJson($this->url('agent-resume'))
            ->assertOk()
            ->assertJsonPath('data.paused', false)
            ->assertJsonPath('data.resumed.by', 'Ana Example');

        $thread = $this->thread->fresh();
        $this->assertNotNull($thread->agent_resumed_at);
        $this->assertSame($this->manager->getKey(), $thread->agent_resumed_by_id);
        $this->assertNull($thread->agent_paused_at);
        // The guest is still owed an answer: the hand-off stays open.
        $this->assertNotNull($thread->needs_human_at);
    }

    public function test_a_new_hand_off_after_that_pauses_it_again(): void
    {
        app(Handoffs::class)->flag($this->thread, 'Not sure about late check-out.');
        $this->resume();
        $this->assertFalse($this->pauses()->isPaused($this->thread->fresh()));

        $this->travel(1)->minutes();
        app(Handoffs::class)->flag($this->thread->fresh(), 'Not sure about the parking.');

        $this->assertSame('Handed to a person: Not sure about the parking.', $this->pauses()->reasons($this->thread->fresh())[0]['text']);
    }

    public function test_a_hand_off_closed_and_opened_again_pauses_it_again(): void
    {
        app(Handoffs::class)->flag($this->thread, 'Not sure about late check-out.');
        $this->resume();
        app(Handoffs::class)->clear($this->thread->fresh());

        $this->travel(1)->minutes();
        app(Handoffs::class)->flag($this->thread->fresh(), 'Not sure about the parking.');

        $this->assertTrue($this->pauses()->isPaused($this->thread->fresh()));
    }

    public function test_a_new_topic_or_the_guest_writing_about_one_again_pauses_it_again(): void
    {
        $first = $this->guestWrites('The flat is dirty.');
        $this->topics([ThreadTopics::COMPLAINT => 'Mentions dirty'], $first);
        $this->resume();
        $this->assertFalse($this->pauses()->isPaused($this->thread->fresh()));

        // The classifier filing the thread again on the same words lifts nothing new.
        $this->topics([ThreadTopics::COMPLAINT => 'Mentions dirty'], $first);
        $this->assertFalse($this->pauses()->isPaused($this->thread->fresh()));

        // A topic it did not have.
        $this->topics([ThreadTopics::COMPLAINT => 'Mentions dirty', ThreadTopics::MONEY_CLAIM => 'Mentions refund'], $first);
        $this->assertSame(['money_claim'], array_column($this->pauses()->reasons($this->thread->fresh()), 'key'));

        // Let back in again, then the guest complains again.
        $this->resume();
        $this->travel(1)->minutes();
        $again = $this->guestWrites('The shower is broken now too.');
        $this->topics(
            [ThreadTopics::COMPLAINT => 'Mentions broken', ThreadTopics::MONEY_CLAIM => 'Mentions refund'],
            [ThreadTopics::COMPLAINT => $again, ThreadTopics::MONEY_CLAIM => $first],
        );

        $this->assertSame(['complaint'], array_column($this->pauses()->reasons($this->thread->fresh()), 'key'));
    }

    public function test_a_person_answering_lifts_a_hand_off_pause_on_its_own(): void
    {
        $this->guestWrites('Can we bring a dog?');
        app(Handoffs::class)->flag($this->thread->fresh(), 'Not sure about pets.');
        $this->assertTrue($this->pauses()->isPaused($this->thread->fresh()));

        $this->travel(1)->minutes();
        app(ConversationService::class)->send($this->thread->fresh(), ['body' => 'Dogs are welcome.']);

        $this->assertFalse($this->pauses()->isPaused($this->thread->fresh()));
    }

    public function test_it_can_be_paused_again_by_hand_after_being_let_back_in(): void
    {
        app(Handoffs::class)->flag($this->thread, 'Not sure.');
        $this->resume();

        $this->asManager()->postJson($this->url('agent-pause'))
            ->assertOk()
            ->assertJsonPath('data.paused', true)
            ->assertJsonPath('data.reasons.0.text', 'Paused by Ana Example');
    }

    // ------------------------------------------------------------------
    // Who may do what
    // ------------------------------------------------------------------

    public function test_anyone_who_may_answer_the_guest_may_pause_but_only_an_agent_manager_may_resume(): void
    {
        $desk = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $reader = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);

        $this->actingAsUser($reader, $this->organization)->postJson($this->url('agent-pause'))->assertForbidden();
        $this->assertNull($this->thread->fresh()->agent_paused_at);

        $this->actingAsUser($desk, $this->organization)->postJson($this->url('agent-pause'))->assertOk();
        $this->actingAsUser($desk, $this->organization)->postJson($this->url('agent-resume'))->assertForbidden();
        $this->assertTrue($this->pauses()->isPaused($this->thread->fresh()));

        $this->actingAsUser($this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]), $this->organization)
            ->postJson($this->url('agent-resume'))->assertOk()->assertJsonPath('data.paused', false);
    }

    public function test_a_member_kept_to_other_properties_cannot_resume_here(): void
    {
        $this->pauses()->pause($this->thread, $this->manager);
        $other = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        $kept = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $kept->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($other->getKey());

        $this->actingAsUser($kept, $this->organization)->postJson($this->url('agent-resume'))->assertForbidden();
        $this->assertTrue($this->pauses()->isPaused($this->thread->fresh()));
    }

    public function test_only_a_guest_thread_on_a_property_has_an_agent_to_pause(): void
    {
        $this->thread->forceFill(['participant_type' => 'owner'])->save();

        $this->asManager()->postJson($this->url('agent-pause'))->assertUnprocessable();
    }

    // ------------------------------------------------------------------
    // What it does to the next automatic reply
    // ------------------------------------------------------------------

    public function test_while_paused_the_next_reply_is_drafted_and_held_with_the_pause_as_its_reason(): void
    {
        $message = $this->guestWrites('Is there wifi? The flat is dirty by the way.');
        $this->topics([ThreadTopics::REVIEW_RISK => 'Unhappy tone: mentions dirty'], $message);
        $this->instance(GuestAgent::class, Mockery::mock(GuestAgent::class)->shouldReceive('answer')->once()
            ->andReturn($this->liveAnswer())->getMock());

        $this->runReply($message);

        // Nothing sent: not to the channel, not as an outbound message.
        Http::assertNothingSent();
        $this->assertSame(0, $this->thread->messages()->where('direction', Message::OUTBOUND)->where('is_internal_note', false)->count());

        $receipt = $message->fresh()->metadata['automatic_reply'];
        $this->assertSame('held', $receipt['status']);
        $this->assertStringStartsWith('The agent is paused for this guest — Review risk: Unhappy tone: mentions dirty', $receipt['detail']);

        // The draft is kept for the held-draft card: send, edit or discard.
        $note = $this->thread->messages()->where('is_internal_note', true)->latest('id')->first();
        $this->assertSame('Wifi is available.', $note->metadata['held_draft']['reply']);
        $this->assertSame($receipt['detail'], $note->metadata['held_draft']['reason']);

        $told = Notification::query()->where('type', 'agent.held')->sole();
        $this->assertStringContainsString('Alex is paused for', $told->title);
    }

    public function test_a_hand_off_that_paused_it_keeps_its_own_reason(): void
    {
        app(Handoffs::class)->flag($this->thread, 'Not sure about pets.');
        $message = $this->guestWrites('Is there wifi?');
        $this->instance(GuestAgent::class, Mockery::mock(GuestAgent::class)->shouldReceive('answer')->once()
            ->andReturn($this->liveAnswer())->getMock());

        $this->runReply($message);

        Http::assertNothingSent();
        $this->assertSame('Not sure about pets.', $this->thread->fresh()->needs_human_reason);
        $this->assertSame('Handed to a person: Not sure about pets.', $this->pauses()->reasons($this->thread->fresh())[0]['text']);
    }

    public function test_let_back_in_it_sends_again(): void
    {
        app(Handoffs::class)->flag($this->thread, 'Not sure about pets.');
        $this->resume();
        $message = $this->guestWrites('Is there wifi?');
        $this->instance(GuestAgent::class, Mockery::mock(GuestAgent::class)->shouldReceive('answer')->once()
            ->andReturn($this->liveAnswer())->getMock());

        $this->runReply($message);

        $this->assertSame('sent', $message->fresh()->metadata['automatic_reply']['status'], (string) ($message->fresh()->metadata['automatic_reply']['detail'] ?? ''));
        Http::assertSentCount(1);
    }

    // ------------------------------------------------------------------
    // Where it is shown
    // ------------------------------------------------------------------

    public function test_the_thread_and_the_diagnostic_say_it_is_paused(): void
    {
        $this->guestWrites('Is there wifi?');
        $this->pauses()->pause($this->thread->fresh(), $this->manager, 'Calling her.');

        $this->asManager()->getJson('/api/v1/conversations/'.$this->thread->getKey())
            ->assertOk()
            ->assertJsonPath('data.agent_pause.paused', true)
            ->assertJsonPath('data.agent_pause.reasons.0.text', 'Paused by Ana Example: Calling her.');

        $this->asManager()->getJson($this->url('bot-status'))
            ->assertOk()
            ->assertJsonPath('data.code', 'paused')
            ->assertJsonPath('data.pause.paused', true);

        $diagnosis = app(BotReplyDiagnosis::class)->explain($this->thread->fresh());
        $this->assertStringContainsString('Paused by Ana Example: Calling her', $diagnosis['reason']);

        // Not on the list, which is read far more often.
        $this->asManager()->getJson('/api/v1/conversations')->assertOk()->assertJsonMissingPath('data.0.agent_pause');
    }

    // ------------------------------------------------------------------

    /** An answer the agent would send on its own, from a live model. */
    private function liveAnswer(): AgentAnswer
    {
        return new AgentAnswer('Wifi is available.', 'amenity', 0.99, true, null, isSimulated: false, provider: 'claude');
    }

    private function pauses(): ConversationPause
    {
        return app(ConversationPause::class);
    }

    private function asManager(): static
    {
        return $this->actingAsUser($this->manager, $this->organization);
    }

    private function url(string $action): string
    {
        return '/api/v1/conversations/'.$this->thread->getKey().'/'.$action;
    }

    private function resume(): void
    {
        $this->travel(1)->seconds();
        $this->pauses()->resume($this->thread->fresh(), $this->manager);
        $this->travel(1)->seconds();
    }

    private function guestWrites(string $body): Message
    {
        return app(ConversationService::class)->recordInbound($this->thread->fresh(), ['body' => $body, 'sent_at' => now()], dispatchEvent: false);
    }

    /**
     * File the thread as the classifier would.
     *
     * @param  array<string, string>  $reasons
     * @param  Message|array<string, Message>|null  $evidence  the guest message behind every topic, or per topic
     */
    private function topics(array $reasons, Message|array|null $evidence = null): void
    {
        $spans = [];

        foreach (array_keys($reasons) as $topic) {
            $message = $evidence instanceof Message ? $evidence : ($evidence[$topic] ?? null);
            $spans[$topic] = $message === null ? null : ['message_id' => $message->getKey(), 'start' => 0, 'length' => 5, 'text' => 'dirty'];
        }

        $this->thread->fresh()->forceFill([
            'topics' => array_keys($reasons),
            'topic_reasons' => $reasons,
            'topic_evidence' => $evidence === null ? null : $spans,
            'classified_at' => now(),
        ])->save();
    }

    private function runReply(Message $message): void
    {
        $since = $this->property->fresh()->settings['agent']['automatic_replies_since'];
        app()->call([new ReplyToGuestAutomatically($message->getKey(), $message->organization_id, $since), 'handle']);
    }

    private function goLiveAt(\DateTimeInterface $at): void
    {
        DB::table('platform_settings')->updateOrInsert(
            ['key' => 'channels.act_on_messages_from'],
            ['value' => json_encode(['value' => CarbonImmutable::instance($at)->toIso8601String()]), 'updated_at' => now(), 'created_at' => now()],
        );
    }
}
