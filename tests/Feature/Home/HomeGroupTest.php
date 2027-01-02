<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Domain\Agents\Models\AgentLearningSetting;
use App\Domain\Agents\Services\ScriptedAIProvider;
use App\Domain\Integrations\Providers\AI\EchoAIProvider;
use App\Domain\Messaging\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Home\Concerns\BuildsHome;
use Tests\TestCase;

/**
 * Several agents spoken to at once. Everybody selected answers for their own
 * property and nobody else is asked, told or changed.
 */
class HomeGroupTest extends TestCase
{
    use BuildsHome, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHome();
    }

    public function test_a_question_is_answered_by_each_selected_agent_and_summed_up_once(): void
    {
        $this->waiting($this->loft, 'Maya Lindqvist');
        $this->waiting($this->villa, 'Tomas Reyes');

        $response = $this->say('Which guests are waiting?', [$this->loft, $this->studio]);
        $this->assertSame('group', $response->json('meta.focus.mode'));
        $answers = $this->answers($response);

        $this->assertSame(['Habitat', 'Ada', 'Bruno'], array_map(fn (array $one): string => $one['author']['name'], $answers));
        $this->assertSame([null, 'Alfama Loft', 'Baixa Studio'], array_map(fn (array $one): ?string => $one['author']['property_name'], $answers));
        $this->assertSame(['Alfama Loft', 'Baixa Studio'], array_column($answers[0]['properties'], 'name'));
        $this->assertSame(['Alfama Loft'], array_column($answers[1]['properties'], 'name'));

        // The villa was not asked, so nothing of it is anywhere.
        $this->assertStringNotContainsString('Tomas', json_encode($response->json()));
        $this->assertStringNotContainsString('Maya', json_encode($answers[2]));
    }

    public function test_shared_answers_are_said_once(): void
    {
        $answers = $this->answers($this->say('Which guests are waiting?', [$this->loft, $this->studio, $this->villa]));

        $this->assertCount(1, $answers);
        $this->assertSame('Habitat', $answers[0]['author']['name']);
        $this->assertStringStartsWith('All 3 agents say the same.', $answers[0]['body']);
        $this->assertCount(3, $answers[0]['properties']);
    }

    public function test_a_change_reaches_the_selected_agents_only_after_a_yes_with_a_result_each(): void
    {
        [$preview] = $this->answers($this->say('Turn on learning', [$this->loft, $this->studio]));

        $this->assertSame(['Alfama Loft', 'Baixa Studio'], array_column($preview['action']['targets'], 'property_name'));
        $this->assertSame(['Ada', 'Bruno'], array_column($preview['action']['targets'], 'agent_name'));
        $this->assertSame('Change 2 properties', $preview['action']['confirm_label']);
        $this->assertSame(0, AgentLearningSetting::query()->where('enabled', true)->count());

        $done = $this->confirm($preview['action']['id'])->assertOk()->json('data');
        $this->assertSame(['succeeded', 'succeeded'], array_column($done['action']['targets'], 'status'));
        $this->assertEqualsCanonicalizing([$this->loft->getKey(), $this->studio->getKey()], AgentLearningSetting::query()->where('enabled', true)->pluck('property_id')->all());
    }

    public function test_all_in_a_group_means_the_group_until_somebody_says_otherwise(): void
    {
        [$answer] = $this->answers($this->say('Turn on learning at all properties', [$this->loft, $this->studio]));

        $this->assertNull($answer['action']);
        $this->assertStringContainsString('the 2 selected agents only', $answer['body']);
        $this->assertSame(['All 3 properties', 'Only the selected ones'], array_column($this->block($answer, 'choices')['options'], 'label'));
    }

    public function test_one_of_the_group_can_be_asked_by_name(): void
    {
        [$preview] = $this->answers($this->say('Bruno, turn on learning', [$this->loft, $this->studio]));

        $this->assertSame(['Baixa Studio'], array_column($preview['action']['targets'], 'property_name'));
    }

    public function test_agents_are_added_and_taken_out_and_the_next_words_follow(): void
    {
        $focus = fn (array $to): array => $this->putJson('/api/v1/home/focus', [
            'mode' => 'group', 'property_ids' => array_map(fn ($one): string => $one->getKey(), $to), 'record' => null,
        ])->assertOk()->json('data');

        $this->assertSame('group', $focus([$this->loft, $this->studio, $this->villa])['mode']);
        // A group of one is that agent.
        $this->assertSame('agent', $focus([$this->loft])['mode']);
        $this->putJson('/api/v1/home/focus', ['mode' => 'group', 'property_ids' => [], 'record' => null])->assertStatus(422);
    }

    public function test_an_open_question_goes_to_each_agent_with_its_own_property_only(): void
    {
        $ai = (new ScriptedAIProvider)->reply('The oven has a grill.');
        $this->app->instance(EchoAIProvider::class, $ai);
        $this->loft->forceFill(['description' => 'LOFT-ONLY-WORDS'])->save();

        $answers = $this->answers($this->say('Does the oven have a grill?', [$this->loft, $this->studio]));

        $this->assertSame(['Ada', 'Bruno', 'Habitat'], array_map(fn (array $one): string => $one['author']['name'], $answers));
        $this->assertSame('All 2 agents say the same.', $answers[2]['body']);
        // What was shown to the model for one property never names another.
        foreach ($ai->seen as $context) {
            $shown = json_encode([$context->property, $context->messages]);
            $this->assertFalse(str_contains($shown, 'Alfama Loft') && str_contains($shown, 'Baixa Studio'), $shown);
        }
    }

    public function test_nothing_said_to_a_group_reaches_a_guest(): void
    {
        $this->waiting($this->loft, 'Maya Lindqvist');
        $this->waiting($this->studio, 'Tomas Reyes');

        $answers = $this->answers($this->say('Tell the guests: the pool is closed', [$this->loft, $this->studio]));

        $this->assertNull($answers[0]['action']);
        $this->assertSame(0, Message::query()->where('direction', Message::OUTBOUND)->count());
    }
}
