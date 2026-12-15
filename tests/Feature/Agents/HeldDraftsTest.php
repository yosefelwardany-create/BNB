<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Sending, editing and discarding the reply the agent held for review.
 *
 * The held draft is an internal note. Sending it is a reply like any other —
 * the same endpoint, the same permission, the same transport choice — that
 * also records that a person approved words a model wrote, and whether they
 * changed them. What matters most here is what cannot happen: a draft sent
 * twice, a discarded one sent at all, a note deleted, or a refused send
 * marking the draft as done.
 *
 * The threads are on a faked Hostex API: nothing here reaches anybody.
 */
class HeldDraftsTest extends TestCase
{
    use RefreshDatabase;
    use SuggestedRepliesSetup;

    private const DRAFT = 'Street parking is free after 6pm.';

    public function test_a_held_reply_is_kept_as_a_draft_with_its_reason_and_question(): void
    {
        [$thread, $guest, $note] = $this->held();

        $this->assertSame(self::DRAFT, $note->metadata['held_draft']['reply']);
        $this->assertSame($guest->id, $note->metadata['held_draft']['for_message_id']);
        $this->assertNotSame('', $note->metadata['held_draft']['reason']);
        // The body still says it in words, for anything that reads notes.
        $this->assertStringStartsWith('Automatic reply held for review: ', $note->body);

        $shown = collect($this->getJson("/api/v1/conversations/{$thread->id}")->assertOk()->json('data.messages'))
            ->firstWhere('id', $note->id);

        $this->assertSame(self::DRAFT, $shown['held_draft']['reply']);
        $this->assertSame('pending', $shown['held_draft']['state']);
        $this->assertSame($guest->id, $shown['held_draft']['for_message_id']);
        $this->assertNull($shown['held_draft']['sent_message_id']);
    }

