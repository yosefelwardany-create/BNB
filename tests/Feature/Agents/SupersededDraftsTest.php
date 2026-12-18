<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\DataObjects\AgentAnswer;
use App\Domain\Agents\Enums\AgentCapability;
use App\Domain\Agents\Models\AgentAction;
use App\Domain\Agents\Models\AgentActivity;
use App\Domain\Agents\Models\ReplySuggestion;
use App\Domain\Agents\Services\AgentActions;
use App\Domain\Agents\Services\GuestAgent;
use App\Domain\Agents\Services\SupersededDrafts;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Services\ChannelMessageImporter;
use App\Domain\Integrations\DataObjects\ChannelMessagePayload;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Messaging\Services\Handoffs;
use App\Domain\Notifications\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * Drafts put away once a reply has gone to the guest.
 *
 * A held reply, three suggested ones, a proposal waiting for approval: each
 * answers the guest as things stood when it was written. Once any reply
 * reaches the guest, however it was sent, the ones from before it stop being
 * offered, in every place that offers or counts them, and stay on the record
 * marked as put away. What must not happen: a note or a refused send putting
 * anything away, a draft for a newer guest message going with them, another
 * conversation touched, or anything deleted.
 *
 * The threads are on a faked Hostex API: nothing here reaches anybody.
 */
class SupersededDraftsTest extends TestCase
{
    use RefreshDatabase;
    use SuggestedRepliesSetup;

    private const DRAFT = 'Street parking is free after 6pm.';

    public function test_a_typed_reply_puts_away_the_held_draft_and_the_suggestions_and_keeps_both(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread);
        $note = $this->noteFor($suggestion);
        $this->assertSame(ReplySuggestion::STATUS_READY, $suggestion->status);
        $messages = Message::query()->count();

