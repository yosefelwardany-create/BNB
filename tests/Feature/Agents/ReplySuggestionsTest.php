<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\Jobs\PrepareReplySuggestions;
use App\Domain\Agents\Models\ReplySuggestion;
use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Agents\Services\ReplySuggestions;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\Handoffs;
use App\Domain\Messaging\Services\RoomlessConversations;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Three replies to start from, when the agent did not answer a guest itself.
 *
 * What carries the weight here is what does not happen: nothing is sent,
 * nothing is prepared inside the request that triggered it, a message from
 * before go-live is left alone, and the model is asked once per message no
 * matter how many times the thread is handed over.
 */
class ReplySuggestionsTest extends TestCase
{
    use RefreshDatabase;
    use SuggestedRepliesSetup;

    public function test_a_held_reply_gets_three_suggestions_prepared_in_the_background(): void
    {
        $thread = $this->liveThread();
        $message = $this->guestWrites($thread, 'Is there parking near the flat?');

        $this->agentReplies($message);

        // Queued, not done on the spot: the hold happened inside a job, and
        // the model call belongs in one of its own.
        $this->assertSame(0, ReplySuggestion::query()->count());
        Queue::assertPushed(PrepareReplySuggestions::class, fn (PrepareReplySuggestions $job): bool => $job->messageId === $message->id && $job->trigger === 'held');

        $this->assertSame(1, $this->runSuggestionJobs());

        $suggestion = ReplySuggestion::query()->where('guest_message_id', $message->id)->sole();
        $this->assertSame(ReplySuggestion::STATUS_READY, $suggestion->status);
        $this->assertSame(ReplySuggestion::TRIGGER_HELD, $suggestion->trigger);
        $this->assertCount(3, $suggestion->texts());
        $this->assertCount(3, array_unique($suggestion->texts()));
        $this->assertSame('scripted', $suggestion->provider);
        $this->assertFalse($suggestion->is_simulated);
        $this->assertSame($thread->id, $suggestion->conversation_id);
        $this->assertSame($thread->property_id, $suggestion->property_id);

        // Asked for three, in one request, from what the agent knows; and
        // shown the draft it held so it may keep it if it is good.
        $this->assertSame(1, $this->suggestionCalls());
        $instruction = $this->provider->lastInstruction();
        $this->assertStringContainsString('exactly 3 different replies', $instruction);
        $this->assertStringContainsString('Street parking is free after 6pm.', $instruction);
        $this->assertStringContainsString('Is there parking near the flat?', $this->provider->lastPromptText());

        // And nothing went to the guest.
        $this->assertSame(0, $thread->messages()->where('direction', Message::OUTBOUND)->count());
        Http::assertNothingSent();
    }

    public function test_the_model_is_asked_once_per_guest_message(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread);

        // Handed over again, and the same job delivered twice.
        app(Handoffs::class)->flag($thread->fresh(), 'Still waiting.');
        app(Handoffs::class)->flag($thread->fresh(), 'Still waiting.', $suggestion->guestMessage()->first(), 'held');
        app(ReplySuggestions::class)->prepare($suggestion->guest_message_id, 'held');
        $this->runSuggestionJobs();

