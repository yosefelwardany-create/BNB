<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\Models\AgentActivity;
use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * "Also add to other agents": one learning, copied to other agents'
 * knowledge bases on a person's click.
 *
 * What must hold: the preview writes nothing; what is written is exactly the
 * source entry's text; an agent that already knows it is skipped and says
 * so; an agent with its own entry under that topic is never overwritten;
 * each target is checked like a manual save to it; and every copy says where
 * it came from, who shared it and when, in its knowledge base and its
 * activity. Every name here is made up.
 */
class KnowledgeSharingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private Property $source;

    private PropertyKnowledgeEntry $entry;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Http::preventStrayRequests();

        $this->organization = $this->createOrganization();
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN], ['first_name' => 'Ana', 'last_name' => 'Example']);
        $this->source = $this->property('Alfama Terrace', 'Alex');
        $this->entry = $this->knowledge($this->source, 'Late check-out', 'Late check-out until 1pm is free when the calendar allows; ask the team.', guestSafe: true);
    }

    public function test_the_preview_says_what_would_happen_to_each_agent_and_writes_nothing(): void
    {
        $fresh = $this->property('Baixa Loft', 'Bea');
        $knows = $this->property('Graça Studio', 'Cy');
        $this->knowledge($knows, 'Leaving late', 'LATE check-out until 1pm   is free when the calendar allows; ask the team.');
        $own = $this->property('Lapa House', 'Den');
        $this->knowledge($own, 'late check-out', 'No late check-out: the cleaner arrives at 11.');

        $response = $this->share([$fresh->id, $knows->id, $own->id, $this->source->id, 'prp_missing'], preview: true)->assertOk();
        $rows = collect($response->json('data'))->keyBy('property_id');

        $this->assertSame('will_add', $rows[$fresh->id]['status']);
        $this->assertSame('Bea', $rows[$fresh->id]['agent_name']);
        $this->assertSame('already_knows', $rows[$knows->id]['status']);
        $this->assertTrue($rows[$knows->id]['ok']);
        $this->assertSame('Already knows this, under “Leaving late”.', $rows[$knows->id]['reason']);
        $this->assertSame('refused', $rows[$own->id]['status']);
        $this->assertStringContainsString('It already has its own “late check-out” entry', $rows[$own->id]['reason']);
        $this->assertSame('This is the agent it was learned by.', $rows[$this->source->id]['reason']);
        $this->assertSame('This property was not found.', $rows['prp_missing']['reason']);

        // The exact text, shown before anything is written.
        $response->assertJsonPath('meta.topic', 'Late check-out')
            ->assertJsonPath('meta.content', 'Late check-out until 1pm is free when the calendar allows; ask the team.')
            ->assertJsonPath('meta.guest_safe', true);

        $this->assertSame(0, PropertyKnowledgeEntry::query()->where('property_id', $fresh->id)->count());
        $this->assertSame(0, AgentActivity::query()->count());
    }

    public function test_sharing_writes_the_same_entry_with_where_it_came_from(): void
    {
        $bea = $this->property('Baixa Loft', 'Bea');
        $cy = $this->property('Graça Studio', null);
        $own = $this->property('Lapa House', 'Den');
        $ownEntry = $this->knowledge($own, 'Late check-out', 'No late check-out: the cleaner arrives at 11.');

        $this->travelTo(now()->startOfSecond());
        $response = $this->share([$bea->id, $cy->id, $own->id])->assertOk()
            ->assertJsonPath('meta.added', 2)
            ->assertJsonPath('meta.refused', 1);

        foreach ([$bea, $cy] as $target) {
            $copy = PropertyKnowledgeEntry::query()->where('property_id', $target->id)->sole();

            $this->assertSame('Late check-out', $copy->topic);
            $this->assertSame($this->entry->content, $copy->content);
            $this->assertTrue($copy->guest_safe, 'Guests may be told it where the source said so.');
            $this->assertSame($this->source->id, $copy->shared_from_property_id);
            $this->assertSame($this->entry->id, $copy->shared_from_entry_id);
            $this->assertSame($this->admin->id, $copy->shared_by_id);
            $this->assertTrue($copy->shared_at->equalTo(now()));

            // In the target agent's own activity, as a person's doing.
            $activity = AgentActivity::query()->where('property_id', $target->id)->sole();
            $this->assertFalse($activity->is_autonomous);
            $this->assertSame($this->admin->id, $activity->actor_id);
            $this->assertStringContainsString('shared from Alex (Alfama Terrace) by Ana Example: Late check-out', $activity->summary);
        }

        // The other agent's own fact stands.
        $this->assertSame('No late check-out: the cleaner arrives at 11.', $ownEntry->fresh()->content);
        $this->assertSame(0, AgentActivity::query()->where('property_id', $own->id)->count());

        // The source says where it went.
        $this->assertStringContainsString('Shared “Late check-out” with 2 other agents', AgentActivity::query()->where('property_id', $this->source->id)->sole()->summary);

        // Shared again: they know it now, so nothing more is written.
        $this->share([$bea->id])->assertJsonPath('data.0.status', 'already_knows')->assertJsonPath('meta.added', 0);
        $this->assertSame(1, PropertyKnowledgeEntry::query()->where('property_id', $bea->id)->count());

        // The knowledge base screen says so.
        $this->actingAsUser($this->admin, $this->organization)
            ->getJson("/api/v1/properties/{$bea->id}/agent/knowledge")
            ->assertOk()
            ->assertJsonPath('data.0.shared_from.property_name', 'Alfama Terrace')
            ->assertJsonPath('data.0.shared_from.by', 'Ana Example');
        $this->getJson("/api/v1/properties/{$this->source->id}/agent/knowledge")->assertJsonPath('data.0.shared_from', null);

        $this->assertDatabaseCount('messages', 0);
        Http::assertNothingSent();
    }

    public function test_who_may_be_told_can_be_chosen_in_the_dialog(): void
    {
        $bea = $this->property('Baixa Loft', 'Bea');

        $this->share([$bea->id], extra: ['guest_safe' => false])->assertJsonPath('meta.added', 1);

        $this->assertFalse(PropertyKnowledgeEntry::query()->where('property_id', $bea->id)->sole()->guest_safe);
    }

    public function test_each_target_is_checked_like_a_manual_save_to_it(): void
    {
        $mine = $this->property('Mine', 'Mo');
        $theirs = $this->property('Theirs', 'Tia');
        ['organization' => $elsewhere] = $this->createTenantWithAdmin();
        $foreign = Property::factory()->active()->create(['organization_id' => $elsewhere->id]);
        $this->actingForOrganization($this->organization);

        $limited = $this->limitedTo($this->source, $mine);

        $rows = collect($this->actingAsUser($limited, $this->organization)
            ->postJson('/api/v1/agents/knowledge-shares', $this->payload([$mine->id, $theirs->id, $foreign->id]))
            ->assertOk()->json('data'))->keyBy('property_id');

        $this->assertSame('added', $rows[$mine->id]['status']);
        $this->assertSame('You may not change this property’s knowledge base.', $rows[$theirs->id]['reason']);
        $this->assertSame('This property was not found.', $rows[$foreign->id]['reason']);
        $this->assertSame(0, PropertyKnowledgeEntry::query()->where('property_id', $theirs->id)->count());

        // The source has to be one they can see.
        $onlyMine = $this->limitedTo($mine);
        $this->actingAsUser($onlyMine, $this->organization)
            ->postJson('/api/v1/agents/knowledge-shares/preview', $this->payload([$mine->id]))
            ->assertForbidden();

        // And somebody who may only look cannot share at all.
        $viewer = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $this->actingAsUser($viewer, $this->organization)
            ->postJson('/api/v1/agents/knowledge-shares', $this->payload([$mine->id]))
            ->assertForbidden();
    }

    public function test_an_entry_is_named_by_its_own_property(): void
    {
        $other = $this->property('Baixa Loft', 'Bea');

        $this->actingAsUser($this->admin, $this->organization)
            ->postJson('/api/v1/agents/knowledge-shares', [
                'property_id' => $other->id,
                'entry_id' => $this->entry->id,
                'target_property_ids' => [$other->id],
            ])
            ->assertNotFound();
    }

    public function test_an_approved_proposal_names_the_entry_it_wrote(): void
    {
        $proposal = AgentLearningProposal::query()->create([
            'organization_id' => $this->organization->id,
            'property_id' => $this->source->id,
            'kind' => AgentLearningProposal::KIND_NEW_ENTRY,
            'topic' => 'Parking',
            'topic_key' => 'parking',
            'proposed_content' => 'Free parking on the street after 7pm.',
            'summary' => 'Guests asked where to park.',
            'source_conversation_ids' => [],
            'origin' => 'heuristic',
            'fingerprint' => hash('sha256', 'parking'),
            'expires_at' => now()->addWeek(),
        ]);

        $response = $this->actingAsUser($this->admin, $this->organization)
            ->postJson("/api/v1/properties/{$this->source->id}/agent/learning/proposals/{$proposal->id}/approve")
            ->assertOk();

        $entry = PropertyKnowledgeEntry::query()->where('property_id', $this->source->id)->where('topic_key', 'parking')->sole();
        $response->assertJsonPath('data.applied_entry_id', $entry->id);
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function property(string $name, ?string $agent): Property
    {
        $this->actingForOrganization($this->organization);
        $property = Property::factory()->active()->create(['organization_id' => $this->organization->id, 'name' => $name]);

        if ($agent !== null) {
            $this->actingAs($this->admin);
            app(AgentBriefStore::class)->save($property, ['enabled' => true, 'bot_name' => $agent]);
        }

        return $property->fresh();
    }

    private function knowledge(Property $property, string $topic, string $content, bool $guestSafe = false): PropertyKnowledgeEntry
    {
        return PropertyKnowledgeEntry::query()->create([
            'organization_id' => $this->organization->id,
            'property_id' => $property->id,
            'topic' => $topic,
            'topic_key' => mb_strtolower($topic),
            'content' => $content,
            'guest_safe' => $guestSafe,
            'source' => PropertyKnowledgeEntry::SOURCE_MANUAL,
        ]);
    }

    /**
     * @param  list<string>  $targets
     * @return array<string, mixed>
     */
    private function payload(array $targets): array
    {
        return ['property_id' => $this->source->id, 'entry_id' => $this->entry->id, 'target_property_ids' => $targets];
    }

    /**
     * @param  list<string>  $targets
     * @param  array<string, mixed>  $extra
     */
    private function share(array $targets, bool $preview = false, array $extra = []): TestResponse
    {
        return $this->actingAsUser($this->admin, $this->organization)
            ->postJson('/api/v1/agents/knowledge-shares'.($preview ? '/preview' : ''), [...$this->payload($targets), ...$extra]);
    }

    private function limitedTo(Property ...$properties): User
    {
        $limited = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach(array_map(static fn (Property $property): string => $property->id, $properties));
        $this->app->make(AccessControl::class)->forget($membership);

        return $limited;
    }
}
