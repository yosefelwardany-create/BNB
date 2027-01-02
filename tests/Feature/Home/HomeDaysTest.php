<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Domain\Agents\Models\AgentLearningSetting;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeDay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Home\Concerns\BuildsHome;
use Tests\TestCase;

/**
 * One conversation a day, in the workspace's own time, the same on every tab
 * and device. Yesterday can be read and not rewritten.
 */
class HomeDaysTest extends TestCase
{
    use BuildsHome, RefreshDatabase;

    public function test_the_day_turns_at_midnight_in_the_workspace_not_in_utc(): void
    {
        // 23:30 in Auckland is still the morning of the same day in UTC.
        $this->buildHome('2026-07-10 11:30:00');
        $this->organization->forceFill(['timezone' => 'Pacific/Auckland'])->save();

        $this->say('What needs me?');
        $this->assertSame(['2026-07-10', 'Pacific/Auckland'], [$this->getJson('/api/v1/home/today')->json('data.date'), $this->getJson('/api/v1/home/today')->json('data.timezone')]);

        $this->travel(31)->minutes();
        $today = $this->getJson('/api/v1/home/today')->json('data');
        $this->assertSame('2026-07-11', $today['date']);
        $this->assertSame([], $today['entries']);
        $this->assertSame(['2026-07-10'], array_column($this->getJson('/api/v1/home/days')->json('data'), 'date'));
    }

    public function test_a_draft_and_the_agent_in_focus_survive_midnight(): void
    {
        $this->buildHome('2026-12-12 23:58:00');
        $this->putJson('/api/v1/home/focus', ['mode' => 'agent', 'property_ids' => [$this->loft->getKey()], 'record' => null])->assertOk();
        $this->putJson('/api/v1/home/drafts', ['scope_key' => 'agent:'.$this->loft->getKey(), 'body' => 'Ask about the boi'])->assertOk();

        $this->travel(5)->minutes();
        $today = $this->getJson('/api/v1/home/today')->assertOk()->json('data');

        $this->assertSame('2026-12-13', $today['date']);
        $this->assertSame(['agent', [$this->loft->getKey()]], [$today['focus']['mode'], $today['focus']['property_ids']]);
        $this->assertSame('Ask about the boi', $today['drafts']['agent:'.$this->loft->getKey()]['body']);

        // Written from a tab still showing yesterday, it lands on today.
        $this->assertSame('2026-12-13', $this->say('What needs me?', [$this->loft])->json('meta.day'));
        // Sent, so that agent's draft is gone.
        $this->assertArrayNotHasKey('agent:'.$this->loft->getKey(), $this->getJson('/api/v1/home/today')->json('data.drafts'));
    }

    public function test_two_tabs_opening_the_same_morning_share_one_day(): void
    {
        $this->buildHome();
        $this->getJson('/api/v1/home/today')->assertOk();
        $this->getJson('/api/v1/home/today')->assertOk();
        $this->getJson('/api/v1/home/days/2026-12-12')->assertOk();

        $this->assertSame(1, HomeDay::query()->count());
    }

    public function test_drafts_are_kept_per_agent(): void
    {
        $this->buildHome();
        $this->putJson('/api/v1/home/drafts', ['scope_key' => 'habitat', 'body' => 'For everybody'])->assertOk();
        $this->putJson('/api/v1/home/drafts', ['scope_key' => 'agent:'.$this->loft->getKey(), 'body' => 'For Ada'])->assertOk();

        $drafts = $this->getJson('/api/v1/home/today')->json('data.drafts');
        $this->assertSame(['For Ada', 'For everybody'], [$drafts['agent:'.$this->loft->getKey()]['body'], $drafts['habitat']['body']]);

        $this->putJson('/api/v1/home/drafts', ['scope_key' => 'nonsense', 'body' => 'x'])->assertStatus(422);
    }

