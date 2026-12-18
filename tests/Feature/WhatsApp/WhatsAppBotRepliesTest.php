<?php

declare(strict_types=1);

namespace Tests\Feature\WhatsApp;

use App\Domain\Agents\DataObjects\AgentAnswer;
use App\Domain\Agents\Jobs\ReplyToGuestAutomatically;
use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Agents\Services\ConversationPause;
use App\Domain\Agents\Services\GuestAgent;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notifications\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * The property's agent answers a WhatsApp guest under the same gates as a
 * channel guest: switched on, not paused, allowed to send that kind of
 * answer; and, on WhatsApp, only inside the 24-hour window.
 */
class WhatsAppBotRepliesTest extends TestCase
{
    use BuildsWhatsApp, RefreshDatabase;

    private ChannelAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpWhatsApp();
        // Only the reply is held back, to be run by hand: the webhook's own
        // work runs as it would.
        Queue::fake([ReplyToGuestAutomatically::class]);
        Http::fake([self::GRAPH.self::PHONE_NUMBER_ID.'/messages' => Http::response($this->accepted('wamid.OUT.AGENT'))]);

        $this->actingAsUser($this->admin, $this->organization);
        app(AgentBriefStore::class)->save($this->property, [
            'enabled' => true,
            'automatic_guest_replies' => true,
            'auto_send' => ['amenity'],
            'may_do' => ['send_message'],
        ]);
        $this->travel(1)->seconds();

        // Unknown senders land on this property, so the agent has one.
        $this->account = $this->connectWhatsApp([
            'settings' => ['business_account_id' => self::BUSINESS_ACCOUNT_ID, 'default_property_id' => $this->property->getKey()],
        ]);
    }

    public function test_the_agent_answers_through_whatsapp_when_it_is_allowed_to(): void
    {
        $message = $this->guestWrites('Is there wifi?');
        Queue::assertPushed(ReplyToGuestAutomatically::class, 1);

        $this->agentAnswers(new AgentAnswer('Yes, the wifi password is on the fridge.', 'amenity', 0.99, true, null, isSimulated: false, provider: 'scripted'));
        $this->runReply($message);

        Http::assertSent(fn (Request $request): bool => $request->url() === self::GRAPH.self::PHONE_NUMBER_ID.'/messages'
            && $request->data() === [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => self::WA_ID,
                'type' => 'text',
                'text' => ['preview_url' => false, 'body' => 'Yes, the wifi password is on the fridge.'],
            ]);

        $this->assertSame('sent', $message->fresh()->metadata['automatic_reply']['status']);
        $reply = Message::query()->where('direction', Message::OUTBOUND)->sole();
        $this->assertSame('whatsapp', $reply->transport);
        $this->assertSame('ai', $reply->author_type);
        $this->assertSame($message->getKey(), $reply->metadata['automatic_reply_to']);
        $this->assertSame('wamid.OUT.AGENT', $reply->external_message_id);

        // The notification opens the WhatsApp Inbox, not the Inbox.
        $told = Notification::query()->where('type', 'agent.replied')->sole();
        $this->assertSame('/whatsapp?conversation='.$message->conversation_id, $told->url);
    }

    public function test_a_paused_conversation_gets_no_automatic_reply(): void
    {
        $message = $this->guestWrites('Is there wifi?');
        app(ConversationPause::class)->pause($message->conversation->fresh(), $this->admin, 'I will answer this one.');

        $this->agentAnswers(new AgentAnswer('Yes, the wifi password is on the fridge.', 'amenity', 0.99, true, null, isSimulated: false, provider: 'scripted'));
        $this->runReply($message);

        $this->assertNothingSentToGuest();
        $this->assertSame('held', $message->fresh()->metadata['automatic_reply']['status']);
        $this->assertNotNull($this->heldDraft($message->conversation));
    }

    public function test_a_reply_that_needs_approval_is_held_as_a_draft(): void
    {
        $message = $this->guestWrites('Can I bring my dog?');

        $this->agentAnswers(new AgentAnswer('Pets are welcome for a small fee.', 'policy', 0.62, false, 'Pet questions need a person to approve the answer.', isSimulated: false, provider: 'scripted'));
        $this->runReply($message);

        $this->assertNothingSentToGuest();
        $this->assertSame('held', $message->fresh()->metadata['automatic_reply']['status']);
        $draft = $this->heldDraft($message->conversation);
        $this->assertSame('Pets are welcome for a small fee.', $draft->metadata['held_draft']['reply']);
    }

    public function test_a_reply_drafted_after_the_window_closed_is_held_with_a_note_that_a_template_is_needed(): void
    {
        $message = $this->guestWrites('Is there wifi?');

        // The reply is drafted only after the customer's 24 hours have run out.
        $this->travel(25)->hours();
        $this->agentAnswers(new AgentAnswer('Yes, the wifi password is on the fridge.', 'amenity', 0.99, true, null, isSimulated: false, provider: 'scripted'));
        $this->runReply($message);

        $this->assertNothingSentToGuest();
        $this->assertSame('held', $message->fresh()->metadata['automatic_reply']['status']);
        $draft = $this->heldDraft($message->conversation);
        $this->assertStringContainsString('approved template', $draft->metadata['held_draft']['reason']);
        $this->assertStringContainsString('approved template', $draft->body);
    }

    public function test_without_a_working_connection_the_agent_does_not_take_the_message(): void
    {
        $this->account->forceFill(['status' => ChannelAccount::STATUS_ERROR])->save();

        $this->guestWrites('Is there wifi?');

        Queue::assertNotPushed(ReplyToGuestAutomatically::class);
        $this->assertNothingSentToGuest();
    }

    public function test_a_sender_waiting_for_a_room_is_not_answered_by_the_agent(): void
    {
        $this->account->forceFill(['settings' => ['business_account_id' => self::BUSINESS_ACCOUNT_ID, 'default_property_id' => null]])->save();

        $this->guestWrites('Is there wifi?');

        Queue::assertNotPushed(ReplyToGuestAutomatically::class);
        $this->assertNotNull(Conversation::query()->sole()->needs_human_at);
    }

    private function guestWrites(string $body): Message
    {
        $this->webhook($this->account, $this->messagesEvent([$this->text($body, 'wamid.IN.'.md5($body))]))->assertOk();

        return Message::query()->where('direction', Message::INBOUND)->latest('created_at')->firstOrFail();
    }

    private function agentAnswers(AgentAnswer $answer): void
    {
        $this->instance(GuestAgent::class, Mockery::mock(GuestAgent::class)->shouldReceive('answer')->once()->andReturn($answer)->getMock());
    }

    private function runReply(Message $message): void
    {
        $since = $message->conversation->property->settings['agent']['automatic_replies_since'];
        app()->call([new ReplyToGuestAutomatically($message->getKey(), $message->organization_id, $since), 'handle']);
        $this->actingForOrganization($this->organization);
    }

    private function heldDraft(Conversation $conversation): Message
    {
        return Message::query()
            ->where('conversation_id', $conversation->getKey())
            ->where('is_internal_note', true)
            ->whereNotNull('metadata->held_draft')
            ->sole();
    }

    private function assertNothingSentToGuest(): void
    {
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/messages'));
        $this->assertSame(0, Message::query()->where('direction', Message::OUTBOUND)->count());
    }
}
