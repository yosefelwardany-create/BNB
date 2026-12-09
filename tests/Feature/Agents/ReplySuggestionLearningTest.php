<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\Models\AgentActivity;
use App\Domain\Agents\Models\AgentReplyExample;
use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Agents\Models\ReplySuggestion;
use App\Domain\Agents\Models\ReplySuggestionInteraction;
use App\Domain\Agents\Services\GuestAgent;
use App\Domain\Agents\Services\ReplyExamples;
use App\Domain\Guests\Models\Guest;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What a person did with the agent's suggestions, and what the agent kept.
 *
 * The record is written after the send, from what the send did — a refused
 * send is a failure on the record and teaches nothing. What is kept goes
 * straight into the agent's next answer to a similar question, never into the
 * knowledge base, and staff can see and delete it.
 */
class ReplySuggestionLearningTest extends TestCase
{
    use RefreshDatabase;
    use SuggestedRepliesSetup;

    public function test_picking_editing_and_sending_records_the_interaction(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread);
        $options = $suggestion->texts();
        $final = $options[1].' The garage on Rua Augusta is also open all night.';

        $this->postJson("/api/v1/conversations/{$thread->id}/messages", [
            'body' => $final,
            'suggestion_id' => $suggestion->id,
            'picked_index' => 1,
        ])->assertCreated();

        $interaction = ReplySuggestionInteraction::query()->sole();
        $sent = $thread->messages()->where('direction', Message::OUTBOUND)->where('is_internal_note', false)->sole();

        $this->assertSame($suggestion->id, $interaction->reply_suggestion_id);
        $this->assertSame($suggestion->guest_message_id, $interaction->guest_message_id);
        $this->assertSame($sent->id, $interaction->sent_message_id);
        $this->assertSame($options, $interaction->options);
        $this->assertSame(1, $interaction->picked_index);
        $this->assertSame($final, $interaction->final_text);
        $this->assertTrue($interaction->edited);
        $this->assertSame(mb_strlen(' The garage on Rua Augusta is also open all night.'), $interaction->edit_distance);
        $this->assertSame(ReplySuggestionInteraction::OUTCOME_SENT, $interaction->outcome);
        $this->assertNull($interaction->outcome_reason);
        $this->assertSame($this->user->id, $interaction->user_id);