    public function test_an_earlier_day_can_be_read_and_changes_nothing(): void
    {
        $this->buildHome();
        [$preview] = $this->answers($this->say('Turn on learning here', [$this->loft]));
        $this->travel(1)->days();

        $past = $this->getJson('/api/v1/home/days/2026-12-12')->assertOk()->json('data');
        $entry = $past['entries'][1];
        $this->assertTrue($past['read_only']);
        $this->assertSame(['expired', false, false, false], [$entry['action']['status'], $entry['action']['can_confirm'], $entry['action']['can_cancel'], $entry['action']['can_apply_elsewhere']]);

        $this->assertSame('expired', $this->confirm($preview['action']['id'])->assertOk()->json('data.action.status'));
        $this->assertSame(0, AgentLearningSetting::query()->where('enabled', true)->count());

        $this->getJson('/api/v1/home/days/2026-01-01')->assertNotFound();
        $this->getJson('/api/v1/home/days/not-a-day')->assertNotFound();
    }

    public function test_an_open_change_is_brought_into_today_with_a_fresh_look_and_a_way_back(): void
    {
        $this->buildHome();
        $this->say('Turn on learning here', [$this->loft]);
        $this->travel(1)->days();

        $entry = $this->getJson('/api/v1/home/days/2026-12-12')->json('data.entries.1');
        $this->assertTrue($entry['can_carry']);

        $carried = $this->postJson('/api/v1/home/carry', ['entry_id' => $entry['id']])->assertCreated()->json('data.0');
        $this->assertSame(['date' => '2026-12-12', 'entry_id' => $entry['id']], $carried['carried_from']);
        $this->assertSame('2026-12-13', $carried['date']);
        // Looked at again and asked again: nothing ran because it was carried.
        $this->assertSame('awaiting', $carried['action']['status']);
        $this->assertNotSame($entry['action']['id'], $carried['action']['id']);
        $this->assertSame(0, AgentLearningSetting::query()->where('enabled', true)->count());

        // Twice is the same item, and yesterday says it has been taken over.
        $this->assertSame($carried['id'], $this->postJson('/api/v1/home/carry', ['entry_id' => $entry['id']])->json('data.0.id'));
        $this->assertFalse($this->getJson('/api/v1/home/days/2026-12-12')->json('data.entries.1.can_carry'));
        $this->assertSame(2, HomeAction::query()->count());
    }

    public function test_an_alert_carried_over_says_when_it_was_dealt_with_since(): void
    {
        $this->buildHome();
        $maya = $this->waiting($this->loft, 'Maya Lindqvist');
        $this->postJson('/api/v1/home/open', ['attention_key' => 'guest_waiting:'.$this->loft->getKey()])->assertCreated();
        $this->travel(1)->days();
        $entry = $this->getJson('/api/v1/home/days/2026-12-12')->json('data.entries.0');
        $this->assertTrue($entry['can_carry']);

        $maya->forceFill(['needs_human_at' => null, 'needs_human_reason' => null, 'last_outbound_at' => CarbonImmutable::now()])->save();
        $carried = $this->postJson('/api/v1/home/carry', ['entry_id' => $entry['id']])->assertCreated()->json('data.0');

        $this->assertStringContainsString('dealt with since', $carried['body']);
        $this->assertSame($entry['id'], $carried['carried_from']['entry_id']);
    }

    public function test_what_changed_since_the_last_visit_is_told_good_news_included(): void
    {
        $this->buildHome();
        $maya = $this->waiting($this->loft, 'Maya Lindqvist');
        $this->assertNull($this->getJson('/api/v1/home/room')->json('data.since_last_visit'));
        $this->postJson('/api/v1/home/visit')->assertOk();

        $this->travel(2)->hours();
        $maya->forceFill(['needs_human_at' => null, 'needs_human_reason' => null, 'last_outbound_at' => CarbonImmutable::now()])->save();
        $this->waiting($this->villa, 'Tomas Reyes');

        $since = $this->getJson('/api/v1/home/room')->assertOk()->json('data.since_last_visit');
        $tones = array_column($since['changes'], 'tone', 'property_id');
        $this->assertSame('warning', $tones[$this->villa->getKey()]);
        $this->assertSame('good', $tones[$this->loft->getKey()]);
    }
}
