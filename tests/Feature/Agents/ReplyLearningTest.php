<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Guests\Models\Guest;
use App\Domain\Integrations\DataObjects\AILearningSuggestion;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Anything new the agent should learn from this?" after a person sends a
 * draft the agent wrote.
 *
 * The endpoint suggests one knowledge entry, or nothing, and writes nothing:
 * saving is the knowledge base's own endpoint, after a click. Nothing is
 * suggested when no model is behind the property, when the model finds
 * nothing, or when the fact is already written down — because a prompt that
 * appears after every send with nothing in it teaches people to dismiss it.
 *
 * The guest is fictional, the channel is a faked Hostex API, and nothing here
 * reaches anybody.
 */
class ReplyLearningTest extends TestCase
{
    use RefreshDatabase;
    use SuggestedRepliesSetup;

    private const SENT = 'Street parking is free after 6pm, and the garage on Rua Augusta is open all night.';

    public function test_it_suggests_what_the_sent_reply_adds_and_writes_nothing(): void
    {
        [$thread, $sent] = $this->sentDraft();
        $this->provider->learns([$this->suggestion('Overnight parking', 'The garage on Rua Augusta is open all night.')]);
        $messages = Message::query()->count();

        $this->postJson($this->url($thread, $sent))
            ->assertOk()
            ->assertJsonPath('data.topic', 'Overnight parking')
            ->assertJsonPath('data.content', 'The garage on Rua Augusta is open all night.')
            ->assertJsonPath('data.current_content', null);

        // Shown the guest's question, the agent's draft and what was sent,
        // with what is already known — and once.
        $this->assertCount(1, $this->provider->learningSeen);
        $context = $this->provider->learningSeen[0];
        $exchange = $context->exchanges[0];
        $this->assertSame('Is there parking near the flat?', $exchange['guest']);
        $this->assertSame('Street parking is free after 6pm.', $exchange['agent_draft']);
        $this->assertSame(self::SENT, $exchange['staff']);
        $this->assertTrue($exchange['handed_off']);
        $this->assertSame([['topic' => 'Wifi', 'content' => 'The network is Casa Azul.']], $context->knowledge);
        $this->assertSame(1, $context->maxSuggestions);

        // A suggestion, never a change.
        $this->assertSame(1, PropertyKnowledgeEntry::query()->count());
        $this->assertSame(0, AgentLearningProposal::query()->count());
        $this->assertSame($messages, Message::query()->count());
    }

