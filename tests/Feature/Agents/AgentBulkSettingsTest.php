<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\Models\AgentLearningSetting;
use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Channels\Services\InquiryAutoApproval;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reviews\Models\ReviewReplySetting;
use App\Domain\Users\Models\Permission;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The multi-select bar's other switches: inquiry pre-approval, learning and
 * review replies, flipped on several agents in one request.
 *
 * The promise is the hub's own: each agent is checked exactly as its own
 * screen checks it, answers for itself, and is stamped and audited the same
 * way. Hostex properties say plainly that they cannot pre-approve, and
 * Automatic review replies need a second yes. Every name here is made up;
 * nothing is sent anywhere.
 */
class AgentBulkSettingsTest extends TestCase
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

    public function test_each_card_says_how_its_other_switches_are_set(): void
    {
        $channex = $this->property('Channex Flat', ['enabled' => true], 'channex');
        $hostex = $this->property('Hostex Flat', ['enabled' => true], 'hostex');
        $loose = $this->property('Unconnected Flat');

        AgentLearningSetting::query()->create(['organization_id' => $this->organization->id, 'property_id' => $channex->id, 'enabled' => true]);
        ReviewReplySetting::choose($hostex, ReviewReplySetting::DRAFT, $this->admin->id);

        $response = $this->hub();
        $cards = collect($response->json('data'))->keyBy('property_id');

        $this->assertSame(['enabled' => false, 'supported' => true, 'unsupported_reason' => null], $cards[$channex->id]['inquiry_preapproval']);
        $this->assertFalse($cards[$hostex->id]['inquiry_preapproval']['supported']);
        $this->assertStringContainsString('Hostex, which cannot pre-approve', $cards[$hostex->id]['inquiry_preapproval']['unsupported_reason']);
        $this->assertStringContainsString('not connected through Channex', $cards[$loose->id]['inquiry_preapproval']['unsupported_reason']);

        $this->assertTrue($cards[$channex->id]['learning']['enabled']);
        $this->assertFalse($cards[$hostex->id]['learning']['enabled']);
        $this->assertSame('off', $cards[$channex->id]['review_replies']['mode']);
        $this->assertSame('draft', $cards[$hostex->id]['review_replies']['mode']);

        // The bar is told every setting and whether this person may use it.
        $settings = collect($response->json('meta.settings'))->keyBy('key');
        $this->assertSame(
            ['enabled', 'automatic_guest_replies', 'inquiry_preapproval', 'learning', 'review_replies'],
            $settings->keys()->all(),
        );
        $this->assertTrue($settings['learning']['allowed']);
        $this->assertSame(['off', 'draft', 'automatic'], array_column($settings['review_replies']['modes'], 'key'));

        $manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $managerSettings = collect($this->actingAsUser($manager, $this->organization)->getJson('/api/v1/agents')
            ->assertOk()->json('meta.settings'))->keyBy('key');
        // Learning is the account holder's to switch: no role below admin has it.
        $this->assertFalse($managerSettings['learning']['allowed']);
        $this->assertNotNull($managerSettings['learning']['why_not']);
        $this->assertTrue($managerSettings['inquiry_preapproval']['allowed']);
    }

    /*
    |--------------------------------------------------------------------------
    | Inquiry pre-approval
    |--------------------------------------------------------------------------
    */

    public function test_inquiry_pre_approval_turns_on_for_channex_and_says_why_not_for_the_rest(): void
    {
        $channex = $this->property('Channex Flat', ['enabled' => true], 'channex');
        $hostex = $this->property('Hostex Flat', ['enabled' => true], 'hostex');
        $agentOff = $this->property('Sleeping Flat', ['enabled' => false], 'channex');

        $response = $this->bulk([$channex->id, $hostex->id, $agentOff->id], 'inquiry_preapproval', ['value' => true])->assertOk();
        $results = collect($response->json('data'))->keyBy('property_id');

        $this->assertTrue($results[$channex->id]['ok']);
        $this->assertTrue($results[$channex->id]['changed']);
        $this->assertSame('This property’s Airbnb inquiries come through Hostex, which cannot pre-approve from Habitat. Answer them on Airbnb.', $results[$hostex->id]['reason']);
        $this->assertFalse($results[$hostex->id]['ok']);
        $this->assertStringContainsString('The agent is off', $results[$agentOff->id]['reason']);
        $response->assertJsonPath('meta.changed', 1)->assertJsonPath('meta.refused', 2);

        // Stamped with who and when, exactly like its own switch.
        $agent = $channex->fresh()->settings['agent'];
        $this->assertTrue($agent[InquiryAutoApproval::ENABLED]);
        $this->assertSame($this->admin->id, $agent[InquiryAutoApproval::AUTHORIZED_BY]);
        $this->assertNotNull($agent[InquiryAutoApproval::SINCE]);
        $this->assertTrue($agent['enabled'], 'Nothing else on the brief moved.');
        $this->assertFalse(app(InquiryAutoApproval::class)->enabledFor($hostex->fresh()));
        $this->assertFalse(app(InquiryAutoApproval::class)->enabledFor($agentOff->fresh()));

        // Again is not a new go-live; off clears the stamp.
        $this->bulk([$channex->id], 'inquiry_preapproval', ['value' => true])
            ->assertJsonPath('data.0.changed', false)->assertJsonPath('data.0.reason', 'Already on.');
        $this->bulk([$channex->id, $hostex->id], 'inquiry_preapproval', ['value' => false])
            ->assertJsonPath('data.0.changed', true)
            ->assertJsonPath('data.1.ok', true)
            ->assertJsonPath('data.1.reason', 'Already off.');
        $this->assertFalse(app(InquiryAutoApproval::class)->enabledFor($channex->fresh()));

        $this->assertDatabaseCount('messages', 0);
        Http::assertNothingSent();
    }

    public function test_inquiry_pre_approval_needs_the_right_to_message_guests_either_way(): void
    {
        $channex = $this->property('Channex Flat', ['enabled' => true], 'channex');
        $manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $this->deny($manager, 'messages.send');

        foreach ([true, false] as $value) {
            $this->actingAsUser($manager, $this->organization)
                ->postJson('/api/v1/agents/bulk', ['property_ids' => [$channex->id], 'setting' => 'inquiry_preapproval', 'value' => $value])
                ->assertOk()
                ->assertJsonPath('data.0.ok', false)
                ->assertJsonPath('data.0.reason', 'Letting the agent pre-approve inquiries needs permission to message guests.');
        }

        // Its own route refuses the same person.
        $this->actingAsUser($manager, $this->organization)
            ->patchJson("/api/v1/properties/{$channex->id}/agent/inquiry-preapproval", ['enabled' => true])
            ->assertForbidden();
        $this->assertFalse(app(InquiryAutoApproval::class)->enabledFor($channex->fresh()));
    }

    /*
    |--------------------------------------------------------------------------
    | Learning
    |--------------------------------------------------------------------------
    */

    public function test_learning_switches_through_its_own_schedule_and_is_audited(): void
    {
        $first = $this->property('First');
        $second = $this->property('Second');

        $this->bulk([$first->id, $second->id], 'learning', ['value' => true])
            ->assertOk()
            ->assertJsonPath('meta.changed', 2);

        foreach ([$first, $second] as $property) {
            $setting = AgentLearningSetting::query()->where('property_id', $property->id)->sole();
            $this->assertTrue($setting->enabled);
            $this->assertSame($this->admin->id, $setting->enabled_by_id);
            $this->assertSame(1, AuditLog::query()
                ->where('auditable_id', $property->id)
                ->where('action', 'property.agent_learning_changed')
                ->count());
        }

        $this->bulk([$first->id], 'learning', ['value' => false])->assertJsonPath('data.0.changed', true);
        $this->assertFalse(AgentLearningSetting::query()->where('property_id', $first->id)->sole()->enabled);
    }

    public function test_learning_needs_permission_to_manage_agents(): void
    {
        $property = $this->property('Any');
        $manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);

        $this->actingAsUser($manager, $this->organization)
            ->postJson('/api/v1/agents/bulk', ['property_ids' => [$property->id], 'setting' => 'learning', 'value' => true])
            ->assertOk()
            ->assertJsonPath('data.0.ok', false)
            ->assertJsonPath('data.0.reason', 'Switching learning on or off needs permission to manage agent learning.');

        $this->assertSame(0, AgentLearningSetting::query()->count());
    }

    /*
    |--------------------------------------------------------------------------
    | Review replies
    |--------------------------------------------------------------------------
    */

    public function test_review_replies_move_between_off_and_draft(): void
    {
        $first = $this->property('First');
        $second = $this->property('Second');

        $this->bulk([$first->id, $second->id], 'review_replies', ['mode' => 'draft'])
            ->assertOk()
            ->assertJsonPath('meta.mode', 'draft')
            ->assertJsonPath('meta.changed', 2);

        $this->assertSame(ReviewReplySetting::DRAFT, ReviewReplySetting::modeFor($first->id));
        $this->assertNotNull(ReviewReplySetting::forProperty($first->id)?->mode_since);
        $this->assertSame(1, AuditLog::query()->where('auditable_id', $first->id)->where('action', 'review.reply_mode_changed')->count());

        $this->bulk([$first->id], 'review_replies', ['mode' => 'draft'])
            ->assertJsonPath('data.0.reason', 'Already Draft for approval.');
        $this->bulk([$first->id], 'review_replies', ['mode' => 'off'])->assertJsonPath('data.0.changed', true);
        $this->assertSame(ReviewReplySetting::OFF, ReviewReplySetting::modeFor($first->id));
    }

    public function test_automatic_review_replies_need_a_second_yes(): void
    {
        $property = $this->property('Any');

        $this->bulk([$property->id], 'review_replies', ['mode' => 'automatic'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('confirm_automatic');
        $this->bulk([$property->id], 'review_replies', ['mode' => 'automatic', 'confirm_automatic' => false])
            ->assertStatus(422);
        $this->assertSame(ReviewReplySetting::OFF, ReviewReplySetting::modeFor($property->id));

        $this->bulk([$property->id], 'review_replies', ['mode' => 'automatic', 'confirm_automatic' => true])
            ->assertOk()
            ->assertJsonPath('data.0.changed', true);
        $this->assertSame(ReviewReplySetting::AUTOMATIC, ReviewReplySetting::modeFor($property->id));
        $this->assertDatabaseCount('messages', 0);
    }

    public function test_review_replies_need_their_own_permission(): void
    {
        $property = $this->property('Any');
        $manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $this->deny($manager, 'reviews.auto_reply');

        $this->actingAsUser($manager, $this->organization)
            ->postJson('/api/v1/agents/bulk', ['property_ids' => [$property->id], 'setting' => 'review_replies', 'mode' => 'draft'])
            ->assertOk()
            ->assertJsonPath('data.0.ok', false)
            ->assertJsonPath('data.0.reason', 'Choosing how the bot answers reviews needs permission to set review replies.');

        $this->assertSame(ReviewReplySetting::OFF, ReviewReplySetting::modeFor($property->id));
        $this->bulk([$property->id], 'review_replies', ['mode' => 'sometimes'])->assertStatus(422)->assertJsonValidationErrors('mode');
    }

    public function test_a_login_limited_to_some_properties_changes_only_those(): void
    {
        $mine = $this->property('Mine', ['enabled' => true], 'channex');
        $theirs = $this->property('Theirs', ['enabled' => true], 'channex');
        $limited = $this->limitedTo($mine);

        foreach ([['setting' => 'inquiry_preapproval', 'value' => true], ['setting' => 'review_replies', 'mode' => 'draft']] as $change) {
            $results = collect($this->actingAsUser($limited, $this->organization)
                ->postJson('/api/v1/agents/bulk', ['property_ids' => [$mine->id, $theirs->id], ...$change])
                ->assertOk()->json('data'))->keyBy('property_id');

            $this->assertTrue($results[$mine->id]['ok'], json_encode($change));
            $this->assertFalse($results[$theirs->id]['ok'], json_encode($change));
        }

        $this->assertTrue(app(InquiryAutoApproval::class)->enabledFor($mine->fresh()));
        $this->assertFalse(app(InquiryAutoApproval::class)->enabledFor($theirs->fresh()));
        $this->assertSame(ReviewReplySetting::OFF, ReviewReplySetting::modeFor($theirs->id));
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /** @param  array<string, mixed>  $brief */
    private function property(string $name, array $brief = [], ?string $channel = null): Property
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

        if ($channel !== null) {
            $listing = Listing::factory()->published()->create([
                'organization_id' => $this->organization->id,
                'property_id' => $property->id,
            ]);
            $account = ChannelAccount::query()->firstOrCreate(
                ['organization_id' => $this->organization->id, 'channel' => $channel],
                ['name' => ucfirst($channel), 'status' => ChannelAccount::STATUS_CONNECTED, 'credentials' => ['access_token' => 'test-key']],
            );
            ChannelListing::query()->create([
                'organization_id' => $this->organization->id,
                'channel_account_id' => $account->id,
                'property_id' => $property->id,
                'listing_id' => $listing->id,
                'external_listing_id' => $channel.'-'.$property->id,
            ]);
        }

        return $property->fresh();
    }

    private function hub(): TestResponse
    {
        return $this->actingAsUser($this->admin, $this->organization)->getJson('/api/v1/agents')->assertOk();
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, mixed>  $change
     */
    private function bulk(array $ids, string $setting, array $change): TestResponse
    {
        return $this->actingAsUser($this->admin, $this->organization)
            ->postJson('/api/v1/agents/bulk', ['property_ids' => $ids, 'setting' => $setting, ...$change]);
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
