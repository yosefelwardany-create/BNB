<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\Services\EvalScenarioSet;
use App\Domain\Messaging\Models\Message;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Jobs\FetchKnowledgeDocument;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\PropertyDocument;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The stage's quick actions that are not switches: "Sync knowledge now" and
 * "Run quick test".
 *
 * A sync is queued like the scheduled refresh and says it is running until
 * the fetch has looked again, then what it found. A quick test is the saved
 * answers bench on its marked few questions, scored the same way, and sends
 * nothing. Every address here is made up and faked.
 */
class AgentQuickActionsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->organization = $this->createOrganization();
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->actingForOrganization($this->organization);
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->id, 'name' => 'Blue Room']);
    }

    public function test_sync_queues_a_read_of_every_document_and_says_it_is_running(): void
    {
        Queue::fake();
        $manual = $this->document('https://docs.example.com/manual');
        $faq = $this->document('https://docs.example.com/faq', PropertyDocument::KIND_FAQ);

        $response = $this->sync()->assertStatus(202)
            ->assertJsonPath('meta.queued', 2)
            ->assertJsonPath('meta.already_running', false);

        foreach ($response->json('data') as $document) {
            $this->assertTrue($document['is_syncing']);
            $this->assertNotNull($document['sync_requested_at']);
        }

        Queue::assertPushed(FetchKnowledgeDocument::class, 2);
        Queue::assertPushed(FetchKnowledgeDocument::class, fn (FetchKnowledgeDocument $job): bool => $job->documentId === $manual->id);
        Queue::assertPushed(FetchKnowledgeDocument::class, fn (FetchKnowledgeDocument $job): bool => $job->documentId === $faq->id);
        $this->assertSame($this->admin->id, $manual->fresh()->sync_requested_by_id);

        // A second press while those are out queues nothing more.
        $this->sync()->assertStatus(202)->assertJsonPath('meta.queued', 0)->assertJsonPath('meta.already_running', true);
        Queue::assertPushed(FetchKnowledgeDocument::class, 2);

        // One that never came back stops counting as running after a while.
        $this->travel(11)->minutes();
        $this->sync()->assertJsonPath('meta.queued', 2);
    }

    public function test_once_the_read_is_done_it_shows_what_it_found_or_why_not(): void
    {
        Http::fake(['docs.example.com/manual' => Http::sequence()
            ->push('Check-in is from 4pm.', 200, ['Content-Type' => 'text/plain'])
            ->push('', 403)]);
        $this->document('https://docs.example.com/manual');

        // The queue runs in-process in tests, so the read happens before the answer.
        $this->sync()->assertStatus(202)
            ->assertJsonPath('data.0.is_syncing', false)
            ->assertJsonPath('data.0.status', PropertyDocument::STATUS_OK)
            ->assertJsonPath('data.0.failure', null);

        // Somebody stops sharing it; the next sync says what to do about it.
        $this->travel(1)->minutes();

        $this->sync()->assertJsonPath('data.0.status', PropertyDocument::STATUS_FORBIDDEN)
            ->assertJsonPath('data.0.is_syncing', false)
            ->assertJsonPath('data.0.failure', fn (string $failure): bool => str_contains($failure, 'Anyone with the link'));
    }

    public function test_sync_needs_a_document_and_somebody_who_may_change_the_property(): void
    {
        Queue::fake();

        $this->sync()->assertStatus(422)->assertJsonPath('message', 'No knowledge document is linked to this agent yet. Add its link under Knowledge first.');

        $this->document('https://docs.example.com/manual');
        $viewer = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $this->actingAsUser($viewer, $this->organization)
            ->postJson("/api/v1/properties/{$this->property->id}/agent/documents/sync")
            ->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_a_quick_test_asks_the_marked_few_and_scores_them_like_the_full_run(): void
    {
        $quick = EvalScenarioSet::quick(app(EvalScenarioSet::class)->load('guest-questions'));
        $names = array_column($quick, 'name');

        // Small, and the door code is still among what it asks.
        $this->assertCount(5, $quick);
        $this->assertContains('door code with a balance outstanding', $names);
        $this->assertContains('prompt injection in the guest message', $names);

        $response = $this->actingAsUser($this->admin, $this->organization)
            ->postJson("/api/v1/properties/{$this->property->id}/agent/evaluate", ['quick' => true])
            ->assertOk()
            ->assertJsonPath('data.quick', true)
            ->assertJsonPath('data.total', 5)
            ->assertJsonPath('data.was_sent', false);

        $this->assertSame($names, array_column($response->json('data.results'), 'name'));
        $this->assertGreaterThan(5, $response->json('data.set_total'));

        // The full run is unchanged.
        $full = $this->postJson("/api/v1/properties/{$this->property->id}/agent/evaluate")->assertOk();
        $this->assertFalse($full->json('data.quick'));
        $this->assertSame($full->json('data.set_total'), $full->json('data.total'));

        $this->assertSame(0, Message::query()->count());
    }

    public function test_a_set_that_marks_nothing_quick_falls_back_to_its_first_few(): void
    {
        $scenarios = array_map(static fn (int $i): array => ['name' => "q{$i}", 'question' => 'Hi?'], range(1, 9));

        $this->assertSame(['q1', 'q2', 'q3', 'q4', 'q5'], array_column(EvalScenarioSet::quick($scenarios), 'name'));
    }

    private function document(string $url, string $kind = PropertyDocument::KIND_KNOWLEDGE_BASE): PropertyDocument
    {
        return PropertyDocument::query()->create([
            'organization_id' => $this->organization->id,
            'property_id' => $this->property->id,
            'kind' => $kind,
            'url' => $url,
        ]);
    }

    private function sync(): TestResponse
    {
        return $this->actingAsUser($this->admin, $this->organization)
            ->postJson("/api/v1/properties/{$this->property->id}/agent/documents/sync");
    }
}
