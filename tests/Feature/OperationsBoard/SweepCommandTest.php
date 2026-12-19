<?php

declare(strict_types=1);

namespace Tests\Feature\OperationsBoard;

use App\Domain\Operations\Board\BotSettings;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskChange;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\OperationsBoard\Concerns\BuildsOperationsBoard;
use Tests\TestCase;

/**
 * The bots' scheduled round: it catches what the events missed, finds its own
 * earlier work instead of repeating it, and stays out of an account that
 * switched the bots off.
 */
class SweepCommandTest extends TestCase
{
    use BuildsOperationsBoard;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBoard();
    }

    protected function tearDown(): void
    {
        try {
            $this->assertNothingWentWrong();
        } finally {
            parent::tearDown();
        }
    }

    public function test_the_sweep_reads_a_message_the_events_missed_and_does_it_once(): void
    {
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $this->guestWrites($this->thread($stay), 'The wifi is not working at all.', read: false);

        $this->assertCount(0, $this->botCards());

        $this->artisan('operations:bots-sweep')->assertSuccessful();
        $this->artisan('operations:bots-sweep')->assertSuccessful();

        $cards = $this->botCards()->filter(fn (Task $card): bool => in_array('wifi', $card->labelList(), true));
        $this->assertCount(1, $cards);
        $this->assertSame(1, TaskChange::query()
            ->where('task_id', $cards->first()->getKey())
            ->where('action', TaskChange::CREATED)
            ->count());
    }

    public function test_the_sweep_leaves_an_account_with_the_bots_off_alone(): void
    {
        app(BotSettings::class)->set($this->organization, false);
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $this->guestWrites($this->thread($stay), 'The wifi is not working at all.', read: false);

        $this->artisan('operations:bots-sweep')->assertSuccessful();

        $this->assertCount(0, $this->botCards());
        $this->assertSame(0, TaskChange::query()->count());
    }

    public function test_the_sweep_is_scheduled_every_fifteen_minutes(): void
    {
        // Listing the schedule loads routes/schedule.php, as the scheduler
        // does: in a full run nothing else may have loaded it yet.
        Artisan::call('schedule:list');

        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'operations:bots-sweep'));

        $this->assertNotNull($event, 'operations:bots-sweep is not on the schedule.');
        $this->assertSame('*/15 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
