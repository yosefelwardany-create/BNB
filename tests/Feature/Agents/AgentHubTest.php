<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Agents\Services\AgentRoster;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Guests\Models\Guest;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\Permission;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The hub: every agent at once, and one switch flipped on several of them.
 *
 * Two promises are worth protecting. The word on each card means one precise
 * thing, so an operator can trust "on" to mean it will answer a guest by
 * itself. And a switch flipped on twenty agents is checked, stamped and audited
 * exactly as if it had been flipped on each one's own settings — with every
 * agent that could not take it named, and the reason said plainly.
 */
class AgentHubTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Http::preventStrayRequests();

        $this->organization = $this->createOrganization();
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
    }

    /*
    |--------------------------------------------------------------------------
    | The cards
    |--------------------------------------------------------------------------
    */

    public function test_each_card_says_what_its_agent_is_doing(): void
    {
        $off = $this->property('Off Flat');
        $drafting = $this->property('Drafting Flat', ['enabled' => true]);
        $live = $this->property('Live Flat', $this->live());
        $noSubject = $this->property('Unready Flat', ['enabled' => true, 'automatic_guest_replies' => true, 'may_do' => ['send_message']]);
        $waiting = $this->property('Waiting Flat', $this->live());
        $this->handedOver($waiting, 'held');
        $archived = $this->property('Archived Flat', $this->live());
        $archived->forceFill(['status' => 'archived'])->save();

        $agents = collect($this->hub()->json('data'))->keyBy('property_id');

        $this->assertSame(AgentRoster::STATUS_OFF, $agents[$off->id]['status']);
        $this->assertSame(AgentRoster::STATUS_DRAFTING_ONLY, $agents[$drafting->id]['status']);
        $this->assertSame(AgentRoster::STATUS_ON, $agents[$live->id]['status']);
        $this->assertSame(AgentRoster::STATUS_NEEDS_ATTENTION, $agents[$waiting->id]['status']);

        // Switched on but unable to reply is drafting, and says why, rather than
        // a reassuring "on" over an agent that will never answer anybody.
        $this->assertSame(AgentRoster::STATUS_DRAFTING_ONLY, $agents[$noSubject->id]['status']);
        $this->assertTrue($agents[$noSubject->id]['automatic_replies']);
        $this->assertFalse($agents[$noSubject->id]['replies_on_its_own']);
        $this->assertStringContainsString('no subject', $agents[$noSubject->id]['auto_reply_blocker']);

        $this->assertArrayNotHasKey($archived->id, $agents->all());
        $this->assertSame('Live Flat', $agents[$live->id]['property']['name']);
        $this->assertSame(['enabled', 'automatic_guest_replies'], array_column($this->hub()->json('meta.switches'), 'key'));
    }

    public function test_the_status_rule_puts_a_waiting_guest_first_and_needs_three_things_for_on(): void
    {
        $live = AgentBrief::fromSettings(['agent' => $this->live()]);
        $off = AgentBrief::fromSettings(['agent' => [...$this->live(), 'enabled' => false]]);

        $this->assertSame('on', AgentRoster::status($live, 0));
        $this->assertSame('needs_attention', AgentRoster::status($live, 1));
        // Off with a guest still waiting from when it was on: the guest wins.
        $this->assertSame('needs_attention', AgentRoster::status($off, 2));
        $this->assertSame('off', AgentRoster::status($off, 0));

        foreach ([
            ['automatic_guest_replies' => false],
            ['auto_send' => []],
            ['may_do' => []],
        ] as $missing) {
            $brief = AgentBrief::fromSettings(['agent' => [...$this->live(), ...$missing]]);
            $this->assertSame('drafting_only', AgentRoster::status($brief, 0), json_encode($missing));
        }
    }

    public function test_notable_items_are_sorted_into_kinds_with_counts_and_the_newest_five(): void
    {
        $property = $this->property('Busy Flat', $this->live());
        $guest = Guest::query()->create([
            'first_name' => 'Maria', 'last_name' => 'Gomes',
            'email' => 'maria.gomes@example.test', 'phone' => '+351 912 345 678',
        ]);

        $held = [];
        foreach (range(1, 6) as $minutes) {
            $held[] = $this->handedOver($property, 'held', $guest, now()->subMinutes($minutes));
        }
        $failed = $this->handedOver($property, 'failed', $guest);
        $handed = $this->handedOver($property, null, $guest);
        // Answered by a person: no longer anybody's problem, so not counted.
        $this->handedOver($property, 'held', $guest)->forceFill(['needs_human_at' => null])->save();
        $this->proposal($property, 'Parking');

        $response = $this->hub();
        $card = collect($response->json('data'))->firstWhere('property_id', $property->id);

        $this->assertSame(6, $card['notable']['held']['count']);
        $this->assertCount(AgentRoster::ITEMS_PER_KIND, $card['notable']['held']['items']);
        $this->assertSame($held[0]->id, $card['notable']['held']['items'][0]['conversation_id'], 'Newest first.');
        $this->assertSame($failed->id, $card['notable']['errors']['items'][0]['conversation_id']);
        $this->assertSame($handed->id, $card['notable']['handoffs']['items'][0]['conversation_id']);
        $this->assertSame(1, $card['notable']['approvals']['count']);
        $this->assertSame('Parking', $card['notable']['approvals']['items'][0]['topic']);
        $this->assertSame(9, $card['notable']['total']);

        // Enough to recognise the thread, and never a way to contact the guest.
        $this->assertSame('Maria G.', $card['notable']['held']['items'][0]['guest']);
        $this->assertStringNotContainsString('maria.gomes@example.test', $response->getContent());
        $this->assertStringNotContainsString('912 345', $response->getContent());
    }

    public function test_the_list_costs_the_same_number_of_queries_for_two_agents_or_six(): void
    {
        $count = function (): int {
            // Once to settle the permission cache, which is not this list's cost.
            $this->hub();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->hub();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        foreach (range(1, 2) as $i) {
            $this->handedOver($this->property("Flat {$i}", $this->live()), 'held');
        }
        $few = $count();

        foreach (range(3, 6) as $i) {
            $property = $this->property("Flat {$i}", $this->live());
            $this->handedOver($property, 'failed');
            $this->proposal($property, "Topic {$i}");
        }
        $many = $count();

        $this->assertSame($few, $many);
    }

    public function test_a_login_limited_to_some_properties_sees_only_their_agents(): void
    {
        $mine = $this->property('Mine', $this->live());
        $theirs = $this->property('Theirs', $this->live());
        $this->handedOver($theirs, 'held');

        $limited = $this->limitedTo($mine);

        $ids = array_column($this->actingAsUser($limited, $this->organization)
            ->getJson('/api/v1/agents')->assertOk()->json('data'), 'property_id');

        $this->assertSame([$mine->id], $ids);
    }

    public function test_without_the_inbox_the_counts_stay_and_the_threads_are_not_named(): void
    {
        $property = $this->property('Quiet Flat', $this->live());
        $this->handedOver($property, 'held');
        // Sees the properties, not the inbox. (The cleaner role used to be
        // this example; since round 9 it sees no properties at all.)
        $technician = $this->createUser($this->organization, [RoleRegistry::MAINTENANCE]);

        $response = $this->actingAsUser($technician, $this->organization)->getJson('/api/v1/agents')->assertOk();

        $response->assertJsonPath('meta.inbox_items_visible', false);
        $response->assertJsonPath('data.0.status', 'needs_attention');
        $response->assertJsonPath('data.0.notable.held.count', 1);
        $response->assertJsonPath('data.0.notable.held.items', []);
    }

    /*
    |--------------------------------------------------------------------------
    | The switches
    |--------------------------------------------------------------------------
    */

    public function test_turning_several_agents_on_changes_each_one_and_audits_it(): void
    {
        $first = $this->property('First');
        $second = $this->property('Second');

        $response = $this->bulk([$first->id, $second->id], 'enabled', true)->assertOk();

        $response->assertJsonPath('data.0.ok', true);
        $response->assertJsonPath('data.0.changed', true);
        $response->assertJsonPath('data.1.property_id', $second->id);
        $response->assertJsonPath('meta.changed', 2);

        foreach ([$first, $second] as $property) {
            $this->assertTrue(app(AgentBriefStore::class)->for($property->fresh())->enabled);

            // Through the model, like the settings form: somebody will later
            // want to know who switched the agent on.
            $audit = AuditLog::query()
                ->where('auditable_id', $property->id)
                ->where('action', 'property.updated')
                ->sole();
            $settings = $audit->new_values['settings'];
            $this->assertSame($this->admin->id, $audit->user_id);
            $this->assertTrue(json_decode(is_string($settings) ? $settings : json_encode($settings), true)['agent']['enabled']);
        }

        $this->bulk([$first->id], 'enabled', false)->assertOk()->assertJsonPath('data.0.changed', true);
        $this->assertFalse(app(AgentBriefStore::class)->for($first->fresh())->enabled);
    }

    public function test_automatic_replies_get_the_same_go_live_stamp_as_the_settings_form(): void
    {
        $property = $this->property('Ready', [...$this->live(), 'automatic_guest_replies' => false]);

        $this->travelTo(now()->startOfMinute());
        $this->bulk([$property->id], 'automatic_guest_replies', true)->assertOk()->assertJsonPath('data.0.ok', true);

        $agent = $property->fresh()->settings['agent'];
        $this->assertTrue($agent['automatic_guest_replies']);
        $this->assertSame(now()->toISOString(), $agent['automatic_replies_since']);
        $this->assertSame($this->admin->id, $agent['automatic_replies_authorized_by']);

        // Switching it on again is not a new go-live: older messages stay old.
        $this->travel(5)->minutes();
        $this->bulk([$property->id], 'automatic_guest_replies', true)
            ->assertJsonPath('data.0.ok', true)
            ->assertJsonPath('data.0.changed', false)
            ->assertJsonPath('data.0.reason', 'Already on.');
        $this->assertSame($agent['automatic_replies_since'], $property->fresh()->settings['agent']['automatic_replies_since']);

        $this->bulk([$property->id], 'automatic_guest_replies', false)->assertJsonPath('data.0.changed', true);
        $this->assertNull($property->fresh()->settings['agent']['automatic_replies_since']);

        // Nothing went to anybody, and nothing else on the brief moved.
        $this->assertDatabaseCount('messages', 0);
        Queue::assertNothingPushed();
        $this->assertSame(['amenity'], $property->fresh()->settings['agent']['auto_send']);
    }

    public function test_an_agent_that_could_not_reply_on_its_own_is_refused_with_the_reason(): void
    {
        $ready = $this->property('Ready', [...$this->live(), 'automatic_guest_replies' => false]);
        $noSubject = $this->property('No subject', ['enabled' => true, 'may_do' => ['send_message']]);
        $off = $this->property('Switched off', ['enabled' => false, 'auto_send' => ['amenity'], 'may_do' => ['send_message']]);
        $mayNotSend = $this->property('May not send', ['enabled' => true, 'auto_send' => ['amenity']]);

        $response = $this->bulk(
            [$ready->id, $noSubject->id, $off->id, $mayNotSend->id, 'prp_missing'],
            'automatic_guest_replies',
            true,
        )->assertOk();

        $results = collect($response->json('data'))->keyBy('property_id');

        $this->assertTrue($results[$ready->id]['ok']);
        $this->assertFalse($results[$noSubject->id]['ok']);
        $this->assertStringContainsString('No subject is chosen', $results[$noSubject->id]['reason']);
        $this->assertStringContainsString('The agent is off', $results[$off->id]['reason']);
        $this->assertStringContainsString('not allowed to send messages', $results[$mayNotSend->id]['reason']);
        $this->assertSame('This property was not found.', $results['prp_missing']['reason']);
        $response->assertJsonPath('meta.refused', 4);

        // Refused means untouched, stamp and all.
        foreach ([$noSubject, $off, $mayNotSend] as $property) {
            $this->assertArrayNotHasKey('automatic_replies_since', $property->fresh()->settings['agent']);
            $this->assertFalse((bool) ($property->fresh()->settings['agent']['automatic_guest_replies'] ?? false));
        }
    }

    public function test_each_property_is_authorised_like_its_own_settings(): void
    {
        $mine = $this->property('Mine');
        $theirs = $this->property('Theirs');
        ['organization' => $elsewhere] = $this->createTenantWithAdmin();
        $foreign = Property::factory()->active()->create(['organization_id' => $elsewhere->id]);
        $this->actingForOrganization($this->organization);

        $limited = $this->limitedTo($mine);

        $response = $this->actingAsUser($limited, $this->organization)
            ->postJson('/api/v1/agents/bulk', ['property_ids' => [$mine->id, $theirs->id, $foreign->id], 'setting' => 'enabled', 'value' => true])
            ->assertOk();

        $results = collect($response->json('data'))->keyBy('property_id');
        $this->assertTrue($results[$mine->id]['ok']);
        $this->assertSame('You may not change this property’s agent.', $results[$theirs->id]['reason']);
        // Another account's property is not confirmed to exist.
        $this->assertSame('This property was not found.', $results[$foreign->id]['reason']);
        $this->assertFalse(app(AgentBriefStore::class)->for($theirs->fresh())->enabled);
    }

    public function test_automatic_replies_need_the_right_to_send_messages_on_either_road(): void
    {
        $property = $this->property('Ready', [...$this->live(), 'automatic_guest_replies' => false]);
        $manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $this->deny($manager, 'messages.send');

        $this->actingAsUser($manager, $this->organization)
            ->postJson('/api/v1/agents/bulk', ['property_ids' => [$property->id], 'setting' => 'automatic_guest_replies', 'value' => true])
            ->assertOk()
            ->assertJsonPath('data.0.ok', false)
            ->assertJsonPath('data.0.reason', 'Turning on automatic replies needs permission to send messages.');

        // The settings form's road refuses the same thing, as it always has.
        $this->patchJson("/api/v1/properties/{$property->id}/agent", ['automatic_guest_replies' => true])->assertForbidden();

        // Turning an agent off needs no such thing.
        $this->postJson('/api/v1/agents/bulk', ['property_ids' => [$property->id], 'setting' => 'enabled', 'value' => false])
            ->assertJsonPath('data.0.ok', true);
    }

    public function test_only_the_listed_switches_can_be_flipped_and_only_by_editors(): void
    {
        $property = $this->property('Any');

        $this->bulk([$property->id], 'provider', true)->assertStatus(422)->assertJsonValidationErrors('setting');
        $this->bulk([$property->id], 'may_do', true)->assertStatus(422);
        $this->actingAsUser($this->admin, $this->organization)
            ->postJson('/api/v1/agents/bulk', ['property_ids' => [], 'setting' => 'enabled', 'value' => true])
            ->assertStatus(422);
        $this->postJson('/api/v1/agents/bulk', ['property_ids' => [$property->id], 'setting' => 'enabled'])
            ->assertStatus(422)->assertJsonValidationErrors('value');

        $viewer = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $this->actingAsUser($viewer, $this->organization)
            ->postJson('/api/v1/agents/bulk', ['property_ids' => [$property->id], 'setting' => 'enabled', 'value' => true])
            ->assertForbidden();
        $this->assertFalse(app(AgentBriefStore::class)->for($property->fresh())->enabled);
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /** @return array<string, mixed> A brief that replies on its own. */
    private function live(): array
    {
        return ['enabled' => true, 'automatic_guest_replies' => true, 'auto_send' => ['amenity'], 'may_do' => ['send_message']];
    }

    /** @param  array<string, mixed>  $brief */
    private function property(string $name, array $brief = []): Property
    {
        $this->actingForOrganization($this->organization);
        $property = Property::factory()->active()->create([
            'organization_id' => $this->organization->id,
            'name' => $name,
        ]);

        if ($brief !== []) {
            $this->actingAs($this->admin);
            app(AgentBriefStore::class)->save($property, $brief);
        }

        return $property->fresh();
    }

    private function hub(): TestResponse
    {
        return $this->actingAsUser($this->admin, $this->organization)->getJson('/api/v1/agents')->assertOk();
    }

    /** @param  list<string>  $ids */
    private function bulk(array $ids, string $setting, bool $value): TestResponse
    {
        return $this->actingAsUser($this->admin, $this->organization)
            ->postJson('/api/v1/agents/bulk', ['property_ids' => $ids, 'setting' => $setting, 'value' => $value]);
    }

    /**
     * A conversation handed to a person, and what the bot did with its last guest message.
     */
    private function handedOver(Property $property, ?string $receipt, ?Guest $guest = null, mixed $at = null): Conversation
    {
        $conversation = Conversation::query()->create([
            'organization_id' => $this->organization->id,
            'property_id' => $property->id,
            'guest_id' => $guest?->id,
            'participant_type' => 'guest',
            'channel' => 'hostex',
            'status' => 'open',
        ]);
        $conversation->forceFill([
            'needs_human_at' => $at ?? now(),
            'needs_human_reason' => 'The agent was 61% sure, below this property’s floor of 75%.',
        ])->save();

        if ($receipt !== null) {
            Message::query()->create([
                'organization_id' => $this->organization->id,
                'conversation_id' => $conversation->id,
                'direction' => Message::INBOUND,
                'author_type' => 'guest',
                'transport' => 'channel',
                'body' => 'Is there parking?',
                'sent_at' => now()->subMinutes(10),
                'metadata' => ['automatic_reply' => ['status' => $receipt]],
            ]);
        }

        return $conversation;
    }

    private function proposal(Property $property, string $topic): AgentLearningProposal
    {
        return AgentLearningProposal::query()->create([
            'organization_id' => $this->organization->id,
            'property_id' => $property->id,
            'kind' => AgentLearningProposal::KIND_NEW_ENTRY,
            'topic' => $topic,
            'topic_key' => Str::slug($topic),
            'proposed_content' => 'Free parking on the street after 7pm.',
            'summary' => 'Guests asked where to park; staff answered the street.',
            'source_conversation_ids' => [],
            'origin' => 'heuristic',
            'fingerprint' => hash('sha256', $topic),
            'expires_at' => now()->addWeek(),
        ]);
    }

    private function limitedTo(Property $property): User
    {
        $limited = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($property->id);
        $this->app->make(AccessControl::class)->forget($membership);

        return $limited;
    }

    private function deny(User $user, string $permission): void
    {
        $membership = $user->membershipFor($this->organization);
        $membership->permissionOverrides()->attach(
            Permission::query()->where('name', $permission)->firstOrFail()->getKey(),
            ['effect' => 'deny'],
        );
        $membership->touch();
        $this->app->make(AccessControl::class)->forget($membership);
    }
}