    public function test_the_guests_name_never_reaches_the_model(): void
    {
        [$thread, $sent] = $this->sentDraft(guestName: 'Delicia');
        $this->provider->learns([$this->suggestion('Parking', 'Ask Delicia about the garage on Rua Augusta.')]);

        $response = $this->postJson($this->url($thread, $sent))->assertOk();

        $exchange = $this->provider->learningSeen[0]->exchanges[0];
        $this->assertStringNotContainsString('Delicia', json_encode($exchange, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('Delicia', (string) $response->json('data.content'));
    }

    public function test_nothing_is_suggested_without_a_model(): void
    {
        [$thread, $sent] = $this->sentDraft();
        $this->provider->learns([$this->suggestion('Overnight parking', 'The garage on Rua Augusta is open all night.')])->notLive();

        $this->postJson($this->url($thread, $sent))->assertOk()->assertJsonPath('data', null);
        $this->assertSame([], $this->provider->learningSeen);
    }

    public function test_nothing_is_suggested_by_the_local_echo_provider(): void
    {
        $this->app->make('config')->set('pms.providers.ai', 'echo');
        $this->organization = $this->createOrganization();
        $this->user = $this->createUser($this->organization);
        $this->actingAsUser($this->user, $this->organization);
        $property = Property::factory()->active()->create(['organization_id' => $this->organization->id]);
        $thread = Conversation::create([
            'organization_id' => $this->organization->id, 'property_id' => $property->id,
            'participant_type' => 'guest', 'status' => 'open',
        ]);
        $conversations = app(ConversationService::class);
        $conversations->recordInbound($thread, ['body' => 'Is there parking near the flat?'], dispatchEvent: false, allowAutomaticReply: false);
        $sent = $conversations->send($thread->fresh(), ['body' => 'Staff parking: the garage on Rua Augusta is open all night.']);

        $this->postJson($this->url($thread, $sent))->assertOk()->assertJsonPath('data', null);
        $this->assertSame(0, PropertyKnowledgeEntry::query()->count());
    }

    public function test_nothing_is_suggested_when_the_fact_is_already_known(): void
    {
        [$thread, $sent] = $this->sentDraft();
        PropertyKnowledgeEntry::query()->create([
            'organization_id' => $this->organization->id, 'property_id' => $thread->property_id,
            'topic' => 'Parking', 'topic_key' => 'parking', 'content' => 'Street parking is free after 6pm. The garage on Rua Augusta is open all night.',
        ]);

        // The same entry again, and the same fact under another topic.
        $this->provider->learns([$this->suggestion('Parking', 'Street parking is free after 6pm.  The garage on Rua Augusta is open all night.')]);
        $this->postJson($this->url($thread, $sent))->assertOk()->assertJsonPath('data', null);

        $this->provider->learns([$this->suggestion('Garage', 'The garage on Rua Augusta is open all night.')]);
        $this->postJson($this->url($thread, $sent))->assertOk()->assertJsonPath('data', null);
    }

    public function test_nothing_is_suggested_when_the_model_finds_nothing_or_cannot_be_reached(): void
    {
        [$thread, $sent] = $this->sentDraft();

        $this->provider->learns([]);
        $this->postJson($this->url($thread, $sent))->assertOk()->assertJsonPath('data', null);

        $this->provider->refuseLearning();
        $this->postJson($this->url($thread, $sent))->assertOk()->assertJsonPath('data', null);
    }

    public function test_a_correction_to_an_entry_says_what_it_replaces(): void
    {
        [$thread, $sent] = $this->sentDraft();
        PropertyKnowledgeEntry::query()->create([
            'organization_id' => $this->organization->id, 'property_id' => $thread->property_id,
            'topic' => 'Parking', 'topic_key' => 'parking', 'content' => 'Street parking is free after 6pm.',
        ]);
        $this->provider->learns([new AILearningSuggestion(
            kind: AgentLearningProposal::KIND_CHANGE_ENTRY,
            topic: 'parking',
            content: 'Street parking is free after 6pm. The garage on Rua Augusta is open all night.',
            summary: 'Staff added the overnight garage.',
            confidence: 0.8,
            threadRefs: ['T1'],
        )]);

        $this->postJson($this->url($thread, $sent))
            ->assertOk()
            ->assertJsonPath('data.topic', 'parking')
            ->assertJsonPath('data.current_content', 'Street parking is free after 6pm.');
        $this->assertSame('Street parking is free after 6pm.', PropertyKnowledgeEntry::query()->where('topic_key', 'parking')->sole()->content);
    }

    public function test_it_reads_the_option_a_person_picked_from_the_suggested_replies(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread);
        $picked = $suggestion->texts()[1];

        $this->postJson("/api/v1/conversations/{$thread->id}/messages", [
            'body' => $picked.' The garage on Rua Augusta is open all night.',
            'suggestion_id' => $suggestion->id,
            'picked_index' => 1,
        ])->assertCreated();
        $sent = $thread->messages()->where('direction', Message::OUTBOUND)->where('is_internal_note', false)->sole();
        $this->provider->learns([$this->suggestion('Overnight parking', 'The garage on Rua Augusta is open all night.')]);

        $this->postJson($this->url($thread, $sent))->assertOk()->assertJsonPath('data.topic', 'Overnight parking');

        $exchange = $this->provider->learningSeen[0]->exchanges[0];
        $this->assertSame($picked, $exchange['agent_draft']);
        $this->assertSame('Is there parking near the flat?', $exchange['guest']);
    }

    public function test_only_people_who_may_change_the_knowledge_base_are_asked(): void
    {
        [$thread, $sent] = $this->sentDraft();
        $this->provider->learns([$this->suggestion('Overnight parking', 'The garage on Rua Augusta is open all night.')]);

        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $this->actingAsUser($agent, $this->organization);

        $this->postJson($this->url($thread, $sent))->assertForbidden();
        $this->assertSame([], $this->provider->learningSeen);
    }

    public function test_only_a_reply_that_reached_the_guest_is_read(): void
    {
        [$thread] = $this->sentDraft();
        $note = $thread->messages()->where('is_internal_note', true)->firstOrFail();
        $guest = $thread->messages()->where('direction', Message::INBOUND)->firstOrFail();

        $this->postJson($this->url($thread, $note))->assertUnprocessable();
        $this->postJson($this->url($thread, $guest))->assertUnprocessable();
        $this->assertSame([], $this->provider->learningSeen);
    }

    /**
     * A held draft sent as edited, with one fact already known.
     *
     * @return array{0: Conversation, 1: Message}
     */
    private function sentDraft(?string $guestName = null): array
    {
        $thread = $this->liveThread();

        if ($guestName !== null) {
            $guest = Guest::query()->create(['organization_id' => $this->organization->id, 'first_name' => $guestName, 'last_name' => 'Example']);
            $thread->forceFill(['guest_id' => $guest->id])->save();
        }

        PropertyKnowledgeEntry::query()->create([
            'organization_id' => $this->organization->id, 'property_id' => $thread->property_id,
            'topic' => 'Wifi', 'topic_key' => 'wifi', 'content' => 'The network is Casa Azul.',
        ]);

        $question = $this->guestWrites($thread->fresh(), $guestName === null ? 'Is there parking near the flat?' : "Hi, {$guestName} here. Is there parking near the flat?");
        $this->agentReplies($question);
        $note = $thread->messages()->where('is_internal_note', true)->where('body', 'like', 'Automatic reply held for review:%')->sole();

        $this->postJson("/api/v1/conversations/{$thread->id}/messages", [
            'body' => self::SENT,
            'held_draft_id' => $note->id,
        ])->assertCreated();

        return [$thread->fresh(), $thread->messages()->where('direction', Message::OUTBOUND)->where('is_internal_note', false)->sole()];
    }

    private function suggestion(string $topic, string $content): AILearningSuggestion
    {
        return new AILearningSuggestion(
            kind: AgentLearningProposal::KIND_NEW_ENTRY,
            topic: $topic,
            content: $content,
            summary: 'Staff told the guest about overnight parking.',
            confidence: 0.8,
            threadRefs: ['T1'],
        );
    }

    private function url(Conversation $thread, Message $message): string
    {
        return "/api/v1/conversations/{$thread->id}/messages/{$message->id}/learning";
    }
}
