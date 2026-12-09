<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Agents\Services\BotReplyDiagnosis;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Services\ChannelMessageImporter;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * "Why did the bot not answer this?" in one sentence: the first gate that
 * said no, read the way the reply path reads it. It explains; it changes
 * nothing about what the bot does.
 */
class BotReplyDiagnosisTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $manager;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->organization = $this->createOrganization();
        $this->manager = $this->createUser($this->organization);
        $this->actingAsUser($this->manager, $this->organization);
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        $this->goLiveAt(now()->subDays(2));
    }

    public function test_an_agent_switched_off_is_named(): void
    {
        $conversation = $this->thread();
        $this->guestWrites($conversation);

        $this->assertSame('agent_off', $this->explain($conversation)['code']);
    }

    public function test_automatic_replies_not_switched_on_are_named(): void
    {
        $this->brief(['enabled' => true, 'automatic_guest_replies' => false, 'auto_send' => ['amenity'], 'may_do' => ['send_message']]);
        $conversation = $this->thread();
        $this->guestWrites($conversation);

        $this->assertSame('auto_replies_off', $this->explain($conversation)['code']);
    }

    public function test_a_message_from_before_go_live_is_history(): void
    {
        $this->brief();
        $conversation = $this->thread();
        $this->guestWrites($conversation, now()->subDays(3));

        $result = $this->explain($conversation);
        $this->assertSame('blocked', $result['state']);
        $this->assertSame('before_go_live', $result['code']);
    }

    public function test_a_held_reply_says_why_it_was_held(): void
    {
        $this->brief();
        $conversation = $this->thread();
        $message = $this->guestWrites($conversation);
        $message->forceFill(['metadata' => ['automatic_reply' => ['status' => 'held', 'detail' => 'Not sure about late check-out.']]])->save();

        $result = $this->explain($conversation);
        $this->assertSame('held', $result['state']);
        $this->assertStringContainsString('Not sure about late check-out.', $result['reason']);
        $this->assertSame($message->getKey(), $result['message_id']);
    }

    public function test_a_conversation_waiting_for_its_room_says_so_first(): void
    {
        $this->brief();
        $conversation = $this->thread([ChannelMessageImporter::NEEDS_ROOM => ['reason' => 'x', 'since' => now()->toIso8601String()]]);
        $this->guestWrites($conversation);

        $this->assertSame('needs_room', $this->explain($conversation)['code']);
    }

    public function test_a_closed_conversation_is_named(): void
    {
        $this->brief();
        $conversation = $this->thread();
        $this->guestWrites($conversation);
        $conversation->forceFill(['status' => 'closed'])->save();

        $this->assertSame('not_open', $this->explain($conversation->fresh())['code']);
    }

    public function test_with_nothing_in_the_way_it_says_the_bot_is_due(): void
    {
        $this->brief();
        $conversation = $this->thread();
        $this->guestWrites($conversation);

        $this->assertSame('waiting', $this->explain($conversation)['state']);
    }

    public function test_it_is_read_over_the_api_and_changes_nothing(): void
    {
        $conversation = $this->thread();
        $this->guestWrites($conversation);
        $before = $this->property->fresh()->settings;

        $this->getJson('/api/v1/conversations/'.$conversation->getKey().'/bot-status')
            ->assertOk()
            ->assertJsonPath('data.code', 'agent_off')
            ->assertJsonPath('data.state', 'blocked');

        $this->assertSame($before, $this->property->fresh()->settings);

        $reader = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $this->actingAsUser($reader, $this->organization);
        $this->getJson('/api/v1/conversations/'.$conversation->getKey().'/bot-status')->assertOk();
    }

    // ------------------------------------------------------------------

    /**
     * @return array{state: string, code: string, reason: string, message_id: ?string, message_at: ?string}
     */
    private function explain(Conversation $conversation): array
    {
        return app(BotReplyDiagnosis::class)->explain($conversation->fresh());
    }

    /**
     * @param  array<string, mixed>  $brief
     */
    private function brief(array $brief = ['enabled' => true, 'automatic_guest_replies' => true, 'auto_send' => ['amenity'], 'may_do' => ['send_message']]): void
    {
        app(AgentBriefStore::class)->save($this->property, $brief);
        $settings = $this->property->fresh()->settings;
        $settings['agent']['automatic_replies_since'] = now()->subDays(5)->toIso8601String();
        $this->property->forceFill(['settings' => $settings])->save();
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function thread(array $metadata = []): Conversation
    {
        $account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'channex',
            'name' => 'Channex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'test-key'],
        ]);

        return Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'channel_account_id' => $account->getKey(),
            'channel' => 'channex',
            'external_thread_id' => 'thread-diagnosis',
            'participant_type' => 'guest',
            'status' => 'open',
            'metadata' => $metadata,
        ]);
    }

    private function guestWrites(Conversation $conversation, ?\DateTimeInterface $at = null): Message
    {
        return app(ConversationService::class)->recordInbound($conversation, [
            'body' => 'Can we check out late?',
            'sent_at' => $at ?? now()->subMinutes(3),
        ], dispatchEvent: false, allowAutomaticReply: false);
    }

    private function goLiveAt(\DateTimeInterface $at): void
    {
        DB::table('platform_settings')->updateOrInsert(
            ['key' => 'channels.act_on_messages_from'],
            ['value' => json_encode(['value' => CarbonImmutable::instance($at)->toIso8601String()]), 'updated_at' => now(), 'created_at' => now()],
        );
    }
}
