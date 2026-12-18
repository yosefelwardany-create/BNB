<?php

declare(strict_types=1);

namespace Tests\Feature\OperationsBoard;

use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Operations\Board\BotSettings;
use App\Domain\Operations\Board\Labels;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Events\TaskCompleted;
use App\Domain\Operations\Events\TaskCreated;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskAgent;
use App\Domain\Operations\Models\TaskChange;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Reservations\Events\ReservationCancelled;
use App\Support\Money\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\OperationsBoard\Concerns\BuildsOperationsBoard;
use Tests\TestCase;

/**
 * The rules the property agents follow on the Operations board, one by one:
 * what a guest's words, a booking and a clean make them do, that they never
 * do it twice, that they stay out when switched off, and that they never
 * send anything to anybody.
 */
class BotRulesTest extends TestCase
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

    // ------------------------------------------------------------------
    // A guest reports a problem
    // ------------------------------------------------------------------

    public function test_a_problem_report_makes_a_labelled_card_with_a_deadline_and_its_source(): void
    {
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $thread = $this->thread($stay);

        $message = $this->guestWrites($thread, 'Hi, the shower is leaking all over the bathroom floor.');

        $card = $this->botCards()->sole();
        $this->assertStringStartsWith('Plumbing: "', $card->title);
        $this->assertSame(['maintenance', 'plumbing'], Labels::sorted($card->labelList()));
        $this->assertSame('maintenance', $card->kind->value);
        // The guest is in the flat: high, and sorted before their next night.
        $this->assertSame('high', $card->priority->value);
        $this->assertSame('2027-03-10T20:00:00+00:00', $this->iso($card->due_at));
        $this->assertSame(TaskStatus::Pending, $card->status);
        $this->assertSame($stay->getKey(), $card->reservation_id);
        $this->assertStringContainsString('the shower is leaking', $card->description);

        $change = TaskChange::query()->where('task_id', $card->getKey())->where('action', TaskChange::CREATED)->sole();
        $this->assertSame(TaskChange::ACTOR_AGENT, $change->actor_type);
        $this->assertSame('Nova', $change->actor_name);
        $this->assertSame($this->property->getKey(), $change->actor_id);
        $this->assertSame('problem_report', $change->rule);
        $this->assertStringContainsString('reported a plumbing problem', $change->reason);
        $this->assertSame('message', $change->source_type);
        $this->assertSame($message->getKey(), $change->source_id);
        $this->assertSame('/inbox?conversation='.$thread->getKey(), $change->source_url);
        $this->assertSame('2027-03-10T20:00:00+00:00', $change->after['due_at']);

        // The property's agent is responsible for it.
        $this->assertSame([$this->property->getKey()], TaskAgent::query()->where('task_id', $card->getKey())->pluck('property_id')->all());
    }

    public function test_an_urgent_problem_is_urgent_and_due_within_two_hours(): void
    {
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);

        $this->guestWrites($this->thread($stay), 'URGENT: the toilet is leaking and flooding the bathroom!');

        $card = $this->botCards()->sole();
        $this->assertSame('urgent', $card->priority->value);
        $this->assertContains('urgent', $card->labelList());
        $this->assertSame('2027-03-10T11:00:00+00:00', $this->iso($card->due_at));
    }

    public function test_the_same_problem_never_makes_a_second_card(): void
    {
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $thread = $this->thread($stay);

        $message = $this->guestWrites($thread, 'The shower is leaking.');

        // The same message read again (a retry, the sweep), even with the
        // read marker gone.
        $this->bot()->onGuestMessage($message);
        Cache::flush();
        $this->bot()->onGuestMessage($message);

        // The guest writes about it again.
        $again = $this->guestWrites($thread, 'The shower is still leaking, the floor is wet.');

        $card = $this->botCards()->sole();
        $this->assertSame([$message->getKey(), $again->getKey()], $card->metadata['ops_bot']['message_ids']);
        $this->assertSame(1, TaskChange::query()->where('task_id', $card->getKey())->count());
    }

    public function test_an_urgent_follow_up_raises_the_card_it_is_about(): void
    {
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $thread = $this->thread($stay);

        $this->guestWrites($thread, 'The heating is broken.');
        $this->guestWrites($thread, 'The heating is still broken and it is urgent, we are freezing!');

        $card = $this->botCards()->sole();
        $this->assertSame('urgent', $card->priority->value);
        $this->assertSame('2027-03-10T11:00:00+00:00', $this->iso($card->due_at));
        $this->assertSame(
            [TaskChange::CREATED, TaskChange::UPDATED, TaskChange::DEADLINE_CHANGED],
            TaskChange::query()->where('task_id', $card->getKey())->orderBy('created_at')->orderBy('id')->pluck('action')->all(),
        );
    }

    // ------------------------------------------------------------------
    // A guest asks for something
    // ------------------------------------------------------------------

    public function test_a_request_makes_a_guest_request_card_due_before_it_is_needed(): void
    {
        $stay = $this->stay($this->property, '2027-03-15', '2027-03-18');

        $this->guestWrites($this->thread($stay), 'Could we check in early, around 11am?');

        $card = $this->botCards()->sole();
        $this->assertSame('guest_request', $card->kind->value);
        $this->assertSame(['early check-in', 'guest request'], Labels::sorted($card->labelList()));
        $this->assertSame('Early check-in for Sam Rivers (arrives Mon 15 Mar)', $card->title);
        // The day before the guest arrives, at six in the evening.
        $this->assertSame('2027-03-14T18:00:00+00:00', $this->iso($card->due_at));
        $this->assertStringContainsString('Nothing has been said to the guest', $card->description);

        $change = TaskChange::query()->where('task_id', $card->getKey())->sole();
        $this->assertSame('guest_request', $change->rule);
    }

    public function test_a_request_from_a_guest_with_no_stay_to_come_is_left_alone(): void
    {
        $past = $this->stay($this->property, '2027-02-01', '2027-02-05', ['status' => 'checked_out']);

        $this->guestWrites($this->thread($past), 'Could we check in early next time?');

        $this->assertCount(0, $this->botCards());
    }

    // ------------------------------------------------------------------
    // Bookings
    // ------------------------------------------------------------------

    public function test_a_booking_with_no_clean_before_it_gets_a_preparation_card(): void
    {
        $stay = $this->stay($this->property, '2027-03-15', '2027-03-18');

        $this->bot()->onReservationBooked($stay);
        $this->bot()->onReservationBooked($stay->fresh());

        $card = $this->botCards()->sole();
        $this->assertSame('preparation', $card->kind->value);
        $this->assertSame([Labels::ARRIVAL], $card->labelList());
        $this->assertSame('2027-03-15T15:00:00+00:00', $this->iso($card->due_at));

        $change = TaskChange::query()->where('task_id', $card->getKey())->sole();
        $this->assertSame('arrival_preparation', $change->rule);
        $this->assertSame('reservation', $change->source_type);
        $this->assertSame('/reservations?search='.$stay->confirmation_code, $change->source_url);
    }

    public function test_the_clean_before_an_arrival_is_linked_and_not_duplicated(): void
    {
        $leaving = $this->stay($this->property, '2027-03-07', '2027-03-12', ['status' => 'checked_in']);
        $turnover = $this->turnoverFor($leaving);
        $arriving = $this->stay($this->property, '2027-03-12', '2027-03-16');

        $this->bot()->onReservationBooked($arriving);
        $this->bot()->onReservationBooked($arriving->fresh());

        // No card of the bots' own, and still the one clean.
        $this->assertCount(0, $this->botCards());
        $this->assertSame(1, Task::query()->where('generation_key', 'turnover:'.$leaving->getKey())->count());

        $turnover->refresh();
        $this->assertSame([$arriving->getKey()], $turnover->metadata['ops_bot']['prepares']);
        $this->assertSame([$this->property->getKey()], TaskAgent::query()->where('task_id', $turnover->getKey())->pluck('property_id')->all());

        // Taken on once (when the clean was scheduled), with the booking as source.
        $link = TaskChange::query()->where('task_id', $turnover->getKey())->where('rule', 'turnover_link')->sole();
        $this->assertSame(TaskChange::UPDATED, $link->action);
        $this->assertSame(['responsible_agents' => []], $link->before);
        $this->assertSame(['responsible_agents' => [$this->property->getKey()]], $link->after);
        $this->assertSame('reservation', $link->source_type);
    }

    public function test_a_clean_scheduled_later_takes_over_from_the_preparation_card(): void
    {
        $arriving = $this->stay($this->property, '2027-03-12', '2027-03-16');
        $this->bot()->onReservationBooked($arriving);
        $prep = $this->botCards()->sole();

        // A stay before it is booked and its clean scheduled: the scheduler
        // announces the clean and the bot hears it.
        $leaving = $this->stay($this->property, '2027-03-09', '2027-03-12', ['status' => 'checked_in']);
        $turnover = $this->turnoverFor($leaving);

        $prep = Task::includingRemoved()->findOrFail($prep->getKey());
        $this->assertTrue($prep->isRemoved());
        $removal = TaskChange::query()->where('task_id', $prep->getKey())->where('action', TaskChange::REMOVED)->sole();
        $this->assertSame('covered_by_turnover', $removal->rule);
        $this->assertSame('task', $removal->source_type);
        $this->assertSame($turnover->getKey(), $removal->source_id);
    }

    public function test_a_cancelled_booking_takes_its_open_bot_cards_off_the_board_restorably(): void
    {
        $stay = $this->stay($this->property, '2027-03-15', '2027-03-18');
        $thread = $this->thread($stay);
        $this->bot()->onReservationBooked($stay);
        $this->guestWrites($thread, 'Could we check in early, around 11am?');
        // A problem in the flat stays a problem after the booking goes.
        $this->guestWrites($thread, 'The wifi is not working at all.');

        $this->assertCount(3, $this->botCards());

        $stay->forceFill(['status' => 'cancelled'])->save();
        $this->bot()->onReservationCancelled($stay->fresh());
        $this->bot()->onReservationCancelled($stay->fresh());

        $cards = $this->botCards();
        $removed = $cards->filter(fn (Task $card): bool => $card->isRemoved());
        $this->assertCount(2, $removed);
        $this->assertEqualsCanonicalizing(['prepare', 'request'], $removed->map(fn (Task $card): string => $card->metadata['ops_bot']['purpose'])->all());
        $this->assertSame('issue', $cards->first(fn (Task $card): bool => ! $card->isRemoved())->metadata['ops_bot']['purpose']);

        foreach ($removed as $card) {
            // Removed, not cancelled: hidden from every list, kept whole.
            $this->assertSame(TaskStatus::Pending, $card->status);
            $this->assertNull(Task::query()->find($card->getKey()));

            $change = TaskChange::query()->where('task_id', $card->getKey())->where('action', TaskChange::REMOVED)->sole();
            $this->assertSame('booking_cancelled', $change->rule);
            $this->assertStringContainsString('was cancelled', $change->reason);
            $this->assertSame('/reservations?search='.$stay->confirmation_code, $change->source_url);
        }

        // And a person can put one back.
        $admin = $this->createUser($this->organization);
        $this->actingAsUser($admin, $this->organization)
            ->postJson('/api/v1/operations/cards/'.$removed->first()->getKey().'/restore')
            ->assertOk()
            ->assertJsonPath('data.removed_at', null);
        $this->assertNotNull(Task::query()->find($removed->first()->getKey()));
    }

    public function test_the_cancellation_event_reaches_the_bots(): void
    {
        $stay = $this->stay($this->property, '2027-03-15', '2027-03-18');
        $this->bot()->onReservationBooked($stay);

        $stay->forceFill(['status' => 'cancelled'])->save();
        ReservationCancelled::dispatch($stay->fresh(), Money::of(0, 'EUR'));

        $this->assertTrue($this->botCards()->sole()->isRemoved());
    }

    public function test_new_dates_move_the_deadlines_that_follow_the_booking(): void
    {
        $stay = $this->stay($this->property, '2027-03-15', '2027-03-18');
        $this->guestWrites($this->thread($stay), 'Could we check in early, around 11am?');
        $card = $this->botCards()->sole();

        $stay->forceFill(['check_in_date' => '2027-03-20', 'check_out_date' => '2027-03-23'])->save();
        $this->bot()->onReservationChanged($stay->fresh());

        $card->refresh();
        $this->assertSame('2027-03-19T18:00:00+00:00', $this->iso($card->due_at));
        $change = TaskChange::query()->where('task_id', $card->getKey())->where('action', TaskChange::DEADLINE_CHANGED)->sole();
        $this->assertSame('booking_dates_changed', $change->rule);
        $this->assertSame(['due_at' => '2027-03-14T18:00:00+00:00'], $change->before);

        // A deadline a person set is theirs: the next move leaves it.
        $admin = $this->createUser($this->organization);
        $this->actingAsUser($admin, $this->organization)
            ->patchJson('/api/v1/operations/cards/'.$card->getKey(), ['due_at' => '2027-03-18T12:00:00Z'])
            ->assertOk();

        $stay->forceFill(['check_in_date' => '2027-03-25', 'check_out_date' => '2027-03-28'])->save();
        $this->bot()->onReservationChanged($stay->fresh());

        $this->assertSame('2027-03-18T12:00:00+00:00', $this->iso($card->fresh()->due_at));
    }

    // ------------------------------------------------------------------
    // Done
    // ------------------------------------------------------------------

    public function test_work_reported_done_in_the_chat_moves_the_card_to_done(): void
    {
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $thread = $this->thread($stay);

        $this->guestWrites($thread, 'The shower is leaking.');
        $this->guestWrites($thread, 'The wifi is not working at all.');
        $this->guestWrites($thread, 'Thanks, the plumber came and fixed the shower.');

        $cards = $this->botCards()->keyBy(fn (Task $card): string => $card->metadata['ops_bot']['category']);
        $this->assertSame(TaskStatus::Completed, $cards['plumbing']->status);
        $this->assertSame(TaskStatus::Pending, $cards['wifi']->status);

        $move = TaskChange::query()->where('task_id', $cards['plumbing']->getKey())->where('action', TaskChange::MOVED)->sole();
        $this->assertSame('reported_done', $move->rule);
        $this->assertSame(['column' => 'done', 'status' => 'completed'], $move->after);
    }

    public function test_an_older_it_works_read_again_leaves_a_problem_reported_after_it(): void
    {
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $thread = $this->thread($stay);

        // Read when it arrived, with nothing open to close.
        $works = $this->guestWrites($thread, 'It works now, thanks!');

        $this->travel(2)->hours();
        $this->guestWrites($thread, 'The shower is leaking.');

        // Read again later, as a sweep after a lost cache would.
        Cache::flush();
        $this->bot()->onGuestMessage($works->fresh());

        $card = $this->botCards()->sole();
        $this->assertSame(TaskStatus::Pending, $card->status);
        $this->assertSame(0, TaskChange::query()->where('task_id', $card->getKey())->where('action', TaskChange::MOVED)->count());
    }

    public function test_a_finished_clean_moves_the_cards_it_took_care_of_to_done(): void
    {
        $leaving = $this->stay($this->property, '2027-03-07', '2027-03-12', ['status' => 'checked_in']);
        $turnover = $this->turnoverFor($leaving);
        $arriving = $this->stay($this->property, '2027-03-12', '2027-03-16');
        $this->bot()->onReservationBooked($arriving);

        $this->guestWrites($this->thread($arriving), 'Could you please put a cot in the bedroom for our baby?');
        $cot = $this->botCards()->sole();
        $this->assertSame($turnover->getKey(), $cot->metadata['ops_bot']['turnover_id']);

        app(TaskService::class)->complete($turnover->fresh(), force: true);

        $cot->refresh();
        $this->assertSame(TaskStatus::Completed, $cot->status);
        $this->assertSame('turnover_done', TaskChange::query()->where('task_id', $cot->getKey())->where('action', TaskChange::MOVED)->sole()->rule);
    }

    // ------------------------------------------------------------------
    // The sweep: overdue and the day itself
    // ------------------------------------------------------------------

    public function test_an_overdue_card_is_labelled_once_and_a_persons_choice_is_kept(): void
    {
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $this->guestWrites($this->thread($stay), 'The wifi is not working at all.');
        $card = $this->botCards()->sole();

        $this->travelTo(now()->setTime(21, 0));
        $this->bot()->sweep();
        $this->bot()->sweep();

        $card->refresh();
        $this->assertContains(Labels::OVERDUE, $card->labelList());
        $label = TaskChange::query()->where('task_id', $card->getKey())->where('rule', 'overdue')->sole();
        $this->assertSame(['added' => ['overdue'], 'removed' => []], $label->meta);

        // A person takes the label off: it stays off.
        $admin = $this->createUser($this->organization);
        $this->actingAsUser($admin, $this->organization)
            ->patchJson('/api/v1/operations/cards/'.$card->getKey(), ['labels' => ['wifi']])
            ->assertOk();

        $this->bot()->sweep();
        $this->assertNotContains(Labels::OVERDUE, $card->fresh()->labelList());
    }

    public function test_the_overdue_label_comes_off_when_the_deadline_moves_on(): void
    {
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $this->guestWrites($this->thread($stay), 'The wifi is not working at all.');
        $card = $this->botCards()->sole();

        $this->travelTo(now()->setTime(21, 0));
        $this->bot()->sweep();

        $admin = $this->createUser($this->organization);
        $this->actingAsUser($admin, $this->organization)
            ->patchJson('/api/v1/operations/cards/'.$card->getKey(), ['due_at' => '2027-03-11T12:00:00Z'])
            ->assertOk();

        $this->bot()->sweep();

        $this->assertNotContains(Labels::OVERDUE, $card->fresh()->labelList());
    }

    public function test_checkout_day_labels_the_clean_and_takes_it_off_the_day_after(): void
    {
        $leaving = $this->stay($this->property, '2027-03-07', '2027-03-10', ['status' => 'checked_in']);
        $turnover = $this->turnoverFor($leaving);

        $this->bot()->sweep();
        $this->assertContains(Labels::CHECKOUT_TODAY, $turnover->fresh()->labelList());

        $this->travelTo(now()->addDay());
        $this->bot()->sweep();
        $this->assertNotContains(Labels::CHECKOUT_TODAY, $turnover->fresh()->labelList());
    }

    public function test_the_sweep_puts_a_bot_on_every_open_card_at_its_property(): void
    {
        $task = app(TaskService::class)->create(['kind' => 'maintenance', 'title' => 'Service the boiler', 'property' => $this->property]);

        $this->bot()->sweep();
        $this->bot()->sweep();

        $this->assertSame([$this->property->getKey()], TaskAgent::query()->where('task_id', $task->getKey())->pluck('property_id')->all());
        $this->assertSame('look_after', TaskChange::query()->where('task_id', $task->getKey())->sole()->rule);
    }

    // ------------------------------------------------------------------
    // Switched off
    // ------------------------------------------------------------------

    public function test_nothing_changes_when_the_bots_are_switched_off_for_the_account(): void
    {
        app(BotSettings::class)->set($this->organization, false);
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);

        $this->guestWrites($this->thread($stay), 'The shower is leaking.');
        $this->bot()->onReservationBooked($this->stay($this->property, '2027-03-15', '2027-03-18'));
        $this->bot()->sweep();

        $this->assertCount(0, $this->botCards());
        $this->assertSame(0, TaskChange::query()->count());
    }

    public function test_nothing_changes_for_a_property_whose_agent_is_off(): void
    {
        $this->switchAgent($this->property, false);
        $stay = $this->stay($this->property->fresh(), '2027-03-08', '2027-03-13', ['status' => 'checked_in']);

        $this->guestWrites($this->thread($stay), 'The shower is leaking.');
        $this->bot()->sweep();

        $this->assertCount(0, $this->botCards());
        $this->assertSame(0, TaskChange::query()->count());
    }

    public function test_a_guest_the_agent_was_paused_for_is_left_alone(): void
    {
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $thread = $this->thread($stay);
        $thread->forceFill(['agent_paused_at' => now()])->save();

        $this->guestWrites($thread, 'The shower is leaking.');

        $this->assertCount(0, $this->botCards());
    }

    // ------------------------------------------------------------------
    // Wiring and what is never done
    // ------------------------------------------------------------------

    public function test_a_guest_message_reaches_the_bots_through_the_inbox_event(): void
    {
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);

        app(ConversationService::class)->recordInbound(
            $this->thread($stay),
            ['body' => 'There is no hot water this morning.', 'sent_at' => now()],
            dispatchEvent: true,
            allowAutomaticReply: false,
        );

        $card = $this->botCards()->sole();
        $this->assertSame(['hot water', 'maintenance'], Labels::sorted($card->labelList()));
    }

    public function test_the_bots_send_nothing_to_anybody(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Event::fake([TaskCreated::class, TaskCompleted::class]);

        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $thread = $this->thread($stay);

        $this->guestWrites($thread, 'The shower is leaking.');
        $this->guestWrites($thread, 'Could we check out late on Saturday?');
        $this->guestWrites($thread, 'Thanks, the plumber came and fixed the shower.');
        $this->bot()->onReservationBooked($this->stay($this->property, '2027-03-15', '2027-03-18'));
        $this->travelTo(now()->addDays(2));
        $this->bot()->sweep();

        $this->assertGreaterThanOrEqual(3, $this->botCards()->count());
        // Only the guest's own three messages exist: nothing was written back.
        $this->assertSame(3, Message::query()->count());
        $this->assertSame(0, Message::query()->where('direction', '!=', Message::INBOUND)->count());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        // The bots' cards fire no events, so no automation or webhook acts on them.
        Event::assertNotDispatched(TaskCreated::class);
        Event::assertNotDispatched(TaskCompleted::class);
    }
}
