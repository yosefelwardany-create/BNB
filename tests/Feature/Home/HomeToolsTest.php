<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Domain\Agents\Models\AgentAction;
use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Agents\Services\ScriptedAIProvider;
use App\Domain\Availability\Models\CalendarBlock;
use App\Domain\Integrations\Providers\AI\EchoAIProvider;
use App\Domain\Messaging\Models\Message;
use App\Domain\Operations\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Home\Concerns\BuildsHome;
use Tests\TestCase;

/**
 * Each thing Home can look up or change, through the conversation and into
 * the records the other screens read.
 */
class HomeToolsTest extends TestCase
{
    use BuildsHome, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHome();
    }

    public function test_every_question_is_answered_on_an_empty_account_without_making_anything_up(): void
    {
        foreach ([
            'How are we doing today?', 'Which guests are waiting?', 'Who arrives tomorrow?', 'Who arrives and who leaves today?', 'What is waiting for my approval?',
            'Any new reviews?', 'What tasks are overdue?', 'Are our channels connected?', 'Who still owes us money?', 'What did the agents do today?',
            'Is anything free next weekend?', 'Compare last month’s revenue with the month before.', 'Show me the taxes for last month', 'Show bookings by channel last month',
            'Show the owner profit report', 'Find the booking for Lindqvist', 'What can you do?', 'Show review replies.', 'Show settings', 'How are the prices set?',
            'Refund this guest', 'Charge the guest a fee', 'Cancel the booking', 'Unlock the front door', 'Lower the price to 90', 'Invite a team member', 'Connect Airbnb', 'Send the owner statements', 'Mark the apartment ready',
        ] as $text) {
            foreach ([[], [$this->loft], [$this->loft, $this->studio]] as $to) {
                $answers = $this->answers($this->say($text, $to));
                $this->assertNotEmpty($answers, $text);

                foreach ($answers as $one) {
                    $this->assertSame('done', $one['status'], $text.' → '.$one['body']);
                    $this->assertNotSame('', (string) $one['body'], $text);
                    $this->assertNull($one['action'], $text);
                }
            }

            $this->travel(5)->seconds();
            app('cache')->store()->clear();
        }

        $this->assertSame(0, Task::query()->count());
    }

    public function test_the_first_question_puts_the_urgent_first_then_arrivals_and_departures(): void
    {
        $this->stay($this->studio, '2026-12-12', '2026-12-15');
        $this->stay($this->villa, '2026-12-09', '2026-12-12');
        $this->waiting($this->loft, 'Maya Lindqvist');

        [$answer] = $this->answers($this->say('How are we doing today? What needs me before the next check-in?'));

        $records = collect($answer['blocks'])->where('type', 'records')->values();
        $this->assertSame(['Needs you first', 'Arriving today', 'Leaving today'], $records->pluck('title')->all());
        $this->assertSame('Maya Lindqvist is waiting for a person', $records[0]['items'][0]['title']);
        $this->assertSame('Baixa Studio', $this->nameOf($records[1]['items'][0]['property_id']));
        $this->assertStringContainsString('The next check-in is Sam Rivers at Baixa Studio, in 6 hours (15:00 there).', $answer['body']);
        $coverage = $this->block($answer, 'coverage');
        $this->assertCount(3, $coverage['checked']);
    }

    public function test_pausing_shows_the_messages_the_state_and_a_way_back(): void
    {
        $maya = $this->thread($this->loft, 'Maya Lindqvist', [['guest', 'One'], ['agent', 'Two'], ['guest', 'Three'], ['staff', 'Four']]);
        $answers = $this->answers($this->say('Pause replies for this guest and show me the last three messages.', [$this->loft], ['type' => 'conversation', 'id' => $maya->getKey()]));

        $this->assertSame('pause_guest_replies', $answers[0]['action']['tool']);
        $this->assertSame(['Two', 'Three', 'Four'], array_column($this->block($answers[1], 'messages')['items'], 'body'));
        $this->assertSame(['agent', 'guest', 'staff'], array_column($this->block($answers[1], 'messages')['items'], 'from'));

        $done = $this->confirm($answers[0]['action']['id'])->assertOk()->json('data');
        $tools = collect($done['blocks'])->where('type', 'buttons')->flatMap(fn (array $block): array => $block['items'])->pluck('tool')->filter()->all();
        $this->assertContains('resume_guest_replies', $tools);

        // The inbox reads the same state.
        $this->assertNotNull($maya->fresh()->agent_paused_at);
        [$resume] = $this->answers($this->say('Resume replies for this guest', [$this->loft], ['type' => 'conversation', 'id' => $maya->getKey()]));
        $this->confirm($resume['action']['id'], ['acknowledged' => true])->assertOk();
        $this->assertNull($maya->fresh()->agent_paused_at);
        $this->assertSame(4, $maya->messages()->count());
    }

    public function test_a_note_is_kept_for_the_team_and_never_sent(): void
    {
        $maya = $this->thread($this->loft, 'Maya Lindqvist');
        [$preview] = $this->answers($this->say('Add a note for Maya: asked for a cot', [$this->loft]));
        $this->confirm($preview['action']['id'])->assertOk()->assertJsonPath('data.action.status', 'succeeded');

        $note = $maya->messages()->where('is_internal_note', true)->sole();
        $this->assertSame('asked for a cot', $note->body);
        $this->assertSame(0, $maya->messages()->where('direction', Message::OUTBOUND)->where('is_internal_note', false)->count());
    }

    public function test_marking_a_handoff_handled_clears_the_alert_everywhere(): void
    {
        $maya = $this->waiting($this->loft, 'Maya Lindqvist');
        [$preview] = $this->answers($this->say('Mark this as handled', [$this->loft], ['type' => 'conversation', 'id' => $maya->getKey()]));
        // Nobody has answered yet, so it takes saying so.
        $this->confirm($preview['action']['id'])->assertStatus(422)->assertJsonValidationErrors('acknowledged');
        $this->confirm($preview['action']['id'], ['acknowledged' => true])->assertOk()->assertJsonPath('data.action.status', 'succeeded');

        $this->assertNull($maya->fresh()->needs_human_at);

        // Which is no answer: the guest still waits, here and in the inbox.
        $this->assertSame(['guest_waiting'], array_column($this->getJson('/api/v1/home/room')->json('data.attention'), 'kind'));
        $maya->forceFill(['last_outbound_at' => now()])->save();
        $this->assertSame([], $this->getJson('/api/v1/home/room')->json('data.attention'));
    }

    public function test_a_task_reaches_the_board(): void
    {
        [$preview] = $this->answers($this->say('Create a task to fix the bathroom light tomorrow', [$this->loft]));
        $this->assertSame(0, Task::query()->count());
        $this->confirm($preview['action']['id'])->assertOk()->assertJsonPath('data.action.status', 'succeeded');

        $task = Task::query()->sole();
        $this->assertSame(['Fix the bathroom light', $this->loft->getKey()], [$task->title, $task->property_id]);
        $this->assertSame('maintenance', $task->kind->value);
    }

    public function test_nights_are_blocked_and_freed_again(): void
    {
        $this->stay($this->loft, '2026-12-22', '2026-12-24');
        [$clash] = $this->answers($this->say('Block 21 to 23 December', [$this->loft]));
        $this->assertFalse($clash['action']['can_confirm']);

        [$preview] = $this->answers($this->say('Block 26 to 27 December', [$this->loft]));
        $this->confirm($preview['action']['id'])->assertOk()->assertJsonPath('data.action.status', 'succeeded');
        $block = CalendarBlock::query()->where('property_id', $this->loft->getKey())->sole();
        // The last night is the 27th, so the calendar is free again on the 28th.
        $this->assertSame(['2026-12-26', '2026-12-28'], [$block->start_date->toDateString(), $block->end_date->toDateString()]);

        [$undo] = $this->answers($this->say('Undo that', [$this->loft]));
        $this->confirm($undo['action']['id'])->assertOk()->assertJsonPath('data.action.status', 'succeeded');
        $this->assertSame(0, CalendarBlock::query()->where('property_id', $this->loft->getKey())->count());
    }

    public function test_what_an_agent_asks_to_do_waits_for_a_yes(): void
    {
        $asked = AgentAction::factory()->create([
            'organization_id' => $this->organization->getKey(), 'property_id' => $this->loft->getKey(), 'status' => AgentAction::STATUS_PROPOSED,
        ]);
        [$answer] = $this->answers($this->say('What is waiting for my approval?', [$this->loft]));
        $this->assertStringContainsString($asked->summary, json_encode($answer['blocks']));

        $preview = $this->postJson('/api/v1/home/actions', [
            'tool' => 'decide_agent_action', 'arguments' => ['agent_action_id' => $asked->getKey(), 'decision' => 'reject'], 'property_ids' => [$this->loft->getKey()], 'client_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.0');
        $this->assertSame(AgentAction::STATUS_PROPOSED, $asked->fresh()->status);
        $this->confirm($preview['action']['id'], ['reason' => 'Not needed today'])->assertOk()->assertJsonPath('data.action.status', 'succeeded');
        $this->assertSame(AgentAction::STATUS_REJECTED, $asked->fresh()->status);
    }

    public function test_an_agent_asked_from_home_does_nothing_by_itself(): void
    {
        // Ada may create tasks alone. Spoken to from Home she still asks first.
        $this->actingAs($this->nora);
        app(AgentBriefStore::class)->save($this->loft, ['enabled' => true, 'bot_name' => 'Ada', 'capabilities' => ['create_task'], 'autonomous' => ['create_task']]);
        $ai = (new ScriptedAIProvider)->reply('{"action": "create_task", "summary": "Create a task", "arguments": {"title": "Bleed the radiators"}}');
        $this->app->instance(EchoAIProvider::class, $ai);
        $this->signIn($this->nora);

        $this->answers($this->say('The radiators gurgle, sort it out somehow', [$this->loft]));

        $this->assertSame(0, Task::query()->count());
        $this->assertSame(0, AgentAction::query()->whereIn('status', ['executed', 'completed', 'approved'])->count());
    }

    public function test_with_no_model_connected_an_open_question_is_told_so(): void
    {
        // The stand-in's "I am looking into this" would be invented work.
        [$answer] = $this->answers($this->say('Does the oven have a grill?', [$this->loft]));
        $this->assertSame(['Ada', 'done'], [$answer['author']['name'], $answer['status']]);
        $this->assertStringStartsWith('No AI model is connected here', $answer['body']);
        $this->assertNull($answer['action']);

        // A group hears it once, not once per agent.
        $answers = $this->answers($this->say('Does the oven have a grill?', [$this->loft, $this->studio]));
        $this->assertCount(1, $answers);
        $this->assertStringContainsString('Ada at Alfama Loft and Bruno at Baixa Studio', $answers[0]['body']);

        [$habitat] = $this->answers($this->say('Sing me a song'));
        $this->assertStringContainsString('could not place that', $habitat['body']);
    }

    public function test_an_answer_that_never_comes_is_called_missing(): void
    {
        $this->app->instance(EchoAIProvider::class, (new ScriptedAIProvider)->reply('Yes.'));
        $this->say('Does the oven have a grill?', [$this->loft]);
        DB::table('home_entries')->where('role', 'agent')->update(['status' => 'pending', 'expires_at' => now()->subMinute(), 'body' => null]);

        $entry = $this->getJson('/api/v1/home/today')->json('data.entries.1');
        $this->assertSame(['failed', 'This did not answer in time. Ask again.'], [$entry['status'], $entry['body']]);
    }

    public function test_a_learning_suggestion_is_learned_only_after_a_yes(): void
    {
        $proposal = AgentLearningProposal::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->loft->getKey(),
            'kind' => AgentLearningProposal::KIND_NEW_ENTRY,
            'topic' => 'Parking',
            'topic_key' => 'parking',
            'proposed_content' => 'Free parking on the street after 7pm.',
            'summary' => 'Guests asked where to park.',
            'source_conversation_ids' => [],
            'confidence' => 0.9,
            'origin' => AgentLearningProposal::ORIGIN_PERSON,
            'fingerprint' => 'parking-1',
            'status' => AgentLearningProposal::STATUS_PROPOSED,
        ]);

        $preview = $this->postJson('/api/v1/home/actions', [
            'tool' => 'decide_learning', 'arguments' => ['proposal_id' => $proposal->getKey(), 'decision' => 'approve'], 'property_ids' => [$this->loft->getKey()], 'client_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.0');
        $this->assertSame(AgentLearningProposal::STATUS_PROPOSED, $proposal->fresh()->status);

        $this->confirm($preview['action']['id'])->assertOk()->assertJsonPath('data.action.status', 'succeeded');
        $this->assertSame(AgentLearningProposal::STATUS_APPROVED, $proposal->fresh()->status);
    }

    private function nameOf(string $id): string
    {
        return collect([$this->loft, $this->studio, $this->villa])->firstWhere('id', $id)->name;
    }
}