        $this->travel(2)->minutes();
        $reply = $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => 'Yes, there is free parking right outside.'])
            ->assertCreated()
            ->json('data.id');

        // Marked, with the reply that did it, and never deleted.
        $draft = $note->fresh()->metadata['held_draft'];
        $this->assertSame('superseded', $draft['state']);
        $this->assertSame($reply, $draft['superseded_by_message_id']);
        $this->assertNotEmpty($draft['superseded_at']);
        $this->assertSame(self::DRAFT, $draft['reply']);
        $this->assertSame($messages + 1, Message::query()->count());

        $suggestion->refresh();
        $this->assertSame(ReplySuggestion::STATUS_DISMISSED, $suggestion->status);
        $this->assertNotNull($suggestion->dismissed_at);
        $this->assertNull($suggestion->dismissed_by_id, 'Nobody dismissed them: a reply did.');
        $this->assertCount(ReplySuggestion::COUNT, $suggestion->texts());

        // A screen still showing it cannot send it now, and putting it away
        // again changes nothing.
        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => self::DRAFT, 'held_draft_id' => $note->id])
            ->assertStatus(409)
            ->assertJsonPath('message', 'A reply went to the guest after this draft, so it was put away.');
        $this->postJson("/api/v1/conversations/{$thread->id}/held-drafts/{$note->id}/discard")->assertOk();
        $this->assertSame('superseded', $note->fresh()->metadata['held_draft']['state']);
        $this->assertSame(1, $this->replies($thread));
        Http::assertSentCount(1);
    }

    public function test_after_a_reply_the_thread_the_suggestions_and_every_count_stop_showing_them(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread);
        $note = $this->noteFor($suggestion);
        $notification = Notification::query()->where('user_id', $this->user->id)->where('type', 'agent.held')->sole();

        $this->assertSame('pending', $this->shown($thread, $note)['state']);
        $this->getJson("/api/v1/conversations/{$thread->id}/reply-suggestions")->assertJsonPath('data.status', 'ready');
        $this->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.held_drafts.waiting', 1);
        $this->getJson('/api/v1/conversations/summary')->assertJsonPath('data.needs_help', 1);
        $this->getJson('/api/v1/conversations/attention')->assertJsonPath('data.0.kind', 'held');
        $this->assertSame(1, $this->hubCard($thread)['notable']['held']['count']);

        $this->travel(2)->minutes();
        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => 'Yes, there is free parking right outside.'])
            ->assertCreated();
        Cache::flush();

        // The thread leaves it out as it does a draft dismissed with its X.
        $shown = $this->shown($thread, $note);
        $this->assertSame('superseded', $shown['state']);
        $this->assertTrue($shown['dismissed']);

        $this->getJson("/api/v1/conversations/{$thread->id}/reply-suggestions")
            ->assertOk()
            ->assertJsonPath('data.status', 'dismissed')
            ->assertJsonPath('data.options', [])
            ->assertJsonPath('data.answered', true);

        $this->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.held_drafts.waiting', 0);
        $this->getJson('/api/v1/conversations/summary')->assertJsonPath('data.needs_help', 0);
        $this->getJson('/api/v1/conversations/attention')->assertJsonCount(0, 'data');
        $this->assertSame(0, $this->hubCard($thread)['notable']['held']['count']);

        // The bell has nothing left to send, and says where to look.
        $this->getJson('/api/v1/notifications/'.$notification->id.'/action')
            ->assertOk()
            ->assertJsonPath('data.kind', 'held_draft')
            ->assertJsonPath('data.draft', null)
            ->assertJsonPath('data.note_id', null)
            ->assertJsonPath('data.message', 'A reply went to the guest after this draft, so it was put away. Open the thread to see it.');
    }

    public function test_an_automated_reply_takes_the_draft_out_of_the_waiting_count_too(): void
    {
        $thread = $this->liveThread();
        $note = $this->noteFor($this->heldWithSuggestions($thread));
        $this->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.held_drafts.waiting', 1);

        // An automation's message reaches the guest without a person: the
        // draft from before it is still put away.
        $this->travel(2)->minutes();
        app(ConversationService::class)->send($thread->fresh(), [
            'body' => 'Check-in is from 3pm. Your door code follows on the day.',
            'author_type' => 'system',
        ]);
        Cache::flush();

        $this->assertSame('superseded', $note->fresh()->metadata['held_draft']['state']);
        $this->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.held_drafts.waiting', 0);
    }

    public function test_sending_one_held_draft_marks_it_sent_and_puts_the_other_waiting_ones_away(): void
    {
        $thread = $this->liveThread();
        $first = $this->heldWithSuggestions($thread, 'Is there parking near the flat?');
        $this->travel(2)->minutes();
        $second = $this->heldWithSuggestions($thread->fresh(), 'And can we check in early?');
        $older = $this->noteFor($first);
        $newer = $this->noteFor($second);

        // Holding a second draft is a note, not a reply: the first still waits.
        $this->assertArrayNotHasKey('state', $older->fresh()->metadata['held_draft']);
        $this->assertSame(ReplySuggestion::STATUS_READY, $first->fresh()->status);

        $this->travel(1)->minutes();
        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => self::DRAFT, 'held_draft_id' => $newer->id])
            ->assertCreated()
            ->assertJsonPath('held_draft.state', 'sent');

        $reply = $thread->messages()->where('direction', Message::OUTBOUND)->where('is_internal_note', false)->sole();
        $this->assertSame('sent', $newer->fresh()->metadata['held_draft']['state']);
        $this->assertSame($reply->id, $newer->fresh()->metadata['held_draft']['sent_message_id']);
        $this->assertSame('superseded', $older->fresh()->metadata['held_draft']['state']);
        $this->assertSame($reply->id, $older->fresh()->metadata['held_draft']['superseded_by_message_id']);
        $this->assertSame(ReplySuggestion::STATUS_DISMISSED, $first->fresh()->status);
        $this->assertSame(ReplySuggestion::STATUS_DISMISSED, $second->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_a_reply_sent_from_the_suggestions_marks_them_used_and_puts_the_draft_away(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread);
        $note = $this->noteFor($suggestion);

        $this->travel(2)->minutes();
        $this->postJson("/api/v1/conversations/{$thread->id}/messages", [
            'body' => $suggestion->texts()[0],
            'suggestion_id' => $suggestion->id,
            'picked_index' => 0,
        ])->assertCreated();

        $suggestion->refresh();
        $this->assertSame(ReplySuggestion::STATUS_USED, $suggestion->status);
        $this->assertNull($suggestion->dismissed_at, 'Used, not put away.');
        $this->assertSame('superseded', $note->fresh()->metadata['held_draft']['state']);
    }

    public function test_the_agent_answering_by_itself_puts_away_the_older_drafts(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread);
        $note = $this->noteFor($suggestion);

        // Handled by a person without a reply, so the agent answers the next
        // message itself, and is sure of this one.
        app(Handoffs::class)->clear($thread->fresh());
        $this->instance(GuestAgent::class, Mockery::mock(GuestAgent::class)->shouldReceive('answer')->once()->andReturn(
            new AgentAnswer('Yes, the wifi is fast enough for video calls.', 'amenity', 0.99, true, null, isSimulated: false, provider: 'scripted'),
        )->getMock());
        $this->travel(2)->minutes();
        $next = $this->guestWrites($thread->fresh(), 'Is the wifi fast enough for video calls?');
        $this->agentReplies($next);

        $this->assertSame('sent', $next->fresh()->metadata['automatic_reply']['status']);
        $reply = $thread->messages()->where('direction', Message::OUTBOUND)->where('is_internal_note', false)->sole();
        $this->assertSame('ai', $reply->author_type);

        $this->assertSame('superseded', $note->fresh()->metadata['held_draft']['state']);
        $this->assertSame($reply->id, $note->fresh()->metadata['held_draft']['superseded_by_message_id']);
        $this->assertSame(ReplySuggestion::STATUS_DISMISSED, $suggestion->fresh()->status);
    }

    public function test_a_note_puts_nothing_away(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread);
        $note = $this->noteFor($suggestion);
        $proposal = $this->proposal($thread);

        $this->travel(2)->minutes();
        $this->postJson("/api/v1/conversations/{$thread->id}/notes", ['body' => 'Asking the cleaner about the garage first.'])
            ->assertCreated();
        app(ConversationService::class)->addNote($thread->fresh(), 'Checked: the garage is closed on Sundays.');

        $this->assertArrayNotHasKey('state', $note->fresh()->metadata['held_draft']);
        $this->assertSame(ReplySuggestion::STATUS_READY, $suggestion->fresh()->status);
        $this->assertSame(AgentAction::STATUS_PROPOSED, $proposal->fresh()->status);
        $this->assertSame(0, $this->replies($thread));
    }

    public function test_drafts_in_another_conversation_stay(): void
    {
        $thread = $this->liveThread();
        $here = $this->heldWithSuggestions($thread);
        $other = Conversation::create([
            'organization_id' => $this->organization->id, 'property_id' => $thread->property_id,
            'channel_account_id' => $thread->channel_account_id, 'channel' => 'hostex',
            'external_thread_id' => 'thread-other', 'participant_type' => 'guest', 'status' => 'open',
        ]);
        $there = $this->heldWithSuggestions($other, 'Do you have a cot for a baby?');
        $proposal = $this->proposal($other);

        $this->travel(2)->minutes();
        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => 'Yes, there is free parking right outside.'])
            ->assertCreated();

        $this->assertSame('superseded', $this->noteFor($here)->metadata['held_draft']['state']);
        $this->assertArrayNotHasKey('state', $this->noteFor($there)->metadata['held_draft']);
        $this->assertSame(ReplySuggestion::STATUS_READY, $there->fresh()->status);
        $this->assertSame(AgentAction::STATUS_PROPOSED, $proposal->fresh()->status);
    }

    public function test_a_draft_written_after_the_reply_stays_when_the_reply_is_confirmed_later(): void
    {
        $thread = $this->liveThread();
        $this->guestWrites($thread, 'Is there parking near the flat?');
        $this->travel(1)->minutes();
        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => 'Yes, there is free parking right outside.'])
            ->assertCreated();
        $reply = $thread->messages()->where('direction', Message::OUTBOUND)->where('is_internal_note', false)->sole();

        // The guest writes again and the agent holds its answer to that.
        $this->travel(2)->minutes();
        $later = $this->heldWithSuggestions($thread->fresh(), 'And is the street safe at night?');
        $note = $this->noteFor($later);

        // The channel says the earlier reply was read: still a reply that
        // went, but from before the draft and the question it answers.
        $reply->forceFill(['status' => 'read', 'read_at' => now()])->save();

        $this->assertArrayNotHasKey('state', $note->fresh()->metadata['held_draft']);
        $this->assertSame(ReplySuggestion::STATUS_READY, $later->fresh()->status);
    }

    public function test_a_reply_written_in_the_channel_app_puts_away_the_draft_for_the_question_it_answered(): void
    {
        $thread = $this->liveThread();
        $guest = $this->guestWrites($thread, 'Is there parking near the flat?');

        // The host answers in the channel's own app at once; the agent,
        // not knowing yet, holds a draft for the same question.
        $this->travel(1)->minutes();
        $answeredAt = now()->toDateTimeImmutable();
        $this->travel(1)->minutes();
        $this->agentReplies($guest);
        $this->runSuggestionJobs();
        $suggestion = ReplySuggestion::query()->where('guest_message_id', $guest->id)->sole();
        $note = $this->noteFor($suggestion);

        // The host's reply arrives with the next pull, timed as it was sent.
        $this->travel(3)->minutes();
        $imported = $this->importHostReply($thread, 'Yes, park anywhere on the street.', $answeredAt);

        $this->assertNotNull($imported);
        $this->assertSame('channel', $imported->transport);
        $this->assertSame('delivered', $imported->status);
        $this->assertSame('superseded', $note->fresh()->metadata['held_draft']['state']);
        $this->assertSame($imported->id, $note->fresh()->metadata['held_draft']['superseded_by_message_id']);
        $this->assertSame(ReplySuggestion::STATUS_DISMISSED, $suggestion->fresh()->status);
    }

    public function test_a_reply_imported_late_leaves_the_draft_for_a_newer_question(): void
    {
        $thread = $this->liveThread();
        $this->guestWrites($thread, 'Is there parking near the flat?');
        $this->travel(1)->minutes();
        $answeredAt = now()->toDateTimeImmutable();

        // The guest writes again after the host answered in the channel's
        // app, and the agent holds its answer to the new question.
        $this->travel(1)->minutes();
        $later = $this->heldWithSuggestions($thread->fresh(), 'And can we check in early?');
        $note = $this->noteFor($later);

        $this->travel(3)->minutes();
        $this->assertNotNull($this->importHostReply($thread, 'Yes, park anywhere on the street.', $answeredAt));

        $this->assertArrayNotHasKey('state', $note->fresh()->metadata['held_draft']);
        $this->assertSame(ReplySuggestion::STATUS_READY, $later->fresh()->status);
    }

    public function test_a_send_the_channel_refuses_puts_nothing_away(): void
    {
        $thread = $this->liveThread(channelFails: true);
        $suggestion = $this->heldWithSuggestions($thread);
        $note = $this->noteFor($suggestion);
        $proposal = $this->proposal($thread);

        $this->travel(2)->minutes();
        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => 'Yes, there is free parking right outside.'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'failed');

        // The guest is still waiting, and so are the drafts.
        $this->assertArrayNotHasKey('state', $note->fresh()->metadata['held_draft']);
        $this->assertSame(ReplySuggestion::STATUS_READY, $suggestion->fresh()->status);
        $this->assertSame(AgentAction::STATUS_PROPOSED, $proposal->fresh()->status);
    }

    public function test_a_message_the_agent_was_asked_to_send_expires_when_a_reply_goes_first(): void
    {
        $thread = $this->liveThread();
        $proposal = $this->proposal($thread);
        $actions = "/api/v1/properties/{$thread->property_id}/agent/actions";
        $this->getJson($actions)->assertJsonPath('meta.waiting', 1);

        $this->travel(2)->minutes();
        $reply = $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => 'Hello Marta, the lift is working again.'])
            ->assertCreated()
            ->json('data.id');

        $proposal->refresh();
        $this->assertSame(AgentAction::STATUS_EXPIRED, $proposal->status);
        $this->assertSame(SupersededDrafts::ACTION_OUTCOME, $proposal->outcome);
        $this->assertNotNull($proposal->decided_at);
        $this->getJson($actions)->assertJsonPath('meta.waiting', 0);

        // Said in the agent's activity, as any proposal that expires is.
        $activity = AgentActivity::query()
            ->where('kind', AgentActivity::KIND_EXPIRED)
            ->where('detail->action_id', $proposal->id)
            ->sole();
        $this->assertSame($reply, $activity->detail['superseded_by_message_id']);
        $this->assertSame($thread->id, $activity->conversation_id);

        // Nothing more was sent, and approving it now is refused.
        $this->postJson("{$actions}/{$proposal->id}/approve")->assertStatus(422);
        $this->assertSame(1, $this->replies($thread));
    }

    /** The note keeping the agent's held draft for these suggestions' guest message. */
    private function noteFor(ReplySuggestion $suggestion): Message
    {
        return Message::query()
            ->where('conversation_id', $suggestion->conversation_id)
            ->where('is_internal_note', true)
            ->where('metadata->held_draft->for_message_id', $suggestion->guest_message_id)
            ->sole();
    }

    /** A message to the guest the agent was asked to send, waiting for approval. */
    private function proposal(Conversation $thread): AgentAction
    {
        $action = app(AgentActions::class)->propose(
            $thread->property,
            AgentCapability::SendMessage,
            ['conversation_id' => $thread->id, 'body' => 'Hello Marta, the lift is working again.'],
            'Tell the guest the lift is working again',
            $this->user,
        );
        $this->assertSame(AgentAction::STATUS_PROPOSED, $action->status);

        return $action;
    }

    private function importHostReply(Conversation $thread, string $body, \DateTimeImmutable $sentAt): ?Message
    {
        return app(ChannelMessageImporter::class)->record(
            ChannelAccount::query()->findOrFail($thread->channel_account_id),
            new ChannelMessagePayload($body, $thread->external_thread_id, 'host-'.md5($body), sentAt: $sentAt),
            fromGuest: false,
        );
    }

    /**
     * The held draft as the thread shows it.
     *
     * @return array<string, mixed>
     */
    private function shown(Conversation $thread, Message $note): array
    {
        return collect($this->getJson("/api/v1/conversations/{$thread->id}")->assertOk()->json('data.messages'))
            ->firstWhere('id', $note->id)['held_draft'];
    }

    /**
     * The property's card on the agents screen.
     *
     * @return array<string, mixed>
     */
    private function hubCard(Conversation $thread): array
    {
        return collect($this->getJson('/api/v1/agents')->assertOk()->json('data'))->firstWhere('property_id', $thread->property_id);
    }

    private function replies(Conversation $thread): int
    {
        return $thread->messages()->where('direction', Message::OUTBOUND)->where('is_internal_note', false)->count();
    }
}
