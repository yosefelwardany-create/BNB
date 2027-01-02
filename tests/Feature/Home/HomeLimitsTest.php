<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Domain\Agents\Enums\AgentCapability;
use App\Domain\Agents\Models\AgentAction;
use App\Domain\Agents\Services\ScriptedAIProvider;
use App\Domain\Integrations\Providers\AI\EchoAIProvider;
use App\Domain\Operations\Models\PhotoStandard;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\Unit;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Reviews\Models\ReviewReplySetting;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Home\Concerns\BuildsHome;
use Tests\TestCase;

/**
 * Where Home stops: what a role does not reach, what a change does not undo,
 * and what it will not offer because it could not keep the promise.
 */
class HomeLimitsTest extends TestCase
{
    use BuildsHome, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHome();
    }

    /** An agent answers from everything it knows, so it is asked only by somebody who may manage it. */
    public function test_an_agent_is_asked_in_free_words_only_by_somebody_who_manages_it(): void
    {
        $ai = (new ScriptedAIProvider)->reply('The oven has a grill.');
        $this->app->instance(EchoAIProvider::class, $ai);
        $this->deny($this->nora, 'properties.update');

        [$answer] = $this->answers($this->say('Does the oven have a grill?', [$this->loft]));

        $this->assertStringContainsString('needs permission to manage the property', $answer['body']);
        $this->assertSame([], $ai->seen);
    }

    public function test_what_an_agent_told_closes_with_the_permission_it_was_asked_under(): void
    {
        $this->app->instance(EchoAIProvider::class, (new ScriptedAIProvider)->reply('Maya owes 120 EUR.'));
        $this->say('Does the oven have a grill?', [$this->loft]);
        $this->assertStringContainsString('120 EUR', $this->getJson('/api/v1/home/today')->getContent());

        $this->deny($this->nora, 'payments.view');

        $this->assertStringNotContainsString('120 EUR', $this->getJson('/api/v1/home/today')->getContent());
    }

    /** The line that sums a group up is as closed as what it sums up. */
    public function test_the_summary_of_a_group_closes_with_its_answers(): void
    {
        $this->waiting($this->loft, 'Maya Lindqvist');
        $this->say('Which guests are waiting?', [$this->loft, $this->studio]);

        $this->deny($this->nora, 'messages.view');
        $entries = $this->getJson('/api/v1/home/today')->json('data.entries');

        $this->assertSame([null, ...array_fill(0, 3, 'Your role no longer shows you this.')], array_column($entries, 'hidden'));
    }

    public function test_the_model_that_picks_a_screen_is_not_given_the_record_on_it(): void
    {
        $maya = $this->waiting($this->loft, 'Maya Lindqvist');
        $ai = (new ScriptedAIProvider)->reply('{"tool": null}');
        $this->app->instance(EchoAIProvider::class, $ai);

        $this->say('Is anything odd going on with this one?', [$this->loft], ['type' => 'conversation', 'id' => $maya->getKey()]);

        $this->assertNotSame([], $ai->seen);
        $this->assertStringNotContainsString($maya->getKey(), json_encode($ai->seen[0]->messages));
    }

    /** An item about two properties must not come back as one about the rest. */
    public function test_an_item_about_properties_out_of_reach_is_not_brought_into_today(): void
    {
        $lena = $this->limitedTo($this->loft, $this->studio, $this->villa);
        $this->signIn($lena);
        $this->say('Turn on learning at Cascais Villa');
        $this->travel(1)->days();
        $entry = $this->getJson('/api/v1/home/days/2026-12-12')->json('data.entries.1');
        $this->assertTrue($entry['can_carry']);

        $membership = $lena->membershipFor($this->organization);
        $membership->properties()->sync([$this->loft->getKey(), $this->studio->getKey()]);
        $this->app->make(AccessControl::class)->forget($membership);

        $this->postJson('/api/v1/home/carry', ['entry_id' => $entry['id']])->assertStatus(422);
        $this->assertSame([], $this->getJson('/api/v1/home/today')->json('data.entries'));
    }

    public function test_a_date_that_does_not_exist_is_not_a_day(): void
    {
        foreach (['2026-02-31', '2026-13-01', '0000-00-00'] as $date) {
            $this->getJson("/api/v1/home/days/{$date}")->assertNotFound();
        }
    }

    public function test_undo_is_about_what_was_done_not_what_was_only_looked_at(): void
    {
        [$first] = $this->answers($this->say('Turn on learning here', [$this->loft]));
        $this->confirm($first['action']['id'])->assertOk();
        $this->say('Put review replies in draft-for-approval mode here.', [$this->loft]);

        [$undo] = $this->answers($this->say('Undo that', [$this->loft]));

        $this->assertEqualsCanonicalizing(['setting' => 'learning', 'values' => [$this->loft->getKey() => false]], $this->action($undo['action']['id'])->arguments);
    }

    /** Setting a switch back can let an agent write unread again, and says so as the switch does. */
    public function test_an_undo_that_lets_an_agent_post_unread_takes_the_same_second_yes(): void
    {
        ReviewReplySetting::choose($this->loft, ReviewReplySetting::AUTOMATIC, $this->nora->getKey());
        [$off] = $this->answers($this->say('Put review replies in draft-for-approval mode here.', [$this->loft]));
        $this->assertNull($off['action']['acknowledge']);
        $this->confirm($off['action']['id'])->assertOk();

        [$undo] = $this->answers($this->say('Undo that', [$this->loft]));

        $this->assertStringContainsString('without a person reading them first', $undo['action']['acknowledge']);
        $this->confirm($undo['action']['id'])->assertStatus(422);
        $this->assertSame(ReviewReplySetting::DRAFT, ReviewReplySetting::modeFor($this->loft->getKey()));
    }

    /** Resuming lifts every reason at once, so it is no undo for a guest who was handed over. */
    public function test_undoing_a_pause_never_lifts_a_hand_off(): void
    {
        $this->waiting($this->loft, 'Maya Lindqvist');
        $this->thread($this->loft, 'Theo Marsh');

        foreach (['Maya' => false, 'Theo' => true] as $guest => $offered) {
            [$preview] = $this->answers($this->say("Pause replies for {$guest}", [$this->loft]));
            $done = $this->confirm($preview['action']['id'])->assertOk()->json('data');
            $this->assertSame(['succeeded', $offered], [$done['action']['status'], $done['action']['can_undo']], $guest);
        }
    }

    public function test_a_booking_change_needs_the_right_to_write_to_guests(): void
    {
        $change = $this->change();
        $this->deny($this->nora, 'messages.send');

        $waiting = json_encode($this->answers($this->say('What is waiting for my approval?', [$this->studio])));
        $this->assertStringContainsString('Open the booking', $waiting);
        $this->assertStringNotContainsString('decide_change_request', $waiting);

        [$answer] = $this->answers($this->say('Accept the change', [$this->studio], ['type' => 'change_request', 'id' => $change->getKey()]));
        $this->assertNull($answer['action']);
    }

    public function test_a_change_that_collides_with_another_stay_says_so_before_anybody_accepts(): void
    {
        $change = $this->change();
        $this->stay($this->studio, '2026-12-23', '2026-12-26');

        [$preview] = $this->answers($this->say('Accept the change', [$this->studio], ['type' => 'change_request', 'id' => $change->getKey()]));

        // On a channel it can still go through, with eyes open. Applied here it cannot.
        $this->assertTrue($preview['action']['acknowledge'] !== null || ! $preview['action']['can_confirm'], json_encode($preview));
        $this->confirm($preview['action']['id']);
        $this->assertSame(ReservationAlterationRequest::PENDING, $change->fresh()->status);
    }

    public function test_an_agent_is_not_let_write_to_a_guest_from_before_go_live(): void
    {
        $old = $this->thread($this->loft, 'Maya Lindqvist');
        $asked = AgentAction::factory()->create([
            'organization_id' => $this->organization->getKey(), 'property_id' => $this->loft->getKey(), 'conversation_id' => $old->getKey(),
            'capability' => AgentCapability::SendMessage, 'arguments' => ['body' => 'Hello'], 'summary' => 'Say hello.',
        ]);
        $decide = fn (string $decision) => $this->postJson('/api/v1/home/actions', [
            'tool' => 'decide_agent_action', 'arguments' => ['agent_action_id' => $asked->getKey(), 'decision' => $decision], 'property_ids' => [$this->loft->getKey()], 'client_key' => (string) Str::uuid(),
        ]);
        $this->goLive(now()->addHour()->toIso8601String());

        $decide('approve')->assertStatus(422)->assertJsonValidationErrors(['arguments' => 'from before Habitat went live']);
        $decide('reject')->assertCreated()->assertJsonPath('data.0.action.can_confirm', true);
    }

    /** Two apartments under one property, one with its check on: neither "on" nor "off" is true of it. */
    public function test_a_property_with_some_checks_on_is_shown_as_it_is_and_not_undone_into_something_else(): void
    {
        foreach ([true, false] as $active) {
            $unit = Unit::factory()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $this->loft->getKey()]);
            PhotoStandard::query()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $this->loft->getKey(), 'unit_id' => $unit->getKey(), 'is_active' => $active]);
        }

        [$preview] = $this->answers($this->say('Turn off the photo check here', [$this->loft]));
        $this->assertSame(['On for some of its apartments', 'Off', 'ready'], [
            $preview['action']['targets'][0]['before'], $preview['action']['targets'][0]['after'], $preview['action']['targets'][0]['status'],
        ]);

        $done = $this->confirm($preview['action']['id'])->assertOk()->json('data');
        $this->assertSame(['succeeded', false], [$done['action']['status'], $done['action']['can_undo']]);
        $this->assertSame(0, PhotoStandard::query()->where('is_active', true)->count());
    }

    /** The day a calendar is closed on is the apartment's, not the office's. */
    public function test_tonight_is_the_night_at_the_property(): void
    {
        $this->travelTo('2026-12-13 03:00:00');
        $this->loft->forceFill(['timezone' => 'America/Los_Angeles'])->save();

        foreach ([[$this->loft, '2026-12-12'], [$this->studio, '2026-12-13']] as [$property, $night]) {
            [$preview] = $this->answers($this->say('Block tonight here', [$property]));
            $this->assertSame([$night, $night], array_values(array_intersect_key($this->action($preview['action']['id'])->arguments, ['from' => 1, 'to' => 1])), $property->name);
        }
    }

    /** A guest who wrote before any booking has no property yet, and can still be dealt with. */
    public function test_a_guest_known_to_no_property_can_be_marked_handled(): void
    {
        $maya = $this->waiting($this->loft, 'Maya Lindqvist');
        [$preview] = $this->answers($this->say('Mark Maya as handled', [$this->loft]));
        $maya->forceFill(['property_id' => null])->save();
        $this->action($preview['action']['id'])->targets()->update(['property_id' => null]);

        $this->confirm($preview['action']['id'], ['acknowledged' => true])->assertOk()->assertJsonPath('data.action.status', 'succeeded');
        $this->assertNull($maya->fresh()->needs_human_at);
    }

    private function change(): ReservationAlterationRequest
    {
        $stay = $this->stay($this->studio, '2026-12-20', '2026-12-23');

        return ReservationAlterationRequest::query()->create([
            'organization_id' => $this->organization->getKey(), 'reservation_id' => $stay->getKey(), 'external_alteration_id' => 'alt-1',
            'status' => ReservationAlterationRequest::PENDING, 'is_history' => false,
            'current_check_in' => '2026-12-20', 'current_check_out' => '2026-12-23',
            'requested_check_in' => '2026-12-20', 'requested_check_out' => '2026-12-24',
            'received_at' => now()->subHour(),
        ]);
    }
}
