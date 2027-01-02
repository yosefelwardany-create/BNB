<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Services\HomeActivity;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Home\Concerns\BuildsHome;
use Tests\TestCase;

/**
 * The room says what is so: who needs somebody, who is at work, and what it
 * could not find out. Never busier than the day is.
 */
class HomeRoomTest extends TestCase
{
    use BuildsHome, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHome();
    }

    public function test_a_quiet_day_is_quiet(): void
    {
        $room = $this->getJson('/api/v1/home/room')->assertOk()->json('data');

        $this->assertSame([], $room['attention']);
        $this->assertSame('quiet', $room['brief']['tone']);
        $this->assertSame([], $room['stale']);
        $this->assertNotContains('reading', array_column($room['agents'], 'activity'));
        $this->assertNotContains('typing', array_column($room['agents'], 'activity'));
        // No live model is connected here, and the room says so.
        $this->assertFalse($room['live_ai']);
    }

    public function test_several_needs_at_once_are_grouped_and_put_in_order(): void
    {
        $this->waiting($this->villa, 'Tomas Reyes');
        $this->waiting($this->loft, 'Maya Lindqvist');
        $this->waiting($this->loft, 'Jonas Weber');
        $this->changeRequest();

        $attention = $this->getJson('/api/v1/home/room')->json('data.attention');

        $keys = array_column($attention, 'key');
        $this->assertCount(3, $keys);
        $this->assertSame($keys, array_unique($keys));
        $loft = collect($attention)->firstWhere('key', 'guest_waiting:'.$this->loft->getKey());
        $this->assertSame([2, '2 guests are waiting for a person'], [$loft['count'], $loft['title']]);
        $this->assertContains('change_request:'.$this->studio->getKey(), $keys);
    }

    public function test_opening_an_alert_does_not_make_it_go_away(): void
    {
        $maya = $this->waiting($this->loft, 'Maya Lindqvist');
        $key = 'guest_waiting:'.$this->loft->getKey();

        $this->postJson('/api/v1/home/open', ['attention_key' => $key])->assertCreated();
        $this->assertSame([$key], array_column($this->getJson('/api/v1/home/room')->json('data.attention'), 'key'));

        // Opened twice in a row, it is not said twice.
        $this->postJson('/api/v1/home/open', ['attention_key' => $key])->assertCreated();
        $this->assertCount(1, $this->getJson('/api/v1/home/today')->json('data.entries'));

        $maya->forceFill(['needs_human_at' => null, 'last_outbound_at' => now()])->save();
        $this->assertSame([], $this->getJson('/api/v1/home/room')->json('data.attention'));
        $this->assertStringContainsString('dealt with since', $this->postJson('/api/v1/home/open', ['attention_key' => $key])->json('data.0.body'));
    }

    public function test_imported_history_raises_nothing_and_offers_nothing(): void
    {
        $this->goLive(now()->subHour()->toIso8601String());
        $old = $this->thread($this->loft, 'Maya Lindqvist', [['guest', 'I want a refund']], [
            'topics' => ['money_claim'], 'last_inbound_at' => now()->subDays(3),
        ]);
        $old->messages()->update(['sent_at' => now()->subDays(3), 'created_at' => now()->subDays(3)]);

        $this->assertSame([], $this->getJson('/api/v1/home/room')->json('data.attention'));

        // It can still be read, and reading it sets nothing off.
        [$answer] = $this->answers($this->say('Show me the last messages from Maya', [$this->loft]));
        $this->assertSame('I want a refund', $this->block($answer, 'messages')['items'][0]['body']);
        $this->assertStringNotContainsString('pause_guest_replies', json_encode($answer['blocks']));
        $this->assertStringContainsString('No guest is waiting for a person.', $this->answers($this->say('Which guests are waiting?', [$this->loft]))[0]['body']);

        // Nothing can be switched, written down or sent on it from here,
        // by asking or by calling the tool directly.
        $record = ['type' => 'conversation', 'id' => $old->getKey()];
        foreach (['Pause replies for this guest', 'Resume replies for this guest', 'Mark this as handled', 'Add a note for Maya: asked again', 'Tell Maya: We will call you today'] as $text) {
            [$refused] = $this->answers($this->say($text, [$this->loft], $record));
            $this->assertNull($refused['action'], $text);
            $this->assertStringContainsString('only kept to read', $refused['body'], $text);
        }
        $this->postJson('/api/v1/home/actions', [
            'tool' => 'send_guest_message', 'arguments' => ['conversation_id' => $old->getKey(), 'body' => 'Hello'], 'property_ids' => [$this->loft->getKey()], 'client_key' => (string) Str::uuid(),
        ])->assertJsonMissingPath('data.0.action.id');
        $this->assertSame(0, HomeAction::query()->count());
        $this->assertSame(1, $old->messages()->count());
        $this->assertNull($old->fresh()->needs_human_at);
        $this->assertNull($old->fresh()->agent_paused_at);

        // A guest who writes again is a guest of today.
        $old->forceFill(['last_inbound_at' => now()])->save();
        [$live] = $this->answers($this->say('Pause replies for this guest', [$this->loft], $record));
        $this->assertTrue($live['action']['can_confirm']);
    }

    public function test_a_part_that_cannot_be_read_is_said_and_the_rest_still_stands(): void
    {
        $this->waiting($this->loft, 'Maya Lindqvist');
        $this->mock(HomeActivity::class)->shouldReceive('for')->andThrow(new RuntimeException('down'));

        $room = $this->getJson('/api/v1/home/room')->assertOk()->json('data');

        $this->assertSame(['What the agents are doing'], array_column($room['stale'], 'label'));
        // The one with a waiting guest is known to need somebody; of the
        // others nothing is claimed.
        $this->assertSame(['needs_you', 'unknown', 'unknown'], array_column($room['agents'], 'state'));
        $this->assertCount(1, $room['attention']);
    }

    public function test_a_booking_change_is_decided_from_its_own_evidence(): void
    {
        $change = $this->changeRequest();

        $opened = $this->postJson('/api/v1/home/open', ['attention_key' => 'change_request:'.$this->studio->getKey()])->assertCreated();
        $this->assertSame(['change_request', $change->getKey()], [$opened->json('meta.focus.record.type'), $opened->json('meta.focus.record.id')]);

        [$preview] = $this->answers($this->say('Decline the change', [$this->studio], ['type' => 'change_request', 'id' => $change->getKey()]));
        $this->assertSame('decide_change_request', $preview['action']['tool']);
        $this->assertSame(ReservationAlterationRequest::PENDING, $change->fresh()->status);
    }

    private function changeRequest(): ReservationAlterationRequest
    {
        $stay = $this->stay($this->studio, '2026-12-20', '2026-12-23');

        return ReservationAlterationRequest::query()->create([
            'organization_id' => $this->organization->getKey(),
            'reservation_id' => $stay->getKey(),
            'external_alteration_id' => 'alt-1',
            'status' => ReservationAlterationRequest::PENDING,
            'is_history' => false,
            'current_check_in' => '2026-12-20',
            'current_check_out' => '2026-12-23',
            'requested_check_in' => '2026-12-20',
            'requested_check_out' => '2026-12-24',
            'received_at' => now()->subHour(),
        ]);
    }
}