        $this->assertSame(1, $this->suggestionCalls());
        $this->assertSame(1, ReplySuggestion::query()->count());
        $this->assertSame(1, $suggestion->fresh()->attempts);
    }

    public function test_a_conversation_handed_to_a_person_gets_suggestions_too(): void
    {
        $thread = $this->liveThread();
        $message = $this->guestWrites($thread, 'Which of your rooms has the balcony?');

        app(RoomlessConversations::class)->handOver($thread);

        Queue::assertPushed(PrepareReplySuggestions::class, fn (PrepareReplySuggestions $job): bool => $job->messageId === $message->id && $job->trigger === 'handed_off');
        $this->runSuggestionJobs();

        $suggestion = ReplySuggestion::query()->where('guest_message_id', $message->id)->sole();
        $this->assertSame(ReplySuggestion::STATUS_READY, $suggestion->status);
        $this->assertSame(ReplySuggestion::TRIGGER_HANDED_OFF, $suggestion->trigger);
        $this->assertCount(3, $suggestion->texts());
    }

    public function test_history_from_before_the_agent_went_live_gets_none(): void
    {
        $thread = $this->liveThread();
        $old = $this->guestWrites($thread, 'Is there parking near the flat?', old: true);

        app(Handoffs::class)->flag($thread, 'Handed over.', $old);

        Queue::assertNotPushed(PrepareReplySuggestions::class);

        // Even run by hand, the go-live line holds.
        $this->assertNull(app(ReplySuggestions::class)->prepare($old->id, 'handed_off'));
        $this->assertSame(0, ReplySuggestion::query()->count());
        $this->assertSame(0, $this->suggestionCalls());
    }

    public function test_a_property_whose_agent_is_not_answering_guests_gets_none(): void
    {
        $thread = $this->liveThread();
        app(AgentBriefStore::class)->save($thread->property, ['automatic_guest_replies' => false]);
        $message = $this->guestWrites($thread, 'Is there parking near the flat?');

        app(Handoffs::class)->flag($thread->fresh(), 'Handed over.', $message);

        Queue::assertNotPushed(PrepareReplySuggestions::class);
    }

    public function test_a_failure_is_stored_with_its_reason(): void
    {
        $thread = $this->liveThread();
        $this->provider->refuseSuggestions('Claude is at its request limit. Please try again shortly.');

        $suggestion = $this->heldWithSuggestions($thread);

        $this->assertSame(ReplySuggestion::STATUS_FAILED, $suggestion->status);
        $this->assertSame('Claude is at its request limit. Please try again shortly.', $suggestion->error);
        $this->assertSame([], $suggestion->texts());
    }

    public function test_fewer_than_three_different_replies_is_a_failure_not_a_short_list(): void
    {
        $thread = $this->liveThread();
        $this->provider->suggests(['Yes, on the street.', '  yes, on the   street. ', 'There is a garage nearby.', '']);

        $suggestion = $this->heldWithSuggestions($thread);

        $this->assertSame(ReplySuggestion::STATUS_FAILED, $suggestion->status);
        $this->assertSame('The agent offered 2 different replies, not 3 different ones.', $suggestion->error);
    }

    public function test_the_inbox_reads_them_and_may_ask_again_but_not_in_a_loop(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread);

        $this->getJson("/api/v1/conversations/{$thread->id}/reply-suggestions")
            ->assertOk()
            ->assertJsonPath('data.id', $suggestion->id)
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.guest_message_id', $suggestion->guest_message_id)
            ->assertJsonPath('data.answered', false)
            ->assertJsonCount(3, 'data.options');

        // Moments later: refused, with why.
        $this->postJson("/api/v1/conversations/{$thread->id}/reply-suggestions/regenerate")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('suggestions');

        $this->travel(1)->minutes();
        $this->provider->suggests(['Option A.', 'Option B.', 'Option C.']);

        $this->postJson("/api/v1/conversations/{$thread->id}/reply-suggestions/regenerate")
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'pending');

        $this->runSuggestionJobs();

        $fresh = $suggestion->fresh();
        $this->assertSame(['Option A.', 'Option B.', 'Option C.'], $fresh->texts());
        $this->assertSame(2, $fresh->attempts);
        $this->assertSame(2, $this->suggestionCalls());

        // A few times, and then no more.
        $fresh->forceFill(['attempts' => ReplySuggestions::MAX_ATTEMPTS])->save();
        $this->travel(1)->minutes();
        $this->postJson("/api/v1/conversations/{$thread->id}/reply-suggestions/regenerate")
            ->assertUnprocessable();
        $this->assertSame(2, $this->suggestionCalls());
    }

    public function test_reading_them_takes_the_inbox_and_asking_again_takes_sending(): void
    {
        $thread = $this->liveThread();
        $this->heldWithSuggestions($thread);

        $reader = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $this->actingAsUser($reader, $this->organization);

        $this->getJson("/api/v1/conversations/{$thread->id}/reply-suggestions")->assertOk()->assertJsonPath('data.status', 'ready');
        $this->postJson("/api/v1/conversations/{$thread->id}/reply-suggestions/regenerate")->assertForbidden();
    }

    public function test_nothing_is_offered_for_a_conversation_nobody_handed_over(): void
    {
        $thread = $this->liveThread();
        $this->guestWrites($thread, 'Thanks, see you soon!');

        $this->getJson("/api/v1/conversations/{$thread->id}/reply-suggestions")->assertOk()->assertJsonPath('data', null);
    }

    public function test_a_property_bot_offers_its_own_three_when_it_can(): void
    {
        $thread = $this->liveThread();
        Http::fake(['bots.example.com/*' => Http::response(['replies' => ['One.', 'Two.', 'Three.']])]);
        app(AgentBriefStore::class)->save($thread->property, ['provider' => 'bot', 'bot_url' => 'https://bots.example.com/yellow']);
        $message = $this->guestWrites($thread, 'Is there parking near the flat?');

        app(Handoffs::class)->flag($thread->fresh(), 'Handed over.', $message);
        $this->runSuggestionJobs();

        $suggestion = ReplySuggestion::query()->where('guest_message_id', $message->id)->sole();
        $this->assertSame(['One.', 'Two.', 'Three.'], $suggestion->texts());
        Http::assertSent(fn ($request): bool => $request->url() === 'https://bots.example.com/yellow' && $request['replies_wanted'] === 3);
    }
}
