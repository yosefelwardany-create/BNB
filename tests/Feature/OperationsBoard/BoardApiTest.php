<?php

declare(strict_types=1);

namespace Tests\Feature\OperationsBoard;

use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Events\TaskCompleted;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskChange;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Feature\OperationsBoard\Concerns\BuildsOperationsBoard;
use Tests\TestCase;

/**
 * The Operations board over HTTP: its columns and filters, a person's edits
 * (recorded like the bots'), the history, undo and its refusals, removing and
 * restoring, who may do what, and the switch for the bots.
 */
class BoardApiTest extends TestCase
{
    use BuildsOperationsBoard;
    use RefreshDatabase;

    private Property $loft;

    private User $admin;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBoard();
        $this->loft = $this->agentProperty('Alfama Loft', 'Atlas');
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN], ['first_name' => 'Ana', 'last_name' => 'Silva']);
        $this->manager = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER], ['first_name' => 'Rui', 'last_name' => 'Costa']);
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
    // The board
    // ------------------------------------------------------------------

    public function test_the_board_shows_four_columns_of_cards_with_their_bots(): void
    {
        $leak = $this->leakCard();
        $tasks = app(TaskService::class);

        $gate = $tasks->create(['kind' => 'maintenance', 'title' => 'Fix the gate', 'property' => $this->property, 'due_at' => '2027-03-11 10:00:00']);
        $tasks->create(['kind' => 'custom', 'title' => 'Order spare keys', 'property' => $this->property]);
        $tasks->transitionTo($tasks->create(['kind' => 'maintenance', 'title' => 'Paint the door', 'property' => $this->property]), TaskStatus::InProgress);
        $tasks->transitionTo($tasks->create(['kind' => 'maintenance', 'title' => 'New fridge', 'property' => $this->loft]), TaskStatus::Blocked, 'Waiting for the owner');
        $done = $tasks->complete($tasks->create(['kind' => 'cleaning', 'title' => 'Window clean', 'property' => $this->property]), force: true);
        $old = $tasks->complete($tasks->create(['kind' => 'cleaning', 'title' => 'Old clean', 'property' => $this->property]), force: true);
        $old->forceFill(['completed_at' => now()->subDays(40)])->save();
        $tasks->transitionTo($tasks->create(['kind' => 'custom', 'title' => 'Called off', 'property' => $this->property]), TaskStatus::Cancelled, 'Not needed');
        $tasks->create(['kind' => 'cleaning', 'title' => 'Weekly template', 'property' => $this->property, 'is_recurring_template' => true]);

        $data = $this->board()->assertOk()->json('data');

        $this->assertSame(['todo', 'in_progress', 'blocked', 'done'], array_column($data['columns'], 'key'));
        $this->assertSame(['To do', 'In progress', 'Blocked', 'Done'], array_column($data['columns'], 'label'));
        $columns = collect($data['columns'])->keyBy('key');

        // Soonest deadline first, none last.
        $this->assertSame([$leak->getKey(), $gate->getKey()], array_slice(array_column($columns['todo']['cards'], 'id'), 0, 2));
        $this->assertSame('Order spare keys', $columns['todo']['cards'][2]['title']);
        $this->assertSame(3, $columns['todo']['count']);
        $this->assertFalse($columns['todo']['truncated']);
        $this->assertSame(['Paint the door'], array_column($columns['in_progress']['cards'], 'title'));
        $this->assertSame(['New fridge'], array_column($columns['blocked']['cards'], 'title'));
        // Done keeps a month; cancelled cards and templates are not cards.
        $this->assertSame([$done->getKey()], array_column($columns['done']['cards'], 'id'));

        $card = $columns['todo']['cards'][0];
        $this->assertSame('todo', $card['column']);
        $this->assertSame('pending', $card['status']);
        $this->assertSame(['maintenance', 'plumbing'], $card['labels']);
        $this->assertTrue($card['managed_by_agents']);
        $this->assertCount(1, $card['responsible_agents']);
        $this->assertSame($this->property->getKey(), $card['responsible_agents'][0]['id']);
        $this->assertSame('Nova', $card['responsible_agents'][0]['name']);
        $this->assertSame('Nova', $card['responsible_agents'][0]['display_name']);
        $this->assertSame('Rua Nova Flat', $card['responsible_agents'][0]['property_name']);
        $this->assertSame('N', $card['responsible_agents'][0]['initials']);
        $this->assertTrue($card['responsible_agents'][0]['enabled']);
        $this->assertSame('message', $card['source']['type']);
        $this->assertSame('/inbox?conversation='.$leak->metadata['ops_bot']['conversation_id'], $card['source']['url']);
        $this->assertSame($leak->metadata['ops_bot']['conversation_id'], $card['conversation']['id']);
        $this->assertStringStartsWith('/reservations?search=', $card['reservation']['url']);
        $this->assertSame('Sam Rivers', $card['reservation']['guest_name']);
        $this->assertSame('agent', $card['last_change']['actor']['type']);
        $this->assertSame('Nova', $card['last_change']['actor']['agent']['name']);
        $this->assertNull($card['removed_at']);

        $this->assertFalse(collect($columns['todo']['cards'])->firstWhere('title', 'Fix the gate')['managed_by_agents']);
        $this->assertSame(['maintenance', 'plumbing'], $data['labels']);
        $this->assertSame(['Nova'], array_column($data['agents'], 'name'));
        $this->assertTrue($data['bots_enabled']);
        $this->assertSame(0, $data['removed_count']);
    }

    public function test_a_bot_with_no_name_is_called_after_its_property_where_it_talks(): void
    {
        $quiet = $this->agentProperty('Graca Studio', null);
        $stay = $this->stay($quiet, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $this->guestWrites($this->thread($stay), 'The shower is leaking.');

        $agent = collect($this->board()->assertOk()->json('data.agents'))->firstWhere('property_id', $quiet->getKey());

        // The Agents screen's name, and the one its chat and history use.
        $this->assertSame('Unnamed agent', $agent['name']);
        $this->assertSame('Graca Studio agent', $agent['display_name']);
    }

    public function test_the_board_filters_by_property_label_bot_and_words(): void
    {
        $leak = $this->leakCard();
        $garden = $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/operations/cards', ['title' => 'Trim the garden hedge', 'property_id' => $this->loft->getKey(), 'labels' => ['Garden']])
            ->assertCreated()
            ->json('data.id');

        $this->assertSame([$garden], $this->cardIds(['property_id' => $this->loft->getKey()]));
        $this->assertSame([$leak->getKey()], $this->cardIds(['label' => 'Plumbing']));
        $this->assertSame([$garden], $this->cardIds(['agent_id' => $this->loft->getKey()]));
        $this->assertSame([$garden], $this->cardIds(['q' => 'hedge']));
        $this->assertSame([], $this->cardIds(['q' => '100%_']));
    }

    // ------------------------------------------------------------------
    // A person's cards and edits
    // ------------------------------------------------------------------

    public function test_a_person_adds_a_card_and_its_bot_takes_it_on(): void
    {
        $response = $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/operations/cards', [
                'title' => 'Replace the shower head',
                'property_id' => $this->property->getKey(),
                'labels' => ['Plumbing', ' plumbing ', 'Needs  parts'],
                'due_at' => '2027-03-12T10:00:00Z',
                'column' => 'in_progress',
                'priority' => 'high',
            ])
            ->assertCreated();

        $response->assertJsonPath('data.column', 'in_progress')
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.labels', ['plumbing', 'needs parts'])
            ->assertJsonPath('data.priority', 'high')
            ->assertJsonPath('data.responsible_agents.0.name', 'Nova');

        $history = $this->history($response->json('data.id'))->json('data');
        $this->assertSame(['updated', 'created'], array_column($history, 'action'));
        $this->assertSame('user', $history[1]['actor']['type']);
        $this->assertSame('Rui Costa', $history[1]['actor']['name']);
        $this->assertNull($history[1]['rule']);
        $this->assertSame('agent', $history[0]['actor']['type']);
        $this->assertSame('look_after', $history[0]['rule']);

        // Which property, when there is more than one, must be said.
        $this->postJson('/api/v1/operations/cards', ['title' => 'Somewhere'])
            ->assertUnprocessable()->assertJsonValidationErrors('property_id');
        $this->postJson('/api/v1/operations/cards', ['title' => 'Finished', 'property_id' => $this->property->getKey(), 'column' => 'done'])
            ->assertUnprocessable()->assertJsonValidationErrors('column');
    }

    public function test_with_one_property_a_card_needs_no_property(): void
    {
        $other = $this->createOrganization();
        $flat = $this->agentProperty('Only Flat', 'Solo', organization: $other);
        $owner = $this->createUser($other);

        $this->actingAsUser($owner, $other)
            ->postJson('/api/v1/operations/cards', ['title' => 'Check the smoke alarm'])
            ->assertCreated()
            ->assertJsonPath('data.property_id', $flat->getKey())
            ->assertJsonPath('data.column', 'todo');
    }

    public function test_a_persons_edits_are_recorded_and_moves_follow_the_task_lifecycle(): void
    {
        $card = $this->leakCard();
        $this->actingAsUser($this->manager, $this->organization);

        $this->patchJson($this->url($card), [
            'title' => 'Shower leak in the bathroom',
            'priority' => 'urgent',
            'labels' => ['plumbing', 'maintenance', 'Bathroom'],
            'due_at' => '2027-03-11T09:00:00Z',
        ])->assertOk()
            ->assertJsonPath('data.title', 'Shower leak in the bathroom')
            ->assertJsonPath('data.priority', 'urgent')
            ->assertJsonPath('data.labels', ['plumbing', 'maintenance', 'bathroom'])
            ->assertJsonPath('data.due_at', '2027-03-11T09:00:00+00:00')
            ->assertJsonPath('data.last_change.actor.type', 'user');

        $changes = TaskChange::query()->where('task_id', $card->getKey())->where('actor_type', 'user')->orderBy('created_at')->orderBy('id')->get();
        $this->assertSame(['updated', 'labels_changed', 'deadline_changed'], $changes->pluck('action')->all());
        $this->assertSame(['title' => $card->title, 'priority' => 'high'], $changes[0]->before);
        $this->assertSame('Added label bathroom', $changes[1]->summary);
        $this->assertSame(['due_at' => '2027-03-10T20:00:00+00:00'], $changes[2]->before);

        $this->patchJson($this->url($card), ['column' => 'in_progress'])->assertOk()
            ->assertJsonPath('data.status', 'in_progress');
        $this->assertNotNull($card->fresh()->started_at);

        // Finishing it is the same as the complete button: the rest of
        // Habitat hears about it.
        Event::fake([TaskCompleted::class]);
        $this->patchJson($this->url($card), ['column' => 'done'])->assertOk()
            ->assertJsonPath('data.column', 'done')
            ->assertJsonPath('data.status', 'completed');
        Event::assertDispatched(TaskCompleted::class, fn (TaskCompleted $event): bool => $event->task->is($card));

        $this->patchJson($this->url($card), ['column' => 'todo'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'A finished card stays in Done. Add a new card for more work.');
    }

    public function test_moves_the_lifecycle_does_not_allow_are_refused(): void
    {
        $tasks = app(TaskService::class);
        $this->actingAsUser($this->manager, $this->organization);

        $started = $tasks->transitionTo($tasks->create(['kind' => 'maintenance', 'title' => 'Started', 'property' => $this->property]), TaskStatus::InProgress);
        $this->patchJson($this->url($started), ['column' => 'todo'])->assertUnprocessable();

        $checklist = $tasks->create(['kind' => 'cleaning', 'title' => 'Clean', 'property' => $this->property, 'checklist_items' => [['label' => 'Strip the beds']]]);
        $this->patchJson($this->url($checklist), ['column' => 'done'])
            ->assertUnprocessable()
            ->assertJsonPath('blockers', ['"Strip the beds" has not been completed.']);
        $this->assertSame(TaskStatus::Pending, $checklist->fresh()->status);

        // To do and Blocked go both ways.
        $waiting = $tasks->create(['kind' => 'maintenance', 'title' => 'Waiting', 'property' => $this->property]);
        $this->patchJson($this->url($waiting), ['column' => 'blocked', 'reason' => 'Part on order'])->assertOk()
            ->assertJsonPath('data.status', 'blocked')
            ->assertJsonPath('data.blocked_reason', 'Part on order');
        $this->patchJson($this->url($waiting), ['column' => 'todo'])->assertOk()
            ->assertJsonPath('data.status', 'pending');

        // A refused move changes nothing else in the same request.
        $this->patchJson($this->url($started), ['title' => 'Renamed', 'column' => 'todo'])->assertUnprocessable();
        $this->assertSame('Started', $started->fresh()->title);
    }

    // ------------------------------------------------------------------
    // History and undo
    // ------------------------------------------------------------------

    public function test_the_history_is_newest_first_with_reasons_sources_and_undo(): void
    {
        $card = $this->leakCard();
        $this->actingAsUser($this->manager, $this->organization)
            ->patchJson($this->url($card), ['due_at' => '2027-03-11T09:00:00Z'])->assertOk();

        $history = $this->history($card->getKey())->assertOk()->json('data');

        $this->assertSame(['deadline_changed', 'created'], array_column($history, 'action'));
        $this->assertTrue($history[0]['can_undo']);
        $this->assertSame('Rui Costa', $history[0]['actor']['name']);
        $this->assertSame('agent', $history[1]['actor']['type']);
        $this->assertSame('Nova', $history[1]['actor']['agent']['name']);
        $this->assertSame('problem_report', $history[1]['rule']);
        $this->assertStringContainsString('reported a plumbing problem', $history[1]['reason']);
        $this->assertSame('message', $history[1]['source']['type']);
        $this->assertStringStartsWith('/inbox?conversation=', $history[1]['source']['url']);
        $this->assertTrue($history[1]['can_undo']);
        $this->assertNull($history[1]['undone_at']);

        // Somebody who may only look sees the same history, and no undo.
        $reader = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $readOnly = $this->actingAsUser($reader, $this->organization)->getJson($this->url($card).'/history')->assertOk()->json('data');
        $this->assertSame([false, false], array_column($readOnly, 'can_undo'));
    }

    public function test_undoing_a_bots_card_takes_it_off_and_an_undo_is_never_undone(): void
    {
        $card = $this->leakCard();
        $created = $this->change($card, TaskChange::CREATED);
        $this->actingAsUser($this->manager, $this->organization);

        $this->undo($created)->assertOk()->assertJsonPath('data.removed_by.type', 'user');
        $this->assertNull(Task::query()->find($card->getKey()));
        $this->assertNotNull($created->fresh()->undone_at);

        $undone = $this->change($card, TaskChange::UNDONE);
        $this->assertSame($created->getKey(), $undone->undoes_change_id);
        $this->assertSame('Undid: '.$created->summary, $undone->summary);

        $this->undo($created)->assertStatus(409)->assertJsonPath('message', 'This change was undone already.');
        $this->undo($undone)->assertStatus(409)->assertJsonPath('message', 'An undo cannot itself be undone. Make the change again instead.');

        $this->getJson('/api/v1/operations/removed')->assertOk()->assertJsonPath('data.0.id', $card->getKey());
    }

    public function test_undoing_a_move_puts_the_card_back(): void
    {
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $thread = $this->thread($stay);
        $this->guestWrites($thread, 'The shower is leaking.');
        $this->guestWrites($thread, 'Thanks, the plumber came and fixed the shower.');
        $card = $this->botCards()->sole();
        $this->assertSame(TaskStatus::Completed, $card->status);

        $this->actingAsUser($this->manager, $this->organization);
        $this->undo($this->change($card, TaskChange::MOVED))->assertOk()
            ->assertJsonPath('data.column', 'todo')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.completed_at', null);

        // Read again, the guest's words do not move it back: a person decided.
        $this->bot()->onGuestMessage($this->guestWrites($thread, 'Thanks, the plumber came and fixed the shower.', read: false));
        $this->assertSame(TaskStatus::Pending, $card->fresh()->status);
    }

    public function test_undoing_a_label_change_takes_back_those_labels_only(): void
    {
        $card = $this->overdueCard();
        $this->actingAsUser($this->manager, $this->organization)
            ->patchJson($this->url($card), ['labels' => [...$card->fresh()->labelList(), 'bathroom']])->assertOk();

        $this->undo($this->change($card, TaskChange::LABELS_CHANGED, 'agent'))->assertOk();
        $this->assertSame(['bathroom', 'maintenance', 'plumbing'], $this->sortedLabels($card));

        // Taken back by a person: the sweep leaves it off.
        $this->bot()->sweep();
        $this->assertSame(['bathroom', 'maintenance', 'plumbing'], $this->sortedLabels($card));
    }

    public function test_a_label_change_since_blocks_its_undo(): void
    {
        $card = $this->overdueCard();
        $this->actingAsUser($this->manager, $this->organization)
            ->patchJson($this->url($card), ['labels' => ['plumbing']])->assertOk();

        $this->undo($this->change($card, TaskChange::LABELS_CHANGED, 'agent'))
            ->assertStatus(409)
            ->assertJsonPath('message', 'Those labels have changed since.');
    }

    public function test_undoing_a_deadline_change_puts_the_old_deadline_back_unless_it_moved_since(): void
    {
        $stay = $this->stay($this->property, '2027-03-15', '2027-03-18');
        $this->guestWrites($this->thread($stay), 'Could we check in early, around 11am?');
        $card = $this->botCards()->sole();
        $stay->forceFill(['check_in_date' => '2027-03-20', 'check_out_date' => '2027-03-23'])->save();
        $this->bot()->onReservationChanged($stay->fresh());
        $moved = $this->change($card, TaskChange::DEADLINE_CHANGED);

        $this->actingAsUser($this->manager, $this->organization);
        $this->undo($moved)->assertOk()->assertJsonPath('data.due_at', '2027-03-14T18:00:00+00:00');

        // The same again, then a person moves the deadline: the bot's change
        // can no longer be taken back on its own.
        $this->patchJson($this->url($card), ['due_at' => '2027-03-19T18:00:00Z'])->assertOk();
        $this->patchJson($this->url($card), ['due_at' => '2027-03-19T12:00:00Z'])->assertOk();
        $personal = TaskChange::query()->where('task_id', $card->getKey())->where('actor_type', 'user')
            ->where('action', TaskChange::DEADLINE_CHANGED)->orderBy('created_at')->orderBy('id')->first();
        $this->undo($personal)->assertStatus(409)->assertJsonPath('message', 'The deadline has changed since.');
    }

    public function test_undoing_an_edit_restores_the_fields_and_a_bot_taken_off_stays_off(): void
    {
        $card = $this->leakCard();
        $this->actingAsUser($this->manager, $this->organization)
            ->patchJson($this->url($card), ['title' => 'Renamed', 'priority' => 'low'])->assertOk();

        $this->undo($this->change($card, TaskChange::UPDATED, 'user'))->assertOk()
            ->assertJsonPath('data.title', $card->title)
            ->assertJsonPath('data.priority', 'high');

        // A bot that took on a person's card, taken off it again.
        $task = app(TaskService::class)->create(['kind' => 'custom', 'title' => 'Buy bulbs', 'property' => $this->property]);
        $this->bot()->sweep();
        $this->undo($this->change($task, TaskChange::UPDATED, 'agent'))->assertOk()
            ->assertJsonPath('data.responsible_agents', []);
        $this->bot()->sweep();
        $this->assertSame([], $this->cards()->agentIds($task));
    }

    public function test_a_change_on_a_removed_card_waits_for_the_card_to_be_restored(): void
    {
        $card = $this->leakCard();
        $this->actingAsUser($this->manager, $this->organization)
            ->patchJson($this->url($card), ['priority' => 'low'])->assertOk();
        $this->deleteJson($this->url($card))->assertOk();

        $this->undo($this->change($card, TaskChange::UPDATED, 'user'))
            ->assertStatus(409)
            ->assertJsonPath('message', 'This card has been removed. Restore it first.');

        // Undoing the removal is restoring; undoing the restore removes again.
        $this->undo($this->change($card, TaskChange::REMOVED))->assertOk()->assertJsonPath('data.removed_at', null);
        $this->postJson($this->url($card).'/restore')->assertStatus(409);
        $this->deleteJson($this->url($card))->assertOk();
        $this->postJson($this->url($card).'/restore')->assertOk();
        $this->undo($this->change($card, TaskChange::RESTORED))->assertOk()->assertJsonPath('data.removed_by.name', 'Rui Costa');
        $this->assertNull(Task::query()->find($card->getKey()));
    }

    // ------------------------------------------------------------------
    // Removing and restoring
    // ------------------------------------------------------------------

    public function test_a_removed_card_leaves_every_list_until_it_is_restored(): void
    {
        $card = $this->leakCard();
        $this->actingAsUser($this->manager, $this->organization);

        $this->deleteJson($this->url($card), ['reason' => 'Duplicate of the call I logged'])->assertOk()
            ->assertJsonPath('data.removed_by', ['type' => 'user', 'name' => 'Rui Costa']);
        $this->assertSame('Duplicate of the call I logged', $this->change($card, TaskChange::REMOVED)->reason);

        $this->assertNotContains($card->getKey(), $this->cardIds());
        $this->board()->assertJsonPath('data.removed_count', 1);
        $this->getJson('/api/v1/operations/removed')->assertOk()->assertJsonPath('data.0.id', $card->getKey());
        $this->deleteJson($this->url($card))->assertStatus(409);
        $this->patchJson($this->url($card), ['title' => 'Nope'])->assertNotFound();
        $this->getJson($this->url($card).'/history')->assertOk();

        // The tasks API does not show it either.
        $this->assertNotContains($card->getKey(), array_column($this->getJson('/api/v1/tasks')->assertOk()->json('data'), 'id'));
        $this->getJson('/api/v1/tasks/'.$card->getKey())->assertNotFound();

        $this->postJson($this->url($card).'/restore')->assertOk()->assertJsonPath('data.removed_at', null);
        $this->assertContains($card->getKey(), $this->cardIds());
        $this->getJson('/api/v1/tasks/'.$card->getKey())->assertOk();
    }

    // ------------------------------------------------------------------
    // Who may do what
    // ------------------------------------------------------------------

    public function test_another_accounts_cards_cannot_be_reached(): void
    {
        $card = $this->leakCard();
        $change = $this->change($card, TaskChange::CREATED);

        $other = $this->createOrganization();
        $stranger = $this->createUser($other);
        $this->actingAsUser($stranger, $other);

        $this->getJson($this->url($card).'/history')->assertNotFound();
        $this->patchJson($this->url($card), ['title' => 'Mine now'])->assertNotFound();
        $this->deleteJson($this->url($card))->assertNotFound();
        $this->undo($change)->assertNotFound();
        $this->assertSame([], $this->cardIds());
        $this->assertSame('Plumbing', substr($card->fresh()->title, 0, 8));
    }

    public function test_somebody_who_may_only_look_cannot_change_the_board(): void
    {
        $card = $this->leakCard();
        $reader = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $this->actingAsUser($reader, $this->organization);

        $this->board()->assertOk();
        $this->patchJson($this->url($card), ['title' => 'No'])->assertForbidden();
        $this->postJson('/api/v1/operations/cards', ['title' => 'No', 'property_id' => $this->property->getKey()])->assertForbidden();
        $this->deleteJson($this->url($card))->assertForbidden();
        $this->undo($this->change($card, TaskChange::CREATED))->assertForbidden();
        $this->putJson('/api/v1/operations/settings', ['bots_enabled' => false])->assertForbidden();
        $this->getJson('/api/v1/operations/settings')->assertOk()->assertJsonPath('data.can_manage', false);
    }

    public function test_a_cleaner_sees_and_moves_only_their_own_cards(): void
    {
        $cleaner = $this->createUser($this->organization, [RoleRegistry::CLEANER]);
        $tasks = app(TaskService::class);
        $mine = $tasks->create(['kind' => 'cleaning', 'title' => 'Clean after Sam', 'property' => $this->property, 'assigned_to_id' => $cleaner->getKey()]);
        $theirs = $tasks->create(['kind' => 'cleaning', 'title' => 'Somebody else', 'property' => $this->property]);
        $this->leakCard();

        $this->actingAsUser($cleaner, $this->organization);
        $data = $this->board()->assertOk()->json('data');
        $cards = collect($data['columns'])->flatMap(fn (array $column): array => $column['cards']);
        $this->assertSame([$mine->getKey()], $cards->pluck('id')->all());
        $this->assertNull($cards[0]['reservation']);
        $this->assertNull($cards[0]['conversation']);
        $this->assertSame(0, $data['removed_count']);

        $this->patchJson($this->url($mine), ['column' => 'in_progress'])->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->patchJson($this->url($mine), ['labels' => ['mine']])->assertForbidden();
        $this->patchJson($this->url($theirs), ['column' => 'in_progress'])->assertForbidden();
        $this->deleteJson($this->url($mine))->assertForbidden();
        $this->getJson('/api/v1/operations/removed')->assertForbidden();
        $this->putJson('/api/v1/operations/settings', ['bots_enabled' => false])->assertForbidden();
    }

    public function test_the_bots_are_switched_off_and_on_by_somebody_who_runs_the_operation(): void
    {
        $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/settings')->assertOk()
            ->assertJsonPath('data', ['bots_enabled' => true, 'can_manage' => true]);

        $this->putJson('/api/v1/operations/settings', ['bots_enabled' => false])->assertOk()
            ->assertJsonPath('data.bots_enabled', false);
        $this->board()->assertJsonPath('data.bots_enabled', false);

        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $this->guestWrites($this->thread($stay), 'The shower is leaking.');
        $this->assertCount(0, $this->botCards());

        $this->putJson('/api/v1/operations/settings', ['bots_enabled' => true])->assertOk()->assertJsonPath('data.bots_enabled', true);

        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $this->actingAsUser($agent, $this->organization)
            ->putJson('/api/v1/operations/settings', ['bots_enabled' => false])->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** A guest staying at the flat reports a leak; the bot makes a card. */
    private function leakCard(): Task
    {
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $this->guestWrites($this->thread($stay), 'The shower is leaking.');

        return $this->botCards()->sole();
    }

    /** The leak card, past its deadline and labelled overdue by the sweep. */
    private function overdueCard(): Task
    {
        $card = $this->leakCard();
        $this->travelTo(now()->setTime(21, 0));
        $this->bot()->sweep();
        $this->assertContains('overdue', $card->fresh()->labelList());

        return $card;
    }

    private function board(array $filters = []): TestResponse
    {
        if (! $this->isAuthenticated('sanctum')) {
            $this->actingAsUser($this->admin, $this->organization);
        }

        return $this->getJson('/api/v1/operations/board'.($filters === [] ? '' : '?'.http_build_query($filters)));
    }

    /** @return list<string> */
    private function cardIds(array $filters = []): array
    {
        return collect($this->board($filters)->assertOk()->json('data.columns'))
            ->flatMap(fn (array $column): array => array_column($column['cards'], 'id'))
            ->values()
            ->all();
    }

    private function history(string $taskId): TestResponse
    {
        return $this->getJson('/api/v1/operations/cards/'.$taskId.'/history');
    }

    private function url(Task $task): string
    {
        return '/api/v1/operations/cards/'.$task->getKey();
    }

    private function undo(TaskChange $change): TestResponse
    {
        return $this->postJson('/api/v1/operations/changes/'.$change->getKey().'/undo');
    }

    private function change(Task $task, string $action, ?string $actor = null): TaskChange
    {
        return TaskChange::query()
            ->where('task_id', $task->getKey())
            ->where('action', $action)
            ->when($actor !== null, fn ($query) => $query->where('actor_type', $actor))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->firstOrFail();
    }

    /** @return list<string> */
    private function sortedLabels(Task $task): array
    {
        $labels = $task->fresh()->labelList();
        sort($labels);

        return $labels;
    }
}
