<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Messaging\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Home\Concerns\BuildsHome;
use Tests\TestCase;

/**
 * One whole working day on Home: open the room, see who needs somebody, open
 * it, decide, see what came of it, and find it all in the day's record.
 */
class HomeFirstPathTest extends TestCase
{
    use BuildsHome, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHome();
    }

    public function test_an_alert_is_opened_decided_and_kept_in_the_day(): void
    {
        $maya = $this->waiting($this->loft, 'Maya Lindqvist', 'Asked for a refund.', 'The heating is broken, I want my money back.');
        $other = $this->thread($this->loft, 'Tomas Reyes', [['guest', 'What is the wifi?']]);

        // The room: the agent that needs somebody, and the others at rest.
        $room = $this->getJson('/api/v1/home/room')->assertOk()->json('data');
        $this->assertSame('Europe/Lisbon', $room['workspace']['timezone']);
        $this->assertSame('2026-12-12', $room['today']);
        $this->assertCount(3, $room['agents']);
        $this->assertSame('guest_waiting:'.$this->loft->getKey(), $room['attention'][0]['key']);
        $this->assertSame('interrupt', $room['attention'][0]['severity']);
        $this->assertTrue($room['attention'][0]['urgent']);
        $this->assertSame('Ada', $room['attention'][0]['agent_name']);
        $this->assertSame([], $room['stale']);

        // Opening it brings Ada forward with the evidence, and settles nothing.
        $opened = $this->postJson('/api/v1/home/open', ['attention_key' => $room['attention'][0]['key']])->assertCreated();
        $entry = $opened->json('data.0');
        $this->assertSame('agent', $opened->json('meta.focus.mode'));
        $this->assertSame([$this->loft->getKey()], $opened->json('meta.focus.property_ids'));
        $this->assertSame($maya->getKey(), $opened->json('meta.focus.record.id'));
        $this->assertSame('Ada', $entry['author']['name']);
        $this->assertSame('The heating is broken, I want my money back.', $this->block($entry, 'messages')['items'][0]['body']);
        $this->assertNotNull($maya->fresh()->needs_human_at);

        // "This guest" is the one on screen. It is a preview: nobody is paused yet.
        $record = $opened->json('meta.focus.record');
        [$preview] = $this->answers($this->say('Pause replies for this guest', [$this->loft], ['type' => $record['type'], 'id' => $record['id']]));
        $this->assertSame('awaiting', $preview['action']['status']);
        $this->assertSame('pause_guest_replies', $preview['action']['tool']);
        $this->assertStringContainsString('Maya Lindqvist', $preview['action']['targets'][0]['record_label']);
        $this->assertNull($maya->fresh()->agent_paused_at);

        // Confirmed: this guest is paused, every other guest is untouched.
        $done = $this->confirm($preview['action']['id'])->assertOk()->json('data');
        $this->assertSame('succeeded', $done['action']['status']);
        $this->assertSame('Nora Vale', $done['action']['confirmed_by']);
        $this->assertNotNull($maya->fresh()->agent_paused_at);
        $this->assertNull($other->fresh()->agent_paused_at);
        $this->assertSame(1, AuditLog::query()->where('action', 'home.pause_guest_replies')->count());

        // Nothing was written to any guest by any of this.
        $this->assertSame(0, Message::query()->where('direction', Message::OUTBOUND)->where('is_internal_note', false)->count());

        // The day holds all of it, tomorrow too, when it can only be read.
        $today = $this->getJson('/api/v1/home/today')->assertOk()->json('data');
        $this->assertFalse($today['read_only']);
        $this->assertSame(['agent', 'operator', 'agent'], array_column($today['entries'], 'role'));

        $this->travel(1)->days();
        $past = $this->getJson('/api/v1/home/days/2026-12-12')->assertOk()->json('data');
        $this->assertTrue($past['read_only']);
        $this->assertSame('succeeded', $past['entries'][2]['action']['status']);
        $this->assertSame('Nora Vale', $past['entries'][2]['action']['confirmed_by']);
        $this->assertFalse($past['entries'][2]['action']['can_undo']);
        $this->assertSame([], $this->getJson('/api/v1/home/today')->json('data.entries'));
        $this->assertSame([['date' => '2026-12-12', 'messages' => 1, 'decisions' => 1]], $this->getJson('/api/v1/home/days')->json('data'));
    }
}