    public function test_send_goes_through_the_normal_send_path_and_records_who_approved_it(): void
    {
        [$thread, , $note] = $this->held();

        $response = $this->postJson("/api/v1/conversations/{$thread->id}/messages", [
            'body' => self::DRAFT,
            'held_draft_id' => $note->id,
        ])->assertCreated();

        $sent = $thread->messages()->where('direction', Message::OUTBOUND)->where('is_internal_note', false)->sole();
        $this->assertSame($sent->id, $response->json('data.id'));
        $this->assertSame(self::DRAFT, $sent->body);

        // The same channel thread a typed reply would use, by the same choice.
        $this->assertSame('channel', $sent->transport);
        $this->assertSame('hostex', $sent->channel);
        $this->assertContains($sent->status, ['sent', 'delivered']);
        Http::assertSent(fn ($request): bool => str_contains((string) $request->body(), self::DRAFT));

        // A person approved words a model wrote, and both are on the record.
        $this->assertTrue($sent->is_ai_generated);
        $this->assertSame($this->user->id, $sent->approved_by_id);
        $this->assertSame($this->user->id, $sent->user_id);
        $this->assertSame('user', $sent->author_type);
        $this->assertSame($note->id, $sent->metadata['held_draft_id']);
        $this->assertFalse($sent->metadata['edited']);
        $this->assertArrayNotHasKey('automatic_reply_to', $sent->metadata);

        // The draft says it went, who sent it, when and as which message.
        $draft = $note->fresh()->metadata['held_draft'];
        $this->assertSame('sent', $draft['state']);
        $this->assertSame($sent->id, $draft['sent_message_id']);
        $this->assertSame($this->user->id, $draft['sent_by_id']);
        $this->assertNotEmpty($draft['sent_at']);
        $this->assertSame('sent', $response->json('held_draft.state'));

        // A person answered: the hand-off is over.
        $this->assertNull($thread->fresh()->needs_human_at);

        // The same as a reply typed into the composer on the same thread.
        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => 'Anything else, just ask.'])->assertCreated();
        $typed = $thread->messages()->where('body', 'Anything else, just ask.')->sole();
        $this->assertSame($sent->transport, $typed->transport);
        $this->assertSame($sent->channel, $typed->channel);
        $this->assertFalse($typed->is_ai_generated);
        $this->assertNull($typed->approved_by_id);
    }

    public function test_an_edited_draft_sends_the_edited_words_and_says_it_was_edited(): void
    {
        [$thread, , $note] = $this->held();
        $edited = 'Street parking is free after 6pm, and the garage on Rua Augusta is open all night.';

        $this->postJson("/api/v1/conversations/{$thread->id}/messages", [
            'body' => $edited,
            'held_draft_id' => $note->id,
        ])->assertCreated();

        $sent = $thread->messages()->where('direction', Message::OUTBOUND)->where('is_internal_note', false)->sole();
        $this->assertSame($edited, $sent->body);
        $this->assertTrue($sent->metadata['edited']);
        $this->assertTrue($sent->is_ai_generated);
        $this->assertTrue($note->fresh()->metadata['held_draft']['edited']);
        Http::assertSent(fn ($request): bool => str_contains((string) $request->body(), 'Rua Augusta'));

        $shown = collect($this->getJson("/api/v1/conversations/{$thread->id}")->json('data.messages'))->firstWhere('id', $note->id);
        $this->assertSame('sent', $shown['held_draft']['state']);
        $this->assertTrue($shown['held_draft']['edited']);
        $this->assertSame($this->user->name, $shown['held_draft']['by']);
    }

    public function test_a_draft_is_sent_once_only(): void
    {
        [$thread, , $note] = $this->held();

        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => self::DRAFT, 'held_draft_id' => $note->id])
            ->assertCreated();
        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => self::DRAFT, 'held_draft_id' => $note->id])
            ->assertStatus(409)
            ->assertJsonPath('message', 'This draft has already been sent.');

        $this->assertSame(1, $this->replies($thread));
        Http::assertSentCount(1);
    }

    public function test_a_draft_somebody_else_is_sending_cannot_be_sent_again(): void
    {
        [$thread, , $note] = $this->held();

        // Another person's click, mid-flight: claimed, not yet settled.
        $note->forceFill(['metadata' => [...$note->metadata, 'held_draft' => [
            ...$note->metadata['held_draft'], 'state' => 'sending', 'claim' => 'other', 'claimed_at' => now()->toISOString(),
        ]]])->save();

        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => self::DRAFT, 'held_draft_id' => $note->id])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Somebody is sending this draft right now.');

        $this->assertSame(0, $this->replies($thread));
        Http::assertNothingSent();
    }

    public function test_discard_keeps_the_note_marked_and_a_discarded_draft_cannot_be_sent(): void
    {
        [$thread, , $note] = $this->held();
        $body = $note->body;
        $count = Message::query()->count();

        $this->postJson("/api/v1/conversations/{$thread->id}/held-drafts/{$note->id}/discard")
            ->assertOk()
            ->assertJsonPath('data.held_draft.state', 'discarded')
            ->assertJsonPath('data.held_draft.by', $this->user->name);

        // Kept, never deleted, and marked with who and when.
        $kept = $note->fresh();
        $this->assertSame($body, $kept->body);
        $this->assertSame($count, Message::query()->count());
        $this->assertSame('discarded', $kept->metadata['held_draft']['state']);
        $this->assertSame($this->user->id, $kept->metadata['held_draft']['discarded_by_id']);
        $this->assertNotEmpty($kept->metadata['held_draft']['discarded_at']);

        // Discarding twice is the same discard.
        $this->postJson("/api/v1/conversations/{$thread->id}/held-drafts/{$note->id}/discard")->assertOk();

        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => self::DRAFT, 'held_draft_id' => $note->id])
            ->assertStatus(409)
            ->assertJsonPath('message', 'This draft was discarded, so it cannot be sent.');

        $this->assertSame(0, $this->replies($thread));
        Http::assertNothingSent();
        // Discarding a draft is not answering the guest.
        $this->assertNotNull($thread->fresh()->needs_human_at);
    }

    public function test_a_sent_draft_cannot_be_discarded(): void
    {
        [$thread, , $note] = $this->held();

        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => self::DRAFT, 'held_draft_id' => $note->id])->assertCreated();

        $this->postJson("/api/v1/conversations/{$thread->id}/held-drafts/{$note->id}/discard")
            ->assertStatus(409)
            ->assertJsonPath('message', 'This draft has already been sent.');
        $this->assertSame('sent', $note->fresh()->metadata['held_draft']['state']);
    }

    public function test_sending_and_discarding_take_the_permission_that_answers_guests(): void
    {
        [$thread, , $note] = $this->held();

        $reader = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $this->actingAsUser($reader, $this->organization);

        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => self::DRAFT, 'held_draft_id' => $note->id])
            ->assertForbidden();
        $this->postJson("/api/v1/conversations/{$thread->id}/held-drafts/{$note->id}/discard")->assertForbidden();

        $this->assertArrayNotHasKey('state', $note->fresh()->metadata['held_draft']);
        $this->assertSame(0, $this->replies($thread));
        Http::assertNothingSent();
    }

    public function test_a_send_the_channel_refuses_leaves_the_draft_unsent_to_try_again(): void
    {
        [$thread, , $note] = $this->held(channelFails: true);

        $response = $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => self::DRAFT, 'held_draft_id' => $note->id])
            ->assertCreated();

        // Said plainly: the reply is on the thread, marked failed, and the
        // draft is waiting again with the reason.
        $this->assertSame('failed', $response->json('data.status'));
        $this->assertSame('pending', $response->json('held_draft.state'));
        $this->assertNotEmpty($response->json('held_draft.last_failure.reason'));

        $draft = $note->fresh()->metadata['held_draft'];
        $this->assertArrayNotHasKey('state', $draft);
        $this->assertSame($response->json('data.id'), $draft['last_failure']['message_id']);

        // And it can be tried again.
        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => self::DRAFT, 'held_draft_id' => $note->id])
            ->assertCreated();
        $this->assertSame(2, $thread->messages()->where('direction', Message::OUTBOUND)->where('status', 'failed')->count());
    }

    public function test_a_note_written_before_drafts_were_recorded_is_read_from_its_words(): void
    {
        $thread = $this->liveThread();
        $guest = $this->guestWrites($thread, 'Can we check in early?');
        $guest->forceFill(['metadata' => ['automatic_reply' => ['status' => 'held', 'detail' => 'Not sure enough.']]])->save();
        $note = app(ConversationService::class)->addNote(
            $thread->fresh(),
            "Automatic reply held for review: The agent was not sure enough to send this.\n\nDraft:\nEarly check-in is possible from 1pm.\nJust let us know.",
        );
        $this->assertNull($note->metadata);

        $shown = collect($this->getJson("/api/v1/conversations/{$thread->id}")->json('data.messages'))->firstWhere('id', $note->id);
        $this->assertSame("Early check-in is possible from 1pm.\nJust let us know.", $shown['held_draft']['reply']);
        $this->assertSame('The agent was not sure enough to send this.', $shown['held_draft']['reason']);
        $this->assertSame('pending', $shown['held_draft']['state']);

        $this->postJson("/api/v1/conversations/{$thread->id}/messages", [
            'body' => "Early check-in is possible from 1pm.\nJust let us know.",
            'held_draft_id' => $note->id,
        ])->assertCreated();

        $draft = $note->fresh()->metadata['held_draft'];
        $this->assertSame('sent', $draft['state']);
        $this->assertFalse($draft['edited']);
        // The question it answered, found from the thread.
        $this->assertSame($guest->id, $draft['for_message_id']);
    }

    public function test_only_a_held_draft_on_this_conversation_can_be_sent_as_one(): void
    {
        [$thread, , $note] = $this->held();

        $plain = app(ConversationService::class)->addNote($thread->fresh(), 'The cleaner is late today.');
        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => 'Hello', 'held_draft_id' => $plain->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('held_draft_id');
        $this->postJson("/api/v1/conversations/{$thread->id}/held-drafts/{$plain->id}/discard")->assertNotFound();

        $other = Conversation::create([
            'organization_id' => $this->organization->id, 'property_id' => $thread->property_id,
            'participant_type' => 'guest', 'status' => 'open',
        ]);
        $this->postJson("/api/v1/conversations/{$other->id}/messages", ['body' => self::DRAFT, 'held_draft_id' => $note->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('held_draft_id');

        $shown = collect($this->getJson("/api/v1/conversations/{$thread->id}")->json('data.messages'))->firstWhere('id', $plain->id);
        $this->assertArrayNotHasKey('held_draft', $shown);
        $this->assertSame(0, $this->replies($thread));
    }

    public function test_dismissing_a_waiting_draft_discards_it_and_keeps_it_off_the_thread_for_good(): void
    {
        [$thread, , $note] = $this->held();
        $count = Message::query()->count();

        $this->postJson("/api/v1/conversations/{$thread->id}/held-drafts/{$note->id}/dismiss")
            ->assertOk()
            ->assertJsonPath('data.held_draft.dismissed', true)
            ->assertJsonPath('data.held_draft.state', 'discarded')
            ->assertJsonPath('data.held_draft.by', $this->user->name);

        // Kept, never deleted, marked with who and when.
        $draft = $note->fresh()->metadata['held_draft'];
        $this->assertSame($count, Message::query()->count());
        $this->assertSame($this->user->id, $draft['dismissed_by_id']);
        $this->assertNotEmpty($draft['dismissed_at']);
        $this->assertSame('discarded', $draft['state']);

        // Read again, as a refresh would: still dismissed.
        $shown = collect($this->getJson("/api/v1/conversations/{$thread->id}")->json('data.messages'))->firstWhere('id', $note->id);
        $this->assertTrue($shown['held_draft']['dismissed']);

        // Twice is the same as once, and a dismissed draft cannot be sent.
        $this->postJson("/api/v1/conversations/{$thread->id}/held-drafts/{$note->id}/dismiss")->assertOk();
        $this->assertSame($draft['dismissed_at'], $note->fresh()->metadata['held_draft']['dismissed_at']);
        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => self::DRAFT, 'held_draft_id' => $note->id])
            ->assertStatus(409);
        $this->assertSame(0, $this->replies($thread));
        Http::assertNothingSent();
    }

    public function test_a_sent_draft_is_folded_away_and_the_reply_it_became_stays(): void
    {
        [$thread, , $note] = $this->held();
        $this->postJson("/api/v1/conversations/{$thread->id}/messages", ['body' => self::DRAFT, 'held_draft_id' => $note->id])->assertCreated();

        $this->postJson("/api/v1/conversations/{$thread->id}/held-drafts/{$note->id}/dismiss")
            ->assertOk()
            ->assertJsonPath('data.held_draft.state', 'sent')
            ->assertJsonPath('data.held_draft.dismissed', true);

        $this->assertSame(1, $this->replies($thread));
        $this->assertSame('sent', $note->fresh()->metadata['held_draft']['state']);
    }

    public function test_a_draft_being_sent_cannot_be_dismissed(): void
    {
        [$thread, , $note] = $this->held();
        $note->forceFill(['metadata' => [...$note->metadata, 'held_draft' => [
            ...$note->metadata['held_draft'], 'state' => 'sending', 'claim' => 'other', 'claimed_at' => now()->toISOString(),
        ]]])->save();

        $this->postJson("/api/v1/conversations/{$thread->id}/held-drafts/{$note->id}/dismiss")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Somebody is sending this draft right now.');
        $this->assertArrayNotHasKey('dismissed_at', $note->fresh()->metadata['held_draft']);
    }

    public function test_dismissing_takes_the_permission_that_answers_guests_and_stays_in_the_organization(): void
    {
        [$thread, , $note] = $this->held();

        $this->actingAsUser($this->createUser($this->organization, [RoleRegistry::READ_ONLY]), $this->organization);
        $this->postJson("/api/v1/conversations/{$thread->id}/held-drafts/{$note->id}/dismiss")->assertForbidden();

        $stranger = $this->createOrganization();
        $this->actingAsUser($this->createUser($stranger, [RoleRegistry::ORGANIZATION_ADMIN]), $stranger);
        $this->assertContains(
            $this->postJson("/api/v1/conversations/{$thread->id}/held-drafts/{$note->id}/dismiss")->status(),
            [403, 404],
        );

        // A plain note is not a draft to dismiss.
        $this->actingAsUser($this->user, $this->organization);
        $plain = app(ConversationService::class)->addNote($thread->fresh(), 'The cleaner is late today.');
        $this->postJson("/api/v1/conversations/{$thread->id}/held-drafts/{$plain->id}/dismiss")->assertNotFound();

        $this->assertArrayNotHasKey('dismissed_at', $note->fresh()->metadata['held_draft']);
        $this->assertArrayNotHasKey('state', $note->fresh()->metadata['held_draft']);
    }

    /**
     * A guest message the agent held, and the note with its draft.
     *
     * @return array{0: Conversation, 1: Message, 2: Message}
     */
    private function held(bool $channelFails = false): array
    {
        $thread = $this->liveThread($channelFails);
        $guest = $this->guestWrites($thread, 'Is there parking near the flat?');
        $this->agentReplies($guest);

        $this->assertSame('held', $guest->fresh()->metadata['automatic_reply']['status']);
        $note = $thread->messages()->where('is_internal_note', true)->where('body', 'like', 'Automatic reply held for review:%')->sole();

        return [$thread->fresh(), $guest, $note];
    }

    private function replies(Conversation $thread): int
    {
        return $thread->messages()->where('direction', Message::OUTBOUND)->where('is_internal_note', false)->count();
    }
}
