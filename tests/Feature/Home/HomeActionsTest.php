<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Domain\Agents\Models\AgentLearningSetting;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Services\HomeSettings;
use App\Domain\Messaging\Models\Message;
use App\Domain\Properties\Models\Property;
use App\Domain\Reviews\Models\ReviewReplySetting;
use App\Domain\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Home\Concerns\BuildsHome;
use Tests\TestCase;

/**
 * Nothing changes without a preview and a yes, a yes counts once, and what is
 * reported afterwards is what happened at each property.
 */
class HomeActionsTest extends TestCase
{
    use BuildsHome, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHome();
    }

    public function test_a_switch_is_previewed_confirmed_and_shown_as_it_now_is(): void
    {
        [$preview] = $this->answers($this->say('Put review replies in draft-for-approval mode here.', [$this->loft]));

        $this->assertSame('Review replies at Alfama Loft is “Off” now. This would set it to “Draft for approval”.', $preview['body']);
        $this->assertSame(['ready', 'Off', 'Draft for approval'], [$preview['action']['targets'][0]['status'], $preview['action']['targets'][0]['before'], $preview['action']['targets'][0]['after']]);
        $this->assertTrue($preview['action']['can_confirm']);
        $this->assertSame(ReviewReplySetting::OFF, ReviewReplySetting::modeFor($this->loft->getKey()));

        $done = $this->confirm($preview['action']['id'])->assertOk()->json('data');

        $this->assertSame('succeeded', $done['action']['status']);
        $this->assertTrue($done['action']['can_apply_elsewhere']);
        $this->assertTrue($done['action']['can_undo']);
        $setting = $this->block($done, 'setting');
        $this->assertSame(['draft', 'Draft for approval', true], [$setting['value'], $setting['value_label'], $setting['editable']]);

        // The Agents page reads the same setting, and the other way round.
        $this->assertSame('draft', $this->card($this->loft)['review_replies']['mode']);
        ReviewReplySetting::choose($this->loft, ReviewReplySetting::OFF, $this->nora->getKey());
        $entries = $this->getJson('/api/v1/home/today')->json('data.entries');
        $this->assertSame('off', $this->block(end($entries), 'setting')['value']);
        // Somebody changed it since, so there is nothing of ours to undo.
        $this->assertFalse(end($entries)['action']['can_undo']);

        $log = AuditLog::query()->where('action', 'home.agent_setting')->sole();
        $this->assertSame($this->nora->getKey(), $log->user_id);
        $this->assertSame(['value' => 'Off'], $log->old_values);
        $this->assertSame(['value' => 'Draft for approval'], $log->new_values);
    }

    public function test_confirming_twice_does_it_once(): void
    {
        $maya = $this->waiting($this->loft, 'Maya Lindqvist');
        [$preview] = $this->answers($this->say('Tell Maya: a colleague calls you in ten minutes.', [$this->loft]));

        $this->assertSame('guest_message', $preview['action']['consequence']);
        $this->assertSame(['to' => 'Maya Lindqvist', 'via' => 'email', 'body' => 'A colleague calls you in ten minutes.'], $preview['action']['message_preview']);
        $this->assertSame(0, $this->sentTo($maya->getKey()));

        $this->confirm($preview['action']['id'])->assertOk();
        $again = $this->confirm($preview['action']['id'])->assertOk()->json('data');

        $this->assertSame(1, $this->sentTo($maya->getKey()));
        $this->assertNotSame('awaiting', $again['action']['status']);
        $this->assertFalse($again['action']['can_confirm']);
        // No transport is connected in a test, and it does not claim otherwise.
        $this->assertSame('unconfirmed', $again['action']['status']);
        $this->assertStringContainsString('Not confirmed', $again['body']);
        $this->assertFalse($again['action']['can_retry']);
    }

    public function test_the_same_send_twice_is_one_message_and_one_preview(): void
    {
        $key = (string) Str::uuid();
        $first = $this->say('Turn off learning here', [$this->loft], key: $key)->assertCreated()->json('data');
        $second = $this->say('Turn off learning here', [$this->loft], key: $key)->assertCreated()->json('data');

        $this->assertSame(array_column($first, 'id'), array_column($second, 'id'));
        $this->assertCount(2, $this->getJson('/api/v1/home/today')->json('data.entries'));

        $button = ['tool' => 'agent_setting', 'arguments' => ['setting' => 'learning', 'value' => true], 'property_ids' => [$this->loft->getKey()], 'client_key' => (string) Str::uuid()];
        $this->postJson('/api/v1/home/actions', $button)->assertCreated();
        $this->postJson('/api/v1/home/actions', $button)->assertCreated();
        $this->assertSame(1, HomeAction::query()->where('arguments->value', true)->count());
    }

    public function test_a_decision_is_carried_to_other_properties_only_after_a_fresh_look(): void
    {
        ReviewReplySetting::choose($this->studio, ReviewReplySetting::DRAFT, $this->nora->getKey());
        $action = $this->done('Put review replies in draft-for-approval mode here.', $this->loft);

        $reply = $this->postJson("/api/v1/home/actions/{$action}/elsewhere", ['property_ids' => [$this->studio->getKey(), $this->villa->getKey()]])->assertCreated()->json('data.0');

        // A new preview with each property's own before and after; none of it done yet.
        $this->assertSame(['already', 'ready'], array_column($reply['action']['targets'], 'status'));
        $this->assertSame(['Draft for approval', 'Off'], array_column($reply['action']['targets'], 'before'));
        $this->assertSame('1 of 2 properties would change. Look through them first.', $reply['body']);
        $this->assertSame(ReviewReplySetting::OFF, ReviewReplySetting::modeFor($this->villa->getKey()));

        $done = $this->confirm($reply['action']['id'])->assertOk()->json('data');
        $this->assertSame('succeeded', $done['action']['status']);
        $this->assertSame(ReviewReplySetting::DRAFT, ReviewReplySetting::modeFor($this->villa->getKey()));

        // The words do the same as the button, and never skip the preview.
        [$words] = $this->answers($this->say('Do the same everywhere', [$this->loft]));
        $this->assertSame('awaiting', $words['action']['status']);
    }

    public function test_a_decision_about_one_guest_has_no_rule_to_carry(): void
    {
        $this->waiting($this->loft, 'Maya Lindqvist');
        $action = $this->done('Pause replies for Maya', $this->loft);

        $this->postJson("/api/v1/home/actions/{$action}/elsewhere", ['property_ids' => [$this->studio->getKey()]])
            ->assertStatus(422)->assertJsonValidationErrors(['action' => 'one record']);

        [$words] = $this->answers($this->say('Do the same at Baixa Studio', [$this->loft]));
        $this->assertNull($words['action']);
        $this->assertStringContainsString('no rule in it to carry over', $words['body']);
    }

    public function test_when_some_fail_each_says_so_and_only_those_are_tried_again(): void
    {
        $settings = $this->failingAt([$this->studio->getKey()]);

        [$preview] = $this->answers($this->say('Turn on learning everywhere'));
        $this->assertCount(3, $preview['action']['targets']);
        $result = $this->confirm($preview['action']['id'])->assertOk()->json('data');

        $this->assertSame('partial', $result['action']['status']);
        $this->assertSame(['Alfama Loft' => 'succeeded', 'Baixa Studio' => 'failed', 'Cascais Villa' => 'succeeded'], array_column($result['action']['targets'], 'status', 'property_name'));
        $this->assertSame('Done at 2 of 3. Did not go through at Baixa Studio.', $result['body']);
        $this->assertTrue($result['action']['can_retry']);
        $this->assertTrue($this->learning($this->loft));
        $this->assertFalse($this->learning($this->studio));

        $settings->failing = [];
        $settings->calls = [];
        $retried = $this->postJson("/api/v1/home/actions/{$result['action']['id']}/retry")->assertOk()->json('data');

        $this->assertSame('succeeded', $retried['action']['status']);
        $this->assertSame([$this->studio->getKey()], $settings->calls);
        $this->assertTrue($this->learning($this->studio));
        $this->assertSame('Done at all 3.', $retried['body']);

        // Nothing is left to try.
        $this->postJson("/api/v1/home/actions/{$result['action']['id']}/retry")->assertStatus(422);
    }

    public function test_undo_sets_each_property_back_to_its_own_value_after_a_preview(): void
    {
        AgentLearningSetting::query()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $this->villa->getKey(), 'enabled' => true]);
        [$preview] = $this->answers($this->say('Turn on learning everywhere'));
        $this->confirm($preview['action']['id'])->assertOk();

        $undo = $this->postJson("/api/v1/home/actions/{$preview['action']['id']}/undo")->assertCreated()->json('data.0');
        // The villa was on before, so it is not part of this.
        $this->assertSame(['Alfama Loft', 'Baixa Studio'], array_column($undo['action']['targets'], 'property_name'));
        $this->assertTrue($this->learning($this->loft));

        $this->confirm($undo['action']['id'])->assertOk();
        $this->assertFalse($this->learning($this->loft));
        $this->assertTrue($this->learning($this->villa));

        // Once is enough.
        $this->postJson("/api/v1/home/actions/{$preview['action']['id']}/undo")->assertStatus(422);
    }

    public function test_what_moved_on_since_the_preview_is_left_alone(): void
    {
        [$preview] = $this->answers($this->say('Put review replies in draft-for-approval mode here.', [$this->loft]));
        ReviewReplySetting::choose($this->loft, ReviewReplySetting::AUTOMATIC, $this->nora->getKey());

        $result = $this->confirm($preview['action']['id'])->assertOk()->json('data');

        $this->assertSame('failed', $result['action']['status']);
        $this->assertStringContainsString('changed since the preview', $result['action']['targets'][0]['reason']);
        $this->assertFalse($result['action']['can_retry']);
        $this->assertSame(ReviewReplySetting::AUTOMATIC, ReviewReplySetting::modeFor($this->loft->getKey()));
    }

    public function test_a_preview_goes_stale_and_can_no_longer_be_confirmed(): void
    {
        [$preview] = $this->answers($this->say('Turn on learning here', [$this->loft]));
        $this->travel(31)->minutes();

        $this->assertSame('expired', $this->confirm($preview['action']['id'])->assertOk()->json('data.action.status'));
        $this->assertFalse($this->learning($this->loft));
    }

    public function test_cancelling_changes_nothing_and_cannot_be_confirmed_after(): void
    {
        [$preview] = $this->answers($this->say('Turn on learning here', [$this->loft]));

        $this->assertSame('cancelled', $this->postJson("/api/v1/home/actions/{$preview['action']['id']}/cancel")->assertOk()->json('data.action.status'));
        $this->assertSame('cancelled', $this->confirm($preview['action']['id'])->assertOk()->json('data.action.status'));
        $this->assertFalse($this->learning($this->loft));
    }

    public function test_writing_to_guests_unread_takes_a_second_yes(): void
    {
        [$preview] = $this->answers($this->say('Make review replies automatic here', [$this->loft]));
        $this->assertStringContainsString('without a person reading them first', $preview['action']['acknowledge']);

        $this->confirm($preview['action']['id'])->assertStatus(422)->assertJsonValidationErrors('acknowledged');
        $this->assertSame(ReviewReplySetting::OFF, ReviewReplySetting::modeFor($this->loft->getKey()));

        $this->confirm($preview['action']['id'], ['acknowledged' => true])->assertOk()->assertJsonPath('data.action.status', 'succeeded');
    }

    public function test_a_role_without_the_right_is_told_so_and_nothing_is_offered(): void
    {
        $this->deny($this->nora, 'agents.manage');
        [$answer] = $this->answers($this->say('Turn on learning here', [$this->loft]));

        $this->assertSame('unavailable', $answer['action']['targets'][0]['status']);
        $this->assertFalse($answer['action']['can_confirm']);
        $this->confirm($answer['action']['id'])->assertStatus(422);
        $this->assertFalse($this->learning($this->loft));
    }

    public function test_an_agent_that_cannot_take_a_setting_says_why_beside_those_that_can(): void
    {
        // None of these is connected through Channex, so none can pre-approve.
        [$answer] = $this->answers($this->say('Auto-approve inquiries: turn it on here', [$this->loft]));
        $this->assertSame('ineligible', $answer['action']['targets'][0]['status']);
        $this->assertStringContainsString('not connected through Channex', $answer['action']['targets'][0]['reason']);
    }

    public function test_a_guest_who_was_never_named_cannot_be_written_to(): void
    {
        $this->thread($this->loft, 'Maya Lindqvist');
        $this->thread($this->loft, 'Tomas Reyes');

        [$answer] = $this->answers($this->say('Tell the guest: the keys are in the box.', [$this->loft]));

        $this->assertNull($answer['action']);
        $this->assertSame('Which guest do you mean?', $answer['body']);
    }

    private function done(string $text, Property $at): string
    {
        [$preview] = $this->answers($this->say($text, [$at]));
        $this->confirm($preview['action']['id'])->assertOk()->assertJsonPath('data.action.status', 'succeeded');

        return $preview['action']['id'];
    }

    private function learning(Property $property): bool
    {
        return (bool) AgentLearningSetting::query()->where('property_id', $property->getKey())->value('enabled');
    }

    private function sentTo(string $conversation): int
    {
        return Message::query()->where('conversation_id', $conversation)->where('direction', Message::OUTBOUND)->where('is_internal_note', false)->count();
    }

    /** @return array<string, mixed> */
    private function card(Property $property): array
    {
        return collect($this->getJson('/api/v1/agents')->assertOk()->json('data'))->firstWhere('property_id', $property->getKey());
    }

    /**
     * Settings that cannot be saved at some properties, as when a service
     * behind one of them is down.
     *
     * @param  list<string>  $ids
     */
    private function failingAt(array $ids): object
    {
        $real = $this->app->make(HomeSettings::class);
        $double = new class($real, $ids) extends HomeSettings
        {
            /** @var list<string> */
            public array $calls = [];

            /** @param  list<string>  $failing */
            public function __construct(private readonly HomeSettings $real, public array $failing) {}

            public function value(Property $property, string $setting): bool|string|null
            {
                return $this->real->value($property, $setting);
            }

            public function refusal(User $user, Property $property, string $setting, bool|string $value): ?string
            {
                return $this->real->refusal($user, $property, $setting, $value);
            }

            public function caveat(Property $property, string $setting): ?string
            {
                return $this->real->caveat($property, $setting);
            }

            public function apply(User $user, Property $property, string $setting, bool|string $value): array
            {
                $this->calls[] = (string) $property->getKey();

                return in_array($property->getKey(), $this->failing, true)
                    ? ['ok' => false, 'changed' => false, 'reason' => 'The service did not answer.']
                    : $this->real->apply($user, $property, $setting, $value);
            }
        };
        $this->app->instance(HomeSettings::class, $double);

        return $double;
    }
}
