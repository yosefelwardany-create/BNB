<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Agents\Services\ScriptedAIProvider;
use App\Domain\Integrations\DataObjects\AILearningSuggestion;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A turned-down learning, put right and saved.
 *
 * What matters: a turned-down proposal can be revised by editing its text or
 * by telling the agent what to change; asking for a rewrite writes nothing;
 * saving writes exactly the text saved, as a new proposal that points back at
 * the turned-down one, which keeps its text and reason; with no model there is
 * nothing to rewrite with and it says so; and only `agents.manage` may do it.
 *
 * Nothing here reaches a guest or a real model.
 */
class LearningRevisionTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private Property $property;

    private ScriptedAIProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->organization = $this->createOrganization();
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN], [
            'first_name' => 'Yasser',
            'last_name' => 'Example',
        ]);
        $this->actingAsUser($this->admin, $this->organization);

        $this->provider = new ScriptedAIProvider;
        $this->app->make(AIProviderRegistry::class)
            ->register('scripted', fn (): ScriptedAIProvider => $this->provider);
        config()->set('pms.providers.ai', 'scripted');

        $this->property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Alfama Terrace',
        ]);
    }

    public function test_a_turned_down_learning_is_saved_with_the_text_a_person_wrote(): void
    {
        $rejected = $this->turnedDown();

        $this->postJson($this->url("proposals/{$rejected->getKey()}/revise"), [
            'text' => 'Garage under the building, space 14.',
            'guest_safe' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.proposed_text', 'Garage under the building, space 14.')
            ->assertJsonPath('data.origin', 'person')
            ->assertJsonPath('data.revised_from_id', $rejected->getKey())
            ->assertJsonPath('data.decided_by', 'Yasser Example');

        $entry = PropertyKnowledgeEntry::query()->sole();
        $this->assertSame('Parking', $entry->topic);
        $this->assertSame('Garage under the building, space 14.', $entry->content);
        $this->assertTrue($entry->guest_safe);

        // The turned-down one is kept as it was, and says it was revised.
        $rejected->refresh();
        $this->assertSame(AgentLearningProposal::STATUS_REJECTED, $rejected->status);
        $this->assertSame('Garage under the building, space 12.', $rejected->proposed_content);
        $this->assertSame('Wrong space.', $rejected->rejection_reason);

        $revision = AgentLearningProposal::query()->where('revised_from_id', $rejected->getKey())->sole();
        $this->assertSame($entry->getKey(), $revision->applied_entry_id);
        $listed = collect($this->getJson($this->url('proposals?status=all'))->assertOk()->json('data'))->keyBy('id');
        $this->assertSame($revision->getKey(), $listed[$rejected->getKey()]['revised_as_id']);
        $this->assertSame($rejected->getKey(), $listed[$revision->getKey()]['revised_from_id']);

        // Once.
        $this->postJson($this->url("proposals/{$rejected->getKey()}/revise"), ['text' => 'Again.'])->assertStatus(409);
        $this->assertSame(1, PropertyKnowledgeEntry::query()->count());
    }

    public function test_the_agent_rewrites_it_from_an_instruction_and_nothing_is_written_until_it_is_saved(): void
    {
        $rejected = $this->turnedDown();
        PropertyKnowledgeEntry::query()->create([
            'organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey(),
            'topic' => 'Wifi', 'topic_key' => 'wifi', 'content' => 'The network is Casa Azul.',
        ]);
        $this->provider->learns([new AILearningSuggestion(
            kind: AgentLearningProposal::KIND_CHANGE_ENTRY,
            topic: 'Parking',
            content: 'Garage under the building, space 14. Height limit 1.9 m. Call +351 912 345 678.',
            summary: 'Corrected the space.',
            confidence: 0.9,
            threadRefs: ['T1'],
        )]);

        $response = $this->postJson($this->url("proposals/{$rejected->getKey()}/rewrite"), [
            'instruction' => 'It is space 14, not 12. Also say the height limit is 1.9 m.',
        ])->assertOk()
            ->assertJsonPath('data.provider', 'scripted')
            ->assertJsonPath('data.current_text', null);

        // Scrubbed on the way back: a phone number never reaches the knowledge base.
        $text = (string) $response->json('data.text');
        $this->assertStringContainsString('space 14', $text);
        $this->assertStringNotContainsString('912 345 678', $text);

        // Asked about the proposed text, with the person's words as staff's.
        $context = $this->provider->learningSeen[0];
        $this->assertSame(1, $context->maxSuggestions);
        $this->assertSame('Garage under the building, space 12.', $context->exchanges[0]['agent_draft']);
        $this->assertSame('It is space 14, not 12. Also say the height limit is 1.9 m.', $context->exchanges[0]['staff']);
        $this->assertContains(['topic' => 'Parking', 'content' => 'Garage under the building, space 12.'], $context->knowledge);

        // Nothing written by asking.
        $this->assertSame(1, PropertyKnowledgeEntry::query()->count());
        $this->assertSame(1, AgentLearningProposal::query()->count());

        $this->postJson($this->url("proposals/{$rejected->getKey()}/revise"), ['text' => $text, 'provider' => 'scripted'])
            ->assertCreated()
            ->assertJsonPath('data.provider', 'scripted');

        $this->assertSame($text, PropertyKnowledgeEntry::query()->where('topic_key', 'parking')->value('content'));
    }

    public function test_without_a_model_it_says_so_and_editing_by_hand_still_works(): void
    {
        $rejected = $this->turnedDown();
        $this->provider->notLive();

        $this->postJson($this->url("proposals/{$rejected->getKey()}/rewrite"), ['instruction' => 'Space 14.'])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'Edit the text yourself'));
        $this->assertSame([], $this->provider->learningSeen);

        $this->postJson($this->url("proposals/{$rejected->getKey()}/revise"), ['text' => 'Space 14.'])->assertCreated();
    }

    public function test_a_model_that_fails_or_finds_nothing_writes_nothing_and_says_what_to_do(): void
    {
        $rejected = $this->turnedDown();

        $this->provider->refuseLearning();
        $this->postJson($this->url("proposals/{$rejected->getKey()}/rewrite"), ['instruction' => 'Space 14.'])
            ->assertStatus(503);

        $this->provider->learns([]);
        $this->postJson($this->url("proposals/{$rejected->getKey()}/rewrite"), ['instruction' => 'Space 14.'])
            ->assertStatus(422);

        $this->assertSame(0, PropertyKnowledgeEntry::query()->count());
        $this->assertSame(1, AgentLearningProposal::query()->count());
    }

    public function test_a_revision_against_an_entry_changes_exactly_what_it_says_now(): void
    {
        $rejected = $this->turnedDown();
        // Somebody wrote the topic down by hand after it was turned down.
        PropertyKnowledgeEntry::query()->create([
            'organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey(),
            'topic' => 'Parking', 'topic_key' => 'parking', 'content' => 'Street parking only.', 'guest_safe' => true,
        ]);

        $this->postJson($this->url("proposals/{$rejected->getKey()}/revise"), ['text' => 'Garage, space 14.', 'guest_safe' => false])
            ->assertCreated()
            ->assertJsonPath('data.kind', 'change_entry')
            ->assertJsonPath('data.current_text', 'Street parking only.');

        $entry = PropertyKnowledgeEntry::query()->sole();
        $this->assertSame('Garage, space 14.', $entry->content);
        // A change leaves who may read the entry as it was.
        $this->assertTrue($entry->guest_safe);
    }

    public function test_only_turned_down_ones_may_be_revised_and_only_by_somebody_who_manages_agents(): void
    {
        $open = $this->turnedDown(['status' => AgentLearningProposal::STATUS_PROPOSED, 'rejection_reason' => null]);

        $this->postJson($this->url("proposals/{$open->getKey()}/revise"), ['text' => 'Space 14.'])->assertStatus(409);
        $this->postJson($this->url("proposals/{$open->getKey()}/rewrite"), ['instruction' => 'Space 14.'])->assertStatus(409);

        $rejected = $this->turnedDown(['topic' => 'Bins', 'topic_key' => 'bins']);
        $manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $this->actingAsUser($manager, $this->organization);

        $this->postJson($this->url("proposals/{$rejected->getKey()}/revise"), ['text' => 'Space 14.'])->assertForbidden();
        $this->postJson($this->url("proposals/{$rejected->getKey()}/rewrite"), ['instruction' => 'Space 14.'])->assertForbidden();
        $this->assertSame(0, PropertyKnowledgeEntry::query()->count());
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function turnedDown(array $overrides = []): AgentLearningProposal
    {
        return AgentLearningProposal::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'kind' => AgentLearningProposal::KIND_NEW_ENTRY,
            'topic' => 'Parking',
            'topic_key' => 'parking',
            'proposed_content' => 'Garage under the building, space 12.',
            'current_content' => null,
            'summary' => 'Staff explained the garage after the agent handed over.',
            'source_conversation_ids' => [],
            'confidence' => 0.8,
            'origin' => 'model',
            'provider' => 'scripted',
            'fingerprint' => AgentLearningProposal::fingerprint('Parking', 'Garage under the building, space 12.'),
            'status' => AgentLearningProposal::STATUS_REJECTED,
            'decided_by_id' => $this->admin->getKey(),
            'decided_at' => now(),
            'rejection_reason' => 'Wrong space.',
            ...$overrides,
        ]);
    }

    private function url(string $path = ''): string
    {
        return rtrim("/api/v1/properties/{$this->property->getKey()}/agent/learning/{$path}", '/');
    }
}
