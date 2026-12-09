<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\Models\AgentActivity;
use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Agents\Models\AgentLearningRun;
use App\Domain\Agents\Models\AgentLearningSetting;
use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Agents\Services\ScriptedAIProvider;
use App\Domain\Guests\Models\Guest;
use App\Domain\Integrations\DataObjects\AILearningSuggestion;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Agents learning from finished threads, with a person approving every change.
 *
 * The promises worth protecting are the ones Yasser asked for in so many
 * words: off until he turns it on, and then it reads nothing while off; it
 * proposes and never writes the knowledge base by itself; approval writes
 * exactly the text shown, and refuses when the entry moved on; a rejection is
 * remembered; nothing is sent and the auto-reply settings are never touched;
 * the guest's name, email and phone never reach a summary.
 *
 * The guest here is fictional and every address is example.test. The threads
 * have no channel, and the transports are faked besides: nothing in this file
 * can reach anybody.
 */
class AgentLearningTest extends TestCase
{
    use RefreshDatabase;

    private const GUEST_EMAIL = 'delicia.moreau@example.test';

    private const GUEST_PHONE = '+1 416 555 0199';

    private Organization $organization;

    private User $admin;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake();

        // Monday 14 December 2026, 06:05 in Lisbon: a default learning slot.
        $this->travelTo(CarbonImmutable::parse('2026-12-14 06:05:00', 'Europe/Lisbon'));

