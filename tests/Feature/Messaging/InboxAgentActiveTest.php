<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Agents\Services\ConversationPause;
use App\Domain\Channels\Services\ChannelMessageImporter;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Messaging\Services\Handoffs;
use App\Domain\Messaging\Support\ThreadTopics;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The inbox's glow on the agent's face: whether the property's agent is
 * answering this guest on its own right now, on each list row and on the
 * opened thread, read from the gates the reply path already applies.
 *
 * Nothing reaches a guest: no reply job runs and no request leaves. Names and
 * messages are invented.
 */
class InboxAgentActiveTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $manager;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Http::preventStrayRequests();

        $this->organization = $this->createOrganization();
        $this->manager = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN], ['first_name' => 'Ana', 'last_name' => 'Example']);
        $this->actingAsUser($this->manager, $this->organization);
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        $this->switchOn($this->property);
    }

    public function test_an_open_thread_the_agent_answers_on_its_own_is_active_on_the_list_and_the_thread(): void
    {
        $thread = $this->thread();

        $row = $this->row($thread);
        $this->assertTrue($row['agent_active']);
        $this->assertSame('active', $row['agent_state']);
        $this->assertSame('Agent is answering this guest', $row['agent_state_reason']);

        $this->getJson('/api/v1/conversations/'.$thread->getKey())
            ->assertOk()
            ->assertJsonPath('data.agent_active', true)
            ->assertJsonPath('data.agent_state_reason', 'Agent is answering this guest');
    }

    public function test_an_agent_that_is_off_or_does_not_send_on_its_own_is_not_active(): void
    {
        $thread = $this->thread();

        app(AgentBriefStore::class)->save($this->property->fresh(), ['automatic_guest_replies' => false]);
        $this->assertSame(['agent_active' => false, 'agent_state' => 'auto_replies_off', 'agent_state_reason' => 'Automatic replies are off'], $this->state($thread));

        app(AgentBriefStore::class)->save($this->property->fresh(), ['enabled' => false]);
        $this->assertSame('Agent is switched off', $this->state($thread)['agent_state_reason']);
    }

    public function test_a_person_pausing_it_turns_it_off_and_letting_it_answer_turns_it_back_on(): void
    {
        $thread = $this->thread();

        $this->postJson('/api/v1/conversations/'.$thread->getKey().'/agent-pause', ['note' => 'Calling her.'])->assertOk();
        $this->assertSame(['agent_active' => false, 'agent_state' => 'paused', 'agent_state_reason' => 'Paused by Ana Example'], $this->state($thread));

        $this->postJson('/api/v1/conversations/'.$thread->getKey().'/agent-resume')->assertOk();
        $this->assertTrue($this->state($thread)['agent_active']);
    }

    public function test_a_review_risk_or_a_hand_off_pauses_it(): void
    {
        $risky = $this->thread('thread-risky');
        $message = $this->guestWrites($risky, 'I am really disappointed with the stay.');
        $risky->forceFill([
            'topics' => [ThreadTopics::REVIEW_RISK],
            'topic_reasons' => [ThreadTopics::REVIEW_RISK => 'Unhappy tone: mentions disappointed'],
            'topic_evidence' => [ThreadTopics::REVIEW_RISK => ['message_id' => $message->getKey(), 'start' => 13, 'length' => 12, 'text' => 'disappointed']],
            'classified_at' => now(),
        ])->save();

        $handed = $this->thread('thread-handed');
        app(Handoffs::class)->flag($handed, 'Not sure about the parking.');

        $this->assertSame('Paused: Review risk', $this->state($risky)['agent_state_reason']);
        $this->assertSame('Paused: handed to a person', $this->state($handed)['agent_state_reason']);

        // Marked handled: the hand-off is over and the agent answers again.
        $this->postJson('/api/v1/conversations/'.$handed->getKey().'/handled')->assertOk();
        $this->assertTrue($this->state($handed)['agent_active']);
    }

    public function test_a_closed_thread_one_without_a_room_or_without_a_channel_thread_is_not_active(): void
    {
        $closed = $this->thread('thread-closed');
        $closed->forceFill(['status' => Conversation::STATUS_CLOSED])->save();
        $roomless = $this->thread('thread-roomless', [ChannelMessageImporter::NEEDS_ROOM => ['reason' => 'Two rooms', 'since' => now()->toIso8601String()]]);
        $typed = $this->thread(null);

        $this->assertSame('not_open', $this->state($closed)['agent_state']);
        $this->assertSame('needs_room', $this->state($roomless)['agent_state']);
        $this->assertSame('no_thread', $this->state($typed)['agent_state']);
    }

    public function test_it_is_off_when_the_person_who_switched_replies_on_may_no_longer_send(): void
    {
        $thread = $this->thread();
        $other = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $settings = $this->property->fresh()->settings;
        $settings['agent']['automatic_replies_authorized_by'] = $other->getKey();
        $this->property->forceFill(['settings' => $settings])->save();

        $this->assertTrue($this->state($thread)['agent_active']);

        $other->forceFill(['status' => 'suspended'])->save();
        app(AccessControl::class)->flushMemo();

        $this->assertSame('authorizer', $this->state($thread)['agent_state']);
    }

    public function test_the_thread_and_the_list_say_the_same(): void
    {
        $thread = $this->thread();
        app(ConversationPause::class)->pause($thread, $this->manager);

        $listed = $this->state($thread);
        $opened = $this->getJson('/api/v1/conversations/'.$thread->getKey())->assertOk()->json('data');

        $this->assertSame($listed, ['agent_active' => $opened['agent_active'], 'agent_state' => $opened['agent_state'], 'agent_state_reason' => $opened['agent_state_reason']]);
    }

    // ------------------------------------------------------------------

    private function switchOn(Property $property): void
    {
        app(AgentBriefStore::class)->save($property, [
            'enabled' => true, 'automatic_guest_replies' => true, 'auto_send' => ['amenity'], 'may_do' => ['send_message'], 'bot_name' => 'Alex',
        ]);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function thread(?string $externalThreadId = 'thread-1', array $metadata = []): Conversation
    {
        return Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'channel' => 'channex',
            'external_thread_id' => $externalThreadId,
            'participant_type' => 'guest',
            'status' => 'open',
            'subject' => 'Stay in May',
            'metadata' => $metadata,
        ]);
    }

    private function guestWrites(Conversation $conversation, string $body): Message
    {
        return app(ConversationService::class)->recordInbound($conversation->fresh(), ['body' => $body, 'sent_at' => now()], dispatchEvent: false, allowAutomaticReply: false);
    }

    /** @return array<string, mixed> the conversation's row on the list */
    private function row(Conversation $conversation): array
    {
        $rows = collect($this->getJson('/api/v1/conversations?filter=all')->assertOk()->json('data'))->keyBy('id');

        return $rows[$conversation->getKey()];
    }

    /** @return array{agent_active: bool, agent_state: string, agent_state_reason: string} */
    private function state(Conversation $conversation): array
    {
        $row = $this->row($conversation);

        return ['agent_active' => $row['agent_active'], 'agent_state' => $row['agent_state'], 'agent_state_reason' => $row['agent_state_reason']];
    }
}