        // A person answered: the suggestions are spent and the hand-off is over.
        $this->assertSame(ReplySuggestion::STATUS_USED, $suggestion->fresh()->status);
        $this->assertNull($thread->fresh()->needs_human_at);
        Http::assertSent(fn ($request): bool => str_contains((string) $request->body(), 'Rua Augusta'));
    }

    public function test_sending_one_unchanged_says_it_was_not_edited(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread);

        $this->postJson("/api/v1/conversations/{$thread->id}/messages", [
            'body' => $suggestion->texts()[0],
            'suggestion_id' => $suggestion->id,
            'picked_index' => 0,
        ])->assertCreated();

        $interaction = ReplySuggestionInteraction::query()->sole();
        $this->assertFalse($interaction->edited);
        $this->assertSame(0, $interaction->edit_distance);
        $this->assertSame(0, $interaction->picked_index);
    }

    public function test_writing_your_own_with_the_suggestions_on_screen_is_recorded_without_a_pick(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread);

        $this->postJson("/api/v1/conversations/{$thread->id}/messages", [
            'body' => 'There is a free car park two minutes away, behind the church.',
            'suggestion_id' => $suggestion->id,
        ])->assertCreated();

        $interaction = ReplySuggestionInteraction::query()->sole();
        $this->assertNull($interaction->picked_index);
        $this->assertNull($interaction->edited);
        $this->assertNull($interaction->edit_distance);
        $this->assertCount(3, $interaction->options);
        $this->assertSame(1, AgentReplyExample::query()->count());
    }

    public function test_a_send_the_channel_refuses_is_recorded_as_failed_and_teaches_nothing(): void
    {
        $thread = $this->liveThread(channelFails: true);
        $suggestion = $this->heldWithSuggestions($thread);

        $this->postJson("/api/v1/conversations/{$thread->id}/messages", [
            'body' => $suggestion->texts()[2],
            'suggestion_id' => $suggestion->id,
            'picked_index' => 2,
        ])->assertCreated();

        $interaction = ReplySuggestionInteraction::query()->sole();
        $this->assertSame(ReplySuggestionInteraction::OUTCOME_FAILED, $interaction->outcome);
        $this->assertNotEmpty($interaction->outcome_reason);
        $this->assertSame(2, $interaction->picked_index);

        // The guest is still waiting: the suggestions stay to try again, and
        // nothing is learned from words nobody received.
        $this->assertSame(ReplySuggestion::STATUS_READY, $suggestion->fresh()->status);
        $this->assertSame(0, AgentReplyExample::query()->count());
        $this->assertSame(0, AgentActivity::query()->where('kind', AgentActivity::KIND_LEARNED_FROM_REPLY)->count());
    }

    public function test_the_agent_uses_what_staff_sent_for_a_similar_question_and_not_for_an_unrelated_one(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread, 'Is there parking near the flat?');
        $this->sendPicked($thread, $suggestion, 'Yes: park on Rua das Flores, it is free after 7pm.');

        $example = AgentReplyExample::query()->sole();
        $this->assertSame($thread->property_id, $example->property_id);
        $this->assertSame('Is there parking near the flat?', $example->guest_text);
        $this->assertSame('Yes: park on Rua das Flores, it is free after 7pm.', $example->staff_text);
        $this->assertContains('park', $example->keywords);

        // Learning is not the knowledge base: nothing was written there.
        $this->assertSame(0, PropertyKnowledgeEntry::query()->count());

        $agent = $this->app->make(GuestAgent::class);
        $property = $thread->property()->first();

        $agent->answer(property: $property, question: 'Hi! Where can we park the car when we arrive?');
        $this->assertStringContainsString('Rua das Flores', $this->provider->lastInstruction());
        $this->assertStringContainsString('Staff at this property have answered similar guest messages', $this->provider->lastInstruction());

        $agent->answer(property: $property, question: 'How fast is the wifi?');
        $this->assertStringNotContainsString('Rua das Flores', $this->provider->lastInstruction());

        // Another property's agent never sees it.
        $elsewhere = Property::factory()->active()->create(['organization_id' => $this->organization->id]);
        $agent->answer(property: $elsewhere, question: 'Where can we park the car?');
        $this->assertStringNotContainsString('Rua das Flores', $this->provider->lastInstruction());
    }

    public function test_the_next_similar_guest_gets_the_learned_answer_through_the_live_path(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread, 'Is there parking near the flat?');
        $this->sendPicked($thread, $suggestion, 'Yes: park on Rua das Flores, it is free after 7pm.');

        // A new guest on another thread at the same flat, answered by the
        // automatic reply exactly as a live message would be.
        $other = Conversation::create([
            'organization_id' => $this->organization->id, 'property_id' => $thread->property_id, 'channel_account_id' => $thread->channel_account_id,
            'channel' => 'hostex', 'external_thread_id' => 'thread-2', 'participant_type' => 'guest', 'status' => 'open',
        ]);
        $this->agentReplies($this->guestWrites($other, 'Can we park near the building?'));

        $drafted = array_values(array_filter($this->provider->instructions, fn (?string $line): bool => $line !== null && ! str_contains($line, 'different replies')));
        $this->assertStringContainsString('Rua das Flores', (string) end($drafted));
    }

    public function test_the_guest_s_details_are_scrubbed_before_anything_is_kept(): void
    {
        $thread = $this->liveThread();
        $guest = Guest::query()->create([
            'organization_id' => $this->organization->id, 'first_name' => 'Delicia', 'last_name' => 'Moreau',
            'email' => 'delicia@example.test', 'phone' => '+351 912 345 678',
        ]);
        $thread->forceFill(['guest_id' => $guest->id])->save();

        $suggestion = $this->heldWithSuggestions($thread->fresh(), 'Hi, Delicia here. Where do we park? Call me on +351 912 345 678');
        $this->sendPicked($thread, $suggestion, 'Hi Delicia! Park in bay 4. The gate code is 4512 and the garage door opens with 7731.');

        $example = AgentReplyExample::query()->sole();
        $kept = $example->guest_text.' '.$example->staff_text;

        $this->assertStringNotContainsString('Delicia', $kept);
        $this->assertStringNotContainsString('912', $kept);
        $this->assertStringNotContainsString('4512', $kept);
        $this->assertStringNotContainsString('7731', $kept);
        $this->assertStringContainsString('bay 4', $kept);
    }

    public function test_learning_is_written_to_the_agent_s_activity_with_a_link_to_the_thread(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread);
        $this->sendPicked($thread, $suggestion, 'Yes: park on Rua das Flores, it is free after 7pm.');

        $activity = AgentActivity::query()->where('kind', AgentActivity::KIND_LEARNED_FROM_REPLY)->sole();
        $this->assertSame($thread->id, $activity->conversation_id);
        $this->assertSame($this->user->id, $activity->actor_id);
        $this->assertFalse($activity->is_autonomous);
        $this->assertStringContainsString('Is there parking near the flat?', $activity->summary);
        $this->assertStringContainsString('suggestion 1, edited', $activity->summary);
        $this->assertSame(AgentReplyExample::query()->sole()->id, $activity->detail['example_id']);

        $this->getJson("/api/v1/properties/{$thread->property_id}/agent/activity")
            ->assertOk()
            ->assertJsonPath('data.0.kind', 'learned_from_reply')
            ->assertJsonPath('data.0.conversation_id', $thread->id)
            ->assertJsonPath('data.0.url', '/inbox?conversation='.$thread->id)
            ->assertJsonPath('data.0.is_autonomous', false);
    }

    public function test_staff_can_see_what_was_learned_and_delete_it(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread);
        $this->sendPicked($thread, $suggestion, 'Yes: park on Rua das Flores, it is free after 7pm.');
        $example = AgentReplyExample::query()->sole();

        $this->getJson("/api/v1/properties/{$thread->property_id}/agent/reply-examples")
            ->assertOk()
            ->assertJsonPath('data.0.id', $example->id)
            ->assertJsonPath('data.0.staff_text', 'Yes: park on Rua das Flores, it is free after 7pm.');

        $reader = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $this->actingAsUser($reader, $this->organization);
        $this->deleteJson("/api/v1/properties/{$thread->property_id}/agent/reply-examples/{$example->id}")->assertForbidden();

        $this->actingAsUser($this->user, $this->organization);
        $this->deleteJson("/api/v1/properties/{$thread->property_id}/agent/reply-examples/{$example->id}")->assertOk();
        $this->assertSame(0, AgentReplyExample::query()->count());

        $this->app->make(GuestAgent::class)->answer(property: $thread->property()->first(), question: 'Where can we park the car?');
        $this->assertStringNotContainsString('Rua das Flores', $this->provider->lastInstruction());
    }

    public function test_suggestions_from_another_conversation_are_refused_and_nothing_is_sent(): void
    {
        $thread = $this->liveThread();
        $suggestion = $this->heldWithSuggestions($thread);
        $other = Conversation::create([
            'organization_id' => $this->organization->id, 'property_id' => $thread->property_id, 'participant_type' => 'guest', 'status' => 'open',
        ]);

        $this->postJson("/api/v1/conversations/{$other->id}/messages", [
            'body' => $suggestion->texts()[0], 'suggestion_id' => $suggestion->id, 'picked_index' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('suggestion_id');

        $this->assertSame(0, $other->messages()->count());
        $this->assertSame(0, ReplySuggestionInteraction::query()->count());
    }

    public function test_examples_about_getting_in_are_kept_from_a_guest_whose_arrival_details_are_withheld(): void
    {
        $thread = $this->liveThread();
        $question = 'Where is the lockbox for the keys?';
        AgentReplyExample::query()->create([
            'organization_id' => $this->organization->id, 'property_id' => $thread->property_id,
            'guest_text' => $question, 'staff_text' => 'Behind the side gate, on the left.',
            'topics' => ReplyExamples::topicsOf($question), 'keywords' => ReplyExamples::keywordsOf($question),
        ]);
        $examples = $this->app->make(ReplyExamples::class);
        $property = $thread->property()->first();

        $this->assertCount(1, $examples->similarTo($property, 'Where do I find the lockbox?'));
        // The same lock as the facts: a guest who may not be told how to get
        // in is not shown how staff told somebody else.
        $this->assertCount(0, $examples->similarTo($property, 'Where do I find the lockbox?', arrivalWithheld: true));
    }

    public function test_similar_means_shared_words_that_say_what_the_guest_is_asking(): void
    {
        $this->assertSame(['park', 'car'], ReplyExamples::keywordsOf('Where can we park the car?'));
        $this->assertSame(['park', 'near'], ReplyExamples::keywordsOf('Is there parking near the flat?'));
        $this->assertSame(['time', 'checkin'], ReplyExamples::keywordsOf('What time is check-in?'));

        $this->assertGreaterThan(0, ReplyExamples::score([], ['park', 'near'], [], ['park', 'car']));
        $this->assertSame(0.0, ReplyExamples::score([], ['park', 'car'], [], ['wifi', 'fast']));
        // One word in common out of many is not enough on its own.
        $this->assertSame(0.0, ReplyExamples::score([], ['towel', 'extra', 'bring', 'pool'], [], ['pool', 'heated', 'open', 'winter', 'season']));
    }

    private function sendPicked(Conversation $thread, ReplySuggestion $suggestion, string $final): void
    {
        $this->postJson("/api/v1/conversations/{$thread->id}/messages", [
            'body' => $final,
            'suggestion_id' => $suggestion->id,
            'picked_index' => 0,
        ])->assertCreated();
    }
}