        $this->organization = $this->createOrganization();
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN], [
            'first_name' => 'Yasser',
            'last_name' => 'Example',
        ]);
        $this->actingAsUser($this->admin, $this->organization);

        $this->property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Alfama Terrace',
            'timezone' => 'Europe/Lisbon',
        ]);
    }

    // ------------------------------------------------------------------
    // Off by default
    // ------------------------------------------------------------------

    public function test_learning_is_off_for_a_property_nobody_switched_on(): void
    {
        $this->assertSame(0, AgentLearningSetting::query()->count());

        $this->getJson($this->url())
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.days', [1, 4])
            ->assertJsonPath('data.next_run_at', null);
    }

    public function test_migrations_and_seeders_leave_learning_off_everywhere(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);

        $this->assertGreaterThan(1, Property::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, AgentLearningSetting::query()->withoutGlobalScopes()->where('enabled', true)->count());
        $this->assertSame(0, AgentLearningProposal::query()->withoutGlobalScopes()->count());
    }

    public function test_with_learning_off_nothing_is_read_and_each_property_is_logged_as_skipped(): void
    {
        $second = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'timezone' => 'Europe/Lisbon',
        ]);
        $this->parkingThread();

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->artisan('agents:learn')->assertSuccessful();

        $read = array_filter($queries, static fn (string $sql): bool => preg_match('/\b(from|join|update|into)\s+"(messages|conversations|agent_activities|guests)"/i', $sql) === 1);
        $this->assertSame([], array_values($read), 'Learning off must not read a single thread.');

        $runs = AgentLearningRun::query()->orderBy('property_id')->get();
        $this->assertCount(2, $runs);
        $this->assertEqualsCanonicalizing([$this->property->getKey(), $second->getKey()], $runs->pluck('property_id')->all());

        foreach ($runs as $run) {
            $this->assertSame(AgentLearningRun::STATUS_SKIPPED, $run->status);
            $this->assertSame(0, $run->threads_read);
            $this->assertSame(0, $run->proposals_made);
            $this->assertSame(['learning_off' => 1], $run->skipped);
        }

        $this->assertSame(0, AgentLearningProposal::query()->count());
        $this->assertSame(0, Notification::query()->where('type', 'agent.learning')->count());

        // And it shows on the Agents screen.
        $this->getJson($this->url('runs'))
            ->assertOk()
            ->assertJsonPath('data.0.status', 'skipped');
    }

    // ------------------------------------------------------------------
    // Proposing
    // ------------------------------------------------------------------

    public function test_staff_replies_after_a_hand_off_produce_a_proposal_with_its_source_thread_and_no_guest_details(): void
    {
        $this->switchOn();
        $thread = $this->parkingThread();

        $this->artisan('agents:learn')->assertSuccessful();

        $proposal = AgentLearningProposal::query()->sole();
        $this->assertSame(AgentLearningProposal::KIND_PATTERN_NOTE, $proposal->kind);
        $this->assertSame('Guests ask about parking', $proposal->topic);
        $this->assertSame([$thread->getKey()], $proposal->source_conversation_ids);
        $this->assertStringContainsString('garage under the building', $proposal->proposed_content);
        $this->assertNull($proposal->current_content);
        // No model is configured in tests, and the proposal says so.
        $this->assertSame('heuristic', $proposal->origin);

        foreach (['Delicia', 'Moreau', self::GUEST_EMAIL, '416', '555 0199', 'HMEXAMPLE42', '4512'] as $personal) {
            $this->assertStringNotContainsStringIgnoringCase($personal, $proposal->summary);
            $this->assertStringNotContainsStringIgnoringCase($personal, $proposal->proposed_content);
            $this->assertStringNotContainsStringIgnoringCase($personal, $proposal->topic);
        }

        $run = AgentLearningRun::query()->sole();
        $this->assertSame(AgentLearningRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(1, $run->threads_read);
        $this->assertSame(1, $run->threads_with_staff);
        $this->assertSame(1, $run->threads_handed_off);
        $this->assertSame(1, $run->proposals_made);
        $this->assertSame(AgentLearningRun::METHOD_HEURISTIC, $run->method);

        // A proposal, not a change.
        $this->assertSame(0, PropertyKnowledgeEntry::query()->count());

        $this->getJson($this->url('proposals'))
            ->assertOk()
            ->assertJsonPath('meta.waiting', 1)
            ->assertJsonPath('data.0.sources.0.conversation_id', $thread->getKey())
            ->assertJsonPath('data.0.sources.0.url', '/inbox?conversation='.$thread->getKey())
            ->assertJsonPath('data.0.current_text', null)
            ->assertJsonPath('data.0.is_open', true)
            ->assertJsonPath('data.0.is_stale', false);
    }

    public function test_a_model_suggestion_is_scrubbed_on_the_way_out_and_back_and_the_knowledge_base_decides_its_kind(): void
    {
        $this->switchOn();
        PropertyKnowledgeEntry::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'topic' => 'Parking',
            'topic_key' => 'parking',
            'content' => 'Street parking only.',
        ]);
        $this->parkingThread();

        $scripted = $this->scripted()->learns([
            new AILearningSuggestion(
                kind: 'new_entry',
                topic: 'Parking',
                content: 'Garage under the building. Delicia was told to email '.self::GUEST_EMAIL.' or ring '.self::GUEST_PHONE.'.',
                summary: 'Delicia Moreau ('.self::GUEST_PHONE.') asked where to park; staff said the garage.',
                confidence: 0.82,
                threadRefs: ['T1', 'T99'],
            ),
        ]);

        $this->artisan('agents:learn')->assertSuccessful();

        // What left for the model carried no guest details.
        $sent = json_encode($scripted->learningSeen[0]->exchanges);
        foreach (['Delicia', 'Moreau', self::GUEST_EMAIL, '555 0199', 'HMEXAMPLE42', '4512'] as $personal) {
            $this->assertStringNotContainsString($personal, (string) $sent);
        }
        $this->assertTrue($scripted->learningSeen[0]->exchanges[0]['handed_off']);

        $proposal = AgentLearningProposal::query()->sole();
        // The model said "new"; the knowledge base already has the topic.
        $this->assertSame(AgentLearningProposal::KIND_CHANGE_ENTRY, $proposal->kind);
        $this->assertSame('Street parking only.', $proposal->current_content);
        $this->assertSame('model', $proposal->origin);
        $this->assertSame(0.82, $proposal->confidence);
        foreach (['Delicia', 'Moreau', self::GUEST_EMAIL, '555 0199'] as $personal) {
            $this->assertStringNotContainsString($personal, $proposal->summary);
            $this->assertStringNotContainsString($personal, $proposal->proposed_content);
        }
        // An unknown thread reference is dropped rather than trusted.
        $this->assertCount(1, $proposal->source_conversation_ids);
    }

    public function test_without_any_ai_it_still_offers_plain_pattern_notes_and_says_so(): void
    {
        config()->set('pms.providers.ai', 'null');
        $this->switchOn();
        $this->parkingThread();

        $this->artisan('agents:learn')->assertSuccessful();

        $run = AgentLearningRun::query()->sole();
        $this->assertSame(AgentLearningRun::METHOD_HEURISTIC, $run->method);
        $this->assertStringContainsString('without AI', (string) $run->note);
        $this->assertSame('heuristic', AgentLearningProposal::query()->sole()->origin);
    }

    public function test_a_live_model_that_fails_proposes_nothing_and_leaves_the_threads_for_next_time(): void
    {
        $this->switchOn();
        $this->parkingThread();
        $scripted = $this->scripted()->refuseLearning('Claude is at its request limit. Please try again shortly.');

        $this->artisan('agents:learn')->assertSuccessful();

        $run = AgentLearningRun::query()->sole();
        $this->assertSame(AgentLearningRun::STATUS_FAILED, $run->status);
        $this->assertSame(['Claude is at its request limit. Please try again shortly.'], $run->errors);
        $this->assertSame(0, AgentLearningProposal::query()->count());

        // Thursday: the same thread is read again, by the model.
        $scripted->learns([new AILearningSuggestion('new_entry', 'Parking', 'Garage under the building.', 'Staff explained the garage.', 0.7, ['T1'])]);
        $this->travelTo(CarbonImmutable::parse('2026-12-17 06:05:00', 'Europe/Lisbon'));

        $this->artisan('agents:learn')->assertSuccessful();

        $this->assertSame(1, AgentLearningProposal::query()->count());
    }

    // ------------------------------------------------------------------
    // Deciding
    // ------------------------------------------------------------------

    public function test_approving_writes_exactly_the_proposed_text_to_the_knowledge_base(): void
    {
        $this->switchOn();
        $this->parkingThread();
        $this->artisan('agents:learn')->assertSuccessful();
        $proposal = AgentLearningProposal::query()->sole();

        $this->postJson($this->url("proposals/{$proposal->getKey()}/approve"))
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.decided_by', 'Yasser Example');

        $entry = PropertyKnowledgeEntry::query()->sole();
        $this->assertSame($proposal->proposed_content, $entry->content);
        $this->assertSame($proposal->topic, $entry->topic);
        // Not something a guest may be told unless somebody says so.
        $this->assertFalse($entry->guest_safe);
        $this->assertSame($this->admin->getKey(), $entry->updated_by_id);
        $this->assertSame($entry->getKey(), $proposal->fresh()->applied_entry_id);

        $this->assertTrue(AgentActivity::query()
            ->where('property_id', $this->property->getKey())
            ->where('summary', 'like', '%approved by a person%')
            ->exists());

        // Decided once.
        $this->postJson($this->url("proposals/{$proposal->getKey()}/approve"))->assertStatus(409);
    }

    public function test_approving_a_change_writes_the_new_text_over_exactly_the_old(): void
    {
        $this->switchOn();
        $entry = PropertyKnowledgeEntry::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'topic' => 'Parking',
            'topic_key' => 'parking',
            'content' => 'Street parking only.',
            'guest_safe' => true,
        ]);
        $this->parkingThread();
        $this->scripted()->learns([new AILearningSuggestion('change_entry', 'parking', "Garage under the building, space 12.\nNo charge.", 'Staff explained the garage.', 0.9, ['T1'])]);
        $this->artisan('agents:learn')->assertSuccessful();
        $proposal = AgentLearningProposal::query()->sole();

        $this->getJson($this->url('proposals'))
            ->assertJsonPath('data.0.current_text', 'Street parking only.')
            ->assertJsonPath('data.0.proposed_text', "Garage under the building, space 12.\nNo charge.");

        $this->postJson($this->url("proposals/{$proposal->getKey()}/approve"), ['guest_safe' => false])->assertOk();

        $entry->refresh();
        $this->assertSame("Garage under the building, space 12.\nNo charge.", $entry->content);
        // A change leaves the existing choice about guests alone.
        $this->assertTrue($entry->guest_safe);
        $this->assertSame('Parking', $entry->topic);
    }

    public function test_a_change_whose_before_has_moved_on_is_refused_as_a_conflict(): void
    {
        $this->switchOn();
        $entry = PropertyKnowledgeEntry::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'topic' => 'Parking',
            'topic_key' => 'parking',
            'content' => 'Street parking only.',
        ]);
        $this->parkingThread();
        $this->scripted()->learns([new AILearningSuggestion('change_entry', 'Parking', 'Garage under the building.', 'Staff explained the garage.', 0.9, ['T1'])]);
        $this->artisan('agents:learn')->assertSuccessful();
        $proposal = AgentLearningProposal::query()->sole();

        // Somebody corrects the entry by hand in the meantime.
        $this->patchJson("/api/v1/properties/{$this->property->getKey()}/agent/knowledge/{$entry->getKey()}", [
            'topic' => 'Parking',
            'content' => 'Paid parking at the corner, 10 EUR a day.',
        ])->assertOk();

        $this->getJson($this->url('proposals'))
            ->assertJsonPath('data.0.is_stale', true)
            ->assertJsonPath('data.0.stale_reason', 'The entry has been edited since this was proposed.');

        $this->postJson($this->url("proposals/{$proposal->getKey()}/approve"))
            ->assertStatus(409)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'edited since'));

        $this->assertSame('Paid parking at the corner, 10 EUR a day.', $entry->fresh()->content);
        $this->assertSame(AgentLearningProposal::STATUS_PROPOSED, $proposal->fresh()->status);
    }

    public function test_a_new_entry_is_refused_when_somebody_added_the_topic_since(): void
    {
        $this->switchOn();
        $this->parkingThread();
        $this->artisan('agents:learn')->assertSuccessful();
        $proposal = AgentLearningProposal::query()->sole();

        $this->postJson("/api/v1/properties/{$this->property->getKey()}/agent/knowledge", [
            'topic' => $proposal->topic,
            'content' => 'Written by hand.',
        ])->assertCreated();

        $this->postJson($this->url("proposals/{$proposal->getKey()}/approve"))->assertStatus(409);
        $this->assertSame('Written by hand.', PropertyKnowledgeEntry::query()->sole()->content);
    }

    public function test_a_rejection_is_remembered_and_the_same_idea_is_not_proposed_again(): void
    {
        $this->switchOn();
        $this->parkingThread();
        $this->artisan('agents:learn')->assertSuccessful();
        $proposal = AgentLearningProposal::query()->sole();

        $this->postJson($this->url("proposals/{$proposal->getKey()}/reject"), ['because' => 'The garage closes in January.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'The garage closes in January.');

        // Another guest, the same question, the same answer, the next slot.
        $this->travelTo(CarbonImmutable::parse('2026-12-17 06:05:00', 'Europe/Lisbon'));
        $this->parkingThread();
        $this->artisan('agents:learn')->assertSuccessful();

        $this->assertSame(1, AgentLearningProposal::query()->count());
        $latest = AgentLearningRun::query()->latest('created_at')->first();
        $this->assertSame(1, $latest->threads_read);
        $this->assertSame(0, $latest->proposals_made);
        $this->assertSame(1, $latest->skipped['rejected_before'] ?? null);
        $this->assertSame(0, PropertyKnowledgeEntry::query()->count());
    }

    public function test_a_waiting_proposal_is_not_proposed_twice(): void
    {
        $this->switchOn();
        $this->parkingThread();
        $this->artisan('agents:learn')->assertSuccessful();

        $this->travelTo(CarbonImmutable::parse('2026-12-17 06:05:00', 'Europe/Lisbon'));
        $this->parkingThread();
        $this->artisan('agents:learn')->assertSuccessful();

        $this->assertSame(1, AgentLearningProposal::query()->count());
        $this->assertSame(1, AgentLearningRun::query()->latest('created_at')->first()->skipped['already_waiting'] ?? null);
    }

    public function test_a_proposal_nobody_decided_on_expires(): void
    {
        $this->switchOn();
        $this->parkingThread();
        $this->artisan('agents:learn')->assertSuccessful();
        $proposal = AgentLearningProposal::query()->sole();

        $this->travel(15)->days();
        $this->postJson($this->url("proposals/{$proposal->getKey()}/approve"))->assertStatus(409);

        $this->artisan('agents:learn')->assertSuccessful();
        $this->assertSame(AgentLearningProposal::STATUS_EXPIRED, $proposal->fresh()->status);
        $this->assertSame(0, PropertyKnowledgeEntry::query()->count());
    }

    // ------------------------------------------------------------------
    // What it never does
    // ------------------------------------------------------------------

    public function test_the_review_never_sends_never_edits_the_knowledge_base_and_never_touches_auto_reply_settings(): void
    {
        // A live agent with automatic replies on, so "learning never touches
        // the auto-reply settings" is asserted against something real.
        app(AgentBriefStore::class)->save($this->property, [
            'enabled' => true,
            'automatic_guest_replies' => true,
            'auto_send' => ['amenity'],
        ]);
        $this->switchOn();
        $thread = $this->parkingThread();
        $this->wifiThread();

        $settingsBefore = $this->property->fresh()->settings;
        $since = $settingsBefore['agent']['automatic_replies_since'] ?? null;
        $this->assertNotNull($since);
        $messagesBefore = Message::query()->count();

        $this->artisan('agents:learn')->assertSuccessful();
        $this->assertSame(2, AgentLearningProposal::query()->count());

        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        Http::assertNothingSent();
        $this->assertSame($messagesBefore, Message::query()->count());
        $this->assertSame(0, PropertyKnowledgeEntry::query()->count());

        $after = $this->property->fresh();
        $this->assertSame($settingsBefore, $after->settings);
        $this->assertSame($since, $after->settings['agent']['automatic_replies_since']);
        $this->assertSame(Conversation::STATUS_CLOSED, $thread->fresh()->status);

        // Approving writes the knowledge base and still sends nothing.
        $this->postJson($this->url('proposals/'.AgentLearningProposal::query()->firstOrFail()->getKey().'/approve'))->assertOk();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertSame($settingsBefore, $this->property->fresh()->settings);
    }

    // ------------------------------------------------------------------
    // Schedule
    // ------------------------------------------------------------------

    public function test_it_runs_on_the_configured_days_at_the_propertys_local_hour_once_per_slot(): void
    {
        // Tokyo is nine hours ahead: six on Monday morning there is nine on
        // Sunday evening in UTC, when a server-clock schedule would never fire.
        $this->property->forceFill(['timezone' => 'Asia/Tokyo'])->save();
        $this->switchOn();

        $this->travelTo(CarbonImmutable::parse('2026-12-14 05:59:00', 'Asia/Tokyo'));
        $this->artisan('agents:learn')->assertSuccessful();
        $this->assertSame(0, AgentLearningRun::query()->count(), 'Not before the local hour.');

        $this->travelTo(CarbonImmutable::parse('2026-12-14 06:00:00', 'Asia/Tokyo'));
        $this->artisan('agents:learn')->assertSuccessful();
        $this->travel(15)->minutes();
        $this->artisan('agents:learn')->assertSuccessful();
        $this->travel(6)->hours();
        $this->artisan('agents:learn')->assertSuccessful();

        $runs = AgentLearningRun::query()->get();
        $this->assertCount(1, $runs, 'One run per slot, however many ticks land in it.');
        $this->assertSame('2026-12-14', $runs->first()->window_key);
        $this->assertSame(AgentLearningRun::STATUS_COMPLETED, $runs->first()->status);

        $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00:00', 'Asia/Tokyo'));
        $this->artisan('agents:learn')->assertSuccessful();
        $this->assertSame(1, AgentLearningRun::query()->count(), 'Tuesday is not a run day.');

        $this->travelTo(CarbonImmutable::parse('2026-12-17 06:01:00', 'Asia/Tokyo'));
        $this->artisan('agents:learn')->assertSuccessful();
        $this->assertSame(['2026-12-14', '2026-12-17'], AgentLearningRun::query()->orderBy('window_key')->pluck('window_key')->all());
    }

    public function test_a_property_can_choose_its_own_days_and_hour(): void
    {
        $this->patchJson($this->url(), ['enabled' => true, 'days' => [3], 'hour' => 22])
            ->assertOk()
            ->assertJsonPath('data.days', [3])
            ->assertJsonPath('data.hour', 22);

        // Monday at six: not this property's slot any more.
        $this->artisan('agents:learn')->assertSuccessful();
        $this->assertSame(0, AgentLearningRun::query()->count());

        $this->travelTo(CarbonImmutable::parse('2026-12-16 22:10:00', 'Europe/Lisbon'));
        $this->artisan('agents:learn')->assertSuccessful();
        $this->assertSame('2026-12-16', AgentLearningRun::query()->sole()->window_key);
    }

    // ------------------------------------------------------------------
    // Notifications
    // ------------------------------------------------------------------

    public function test_one_notification_per_run_with_proposals_and_none_without(): void
    {
        $manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $this->switchOn();
        $this->parkingThread();
        $this->wifiThread();

        $this->artisan('agents:learn')->assertSuccessful();

        $this->assertSame(2, AgentLearningProposal::query()->count());
        $sent = Notification::query()->where('type', 'agent.learning')->get();
        // One for the one person who may decide, for the whole run.
        $this->assertCount(1, $sent);
        $this->assertSame($this->admin->getKey(), $sent->first()->user_id);
        $this->assertStringContainsString('2 things', $sent->first()->title);
        $this->assertSame('/agent?property='.$this->property->getKey(), $sent->first()->url);
        $this->assertFalse(Notification::query()->where('user_id', $manager->getKey())->where('type', 'agent.learning')->exists());

        // Thursday: nothing new to read, so nothing to say.
        $this->travelTo(CarbonImmutable::parse('2026-12-17 06:05:00', 'Europe/Lisbon'));
        $this->artisan('agents:learn')->assertSuccessful();
        $this->assertSame(2, AgentLearningRun::query()->count());
        $this->assertSame(1, Notification::query()->where('type', 'agent.learning')->count());
    }

    // ------------------------------------------------------------------
    // Permission
    // ------------------------------------------------------------------

    public function test_only_the_agents_management_permission_may_switch_it_on_approve_or_reject(): void
    {
        $this->switchOn();
        $this->parkingThread();
        $this->artisan('agents:learn')->assertSuccessful();
        $proposal = AgentLearningProposal::query()->sole();

        $manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $this->actingAsUser($manager, $this->organization);

        $this->getJson($this->url())->assertOk()->assertJsonPath('data.may_manage', false);
        $this->getJson($this->url('proposals'))->assertOk()->assertJsonPath('meta.waiting', 1);

        $this->patchJson($this->url(), ['enabled' => false])->assertForbidden();
        $this->postJson($this->url("proposals/{$proposal->getKey()}/approve"))->assertForbidden();
        $this->postJson($this->url("proposals/{$proposal->getKey()}/reject"))->assertForbidden();
        $this->postJson($this->url('run'))->assertForbidden();

        $this->assertSame(AgentLearningProposal::STATUS_PROPOSED, $proposal->fresh()->status);
        $this->assertTrue(AgentLearningSetting::query()->sole()->enabled);
        $this->assertSame(0, PropertyKnowledgeEntry::query()->count());
    }

    public function test_switching_it_on_records_who_and_when_and_reviewing_now_needs_it_on(): void
    {
        $this->postJson($this->url('run'))->assertStatus(422);

        $this->patchJson($this->url(), ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.enabled_by', 'Yasser Example')
            ->assertJsonPath('data.may_manage', true);

        $setting = AgentLearningSetting::query()->sole();
        $this->assertSame($this->admin->getKey(), $setting->enabled_by_id);
        $this->assertSame(now()->toDateTimeString(), $setting->enabled_at?->toDateTimeString());

        $this->postJson($this->url('run'))
            ->assertCreated()
            ->assertJsonPath('data.trigger', 'manual')
            ->assertJsonPath('data.status', 'completed');

        $this->patchJson($this->url(), ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
        $this->assertSame($this->admin->getKey(), AgentLearningSetting::query()->sole()->disabled_by_id);
    }

    // ------------------------------------------------------------------

    private function switchOn(): void
    {
        $this->patchJson($this->url(), ['enabled' => true])->assertOk();
    }

    private function scripted(): ScriptedAIProvider
    {
        $provider = new ScriptedAIProvider;

        $this->app->make(AIProviderRegistry::class)
            ->register('scripted', static fn (): ScriptedAIProvider => $provider);
        config()->set('pms.providers.ai', 'scripted');

        return $provider;
    }

    private function url(string $path = ''): string
    {
        return rtrim("/api/v1/properties/{$this->property->getKey()}/agent/learning/{$path}", '/');
    }

    /**
     * A guest asks where to park, the agent holds its reply, and a member of
     * staff answers. Closed two days ago. The guest's name, email, phone,
     * booking code and a door code are all in there to be scrubbed.
     */
    private function parkingThread(): Conversation
    {
        return $this->thread([
            ['guest', 'Hello, this is Delicia Moreau, booking HMEXAMPLE42. My email is '.self::GUEST_EMAIL.' and my phone is '.self::GUEST_PHONE.'. Where can we park the car?'],
            ['handoff', 'Automatic reply held for review.'],
            ['note', 'Automatic reply held for review: no parking facts.'],
            ['staff', "Hi Delicia,\nParking is in the garage under the building, space 12. The garage door code is 4512.\nBest,\nYasser"],
            ['guest', 'Thanks!'],
        ]);
    }

    private function wifiThread(): Conversation
    {
        return $this->thread([
            ['guest', 'Hi, the wifi is not working in the bedroom.'],
            ['bot', 'Sorry to hear that. Someone will look into it.'],
            ['staff', 'The router is in the hall cupboard; switch it off and on again and the bedroom picks it up.'],
        ]);
    }

    /**
     * @param  list<array{0: string, 1: string}>  $turns
     */
    private function thread(array $turns, string $status = Conversation::STATUS_CLOSED): Conversation
    {
        $guest = Guest::query()->create([
            'organization_id' => $this->organization->getKey(),
            'first_name' => 'Delicia',
            'last_name' => 'Moreau',
            'email' => self::GUEST_EMAIL,
            'phone' => self::GUEST_PHONE,
        ]);

        $conversation = Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'guest_id' => $guest->getKey(),
            'participant_type' => 'guest',
            'status' => $status,
        ]);

        $at = CarbonImmutable::now()->subDays(2)->subHours(count($turns));
        $last = null;

        foreach ($turns as [$role, $body]) {
            $at = $at->addHour();

            if ($role === 'handoff') {
                AgentActivity::query()->create([
                    'organization_id' => $this->organization->getKey(),
                    'property_id' => $this->property->getKey(),
                    'conversation_id' => $conversation->getKey(),
                    'kind' => AgentActivity::KIND_HELD,
                    'summary' => $body,
                    'is_autonomous' => true,
                    'occurred_at' => $at,
                ]);

                continue;
            }

            Message::query()->create([
                'organization_id' => $this->organization->getKey(),
                'conversation_id' => $conversation->getKey(),
                'transport' => 'manual',
                'body' => $body,
                'sent_at' => $at,
                'status' => 'delivered',
                ...match ($role) {
                    'guest' => ['direction' => Message::INBOUND, 'author_type' => 'guest', 'author_name' => 'Delicia Moreau'],
                    'bot' => ['direction' => Message::OUTBOUND, 'author_type' => 'ai', 'is_ai_generated' => true, 'metadata' => ['automatic_reply_to' => 'x']],
                    'note' => ['direction' => Message::OUTBOUND, 'author_type' => 'user', 'is_internal_note' => true],
                    default => ['direction' => Message::OUTBOUND, 'author_type' => 'user', 'user_id' => $this->admin->getKey()],
                },
            ]);
            $last = $at;
        }

        $conversation->forceFill([
            'last_message_at' => $last,
            'messages_count' => count($turns),
        ])->save();

        return $conversation->fresh();
    }
}
