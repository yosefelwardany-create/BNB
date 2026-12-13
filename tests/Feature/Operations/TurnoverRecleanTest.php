<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Domain\Notifications\Models\Notification;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\ChecklistTemplate;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Operations\Concerns\BuildsTurnovers;
use Tests\TestCase;

/**
 * "Needs re-clean" and "Clear issue": a host sending finished work back, and
 * a host dealing with what a cleaner flagged.
 *
 * A finished clean is never reopened: the re-clean is new work that points at
 * it. Asking twice gives the one re-clean that exists.
 */
class TurnoverRecleanTest extends TestCase
{
    use BuildsTurnovers;
    use RefreshDatabase;

    private Organization $organization;

    private User $manager;

    private User $rita;

    private User $omar;

    private Property $property;

    private Task $clean;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00:00', 'UTC'));

        $this->organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'Europe/Lisbon']);
        $this->manager = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER], ['first_name' => 'Ana', 'last_name' => 'Ferreira']);
        $this->rita = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Rita', 'last_name' => 'Moss']);
        $this->omar = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Omar', 'last_name' => 'Haddad']);

        $this->property = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Alfama Loft']);

        ChecklistTemplate::query()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Alfama turnover',
            'kind' => TaskKind::Cleaning->value,
            'property_id' => $this->property->getKey(),
            'items' => [
                ['section' => 'Kitchen', 'label' => 'Wipe the hob', 'proof' => 'none', 'requires_photo' => false],
                ['section' => 'Bathroom', 'label' => 'Photo of the shower', 'proof' => 'photo', 'requires_photo' => true],
            ],
        ]);

        // Left this morning; the next guest arrives at 16:00 today.
        $this->clean = $this->turnoverFor($this->stay($this->property, '2026-12-08', '2026-12-12'));
        $this->stay($this->property, '2026-12-12', '2026-12-15', ['check_in_time' => '16:00']);
        app(TaskService::class)->assign($this->clean, $this->rita->getKey());
        $this->clean->forceFill(['status' => TaskStatus::Completed, 'started_at' => now()->subHours(2), 'completed_at' => now()->subHour()])->save();
    }

    public function test_sending_a_ready_clean_back_makes_one_reclean_for_the_same_cleaner(): void
    {
        $response = $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/operations/turnovers/'.$this->clean->getKey().'/reclean', ['reason' => 'Hair in the shower drain'])
            ->assertCreated();

        $again = Task::query()->findOrFail($response->json('data.reclean.id'));

        $this->assertSame($this->clean->getKey(), $again->reclean_of_id);
        $this->assertSame(TaskKind::Cleaning, $again->kind);
        $this->assertSame($this->property->getKey(), $again->property_id);
        $this->assertSame($this->clean->reservation_id, $again->reservation_id);
        $this->assertSame($this->clean->unit_id, $again->unit_id);
        $this->assertSame($this->rita->getKey(), $again->assigned_to_id);
        $this->assertSame(TaskStatus::Assigned, $again->status);
        $this->assertTrue($again->scheduled_start->equalTo(now()));
        // Due at the next check-in.
        $this->assertTrue($again->due_at->equalTo($this->property->localDateTime('2026-12-12', '16:00')));
        $this->assertSame(['Wipe the hob', 'Photo of the shower'], $again->checklistItems()->pluck('label')->all());
        $this->assertSame('photo', $again->checklistItems()->get()[1]->proof);
        $this->assertStringContainsString('Hair in the shower drain', (string) $again->description);
        $this->assertStringContainsString('Hair in the shower drain', (string) $again->comments()->first()?->body);

        // The finished clean keeps its record and is marked.
        $original = $this->clean->fresh();
        $this->assertSame(TaskStatus::Completed, $original->status);
        $this->assertNotNull($original->needs_reclean_at);
        $this->assertSame('needs_reclean', $response->json('data.state'));

        $told = Notification::query()->where('user_id', $this->rita->getKey())->where('type', 'task.reclean')->get();
        $this->assertCount(1, $told);
        $this->assertStringContainsString('Alfama Loft', $told[0]->title);
        $this->assertStringContainsString($again->getKey(), (string) $told[0]->url);

        $this->assertDatabaseHas('audit_logs', ['action' => 'task.reclean_requested', 'auditable_id' => $this->clean->getKey()]);
    }

    public function test_the_cleaner_hears_about_a_reclean_once(): void
    {
        Notification::query()->delete();

        $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/operations/turnovers/'.$this->clean->getKey().'/reclean', ['reason' => 'Hair in the shower'])
            ->assertCreated();

        // The re-clean notice says why; a second "New turnover" notice for
        // the same job would only be noise.
        $types = Notification::query()->where('user_id', $this->rita->getKey())->pluck('type')->all();
        $this->assertSame(['task.reclean'], $types);
    }

    public function test_asking_twice_returns_the_reclean_that_exists(): void
    {
        $this->actingAsUser($this->manager, $this->organization);

        $first = $this->postJson('/api/v1/operations/turnovers/'.$this->clean->getKey().'/reclean')->assertCreated()->json('data.reclean.id');
        $second = $this->postJson('/api/v1/operations/turnovers/'.$this->clean->getKey().'/reclean', ['assigned_to_id' => $this->omar->getKey()])
            ->assertOk()
            ->assertJsonPath('created', false)
            ->json('data.reclean.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, Task::query()->where('reclean_of_id', $this->clean->getKey())->count());
        $this->assertSame(1, Notification::query()->where('type', 'task.reclean')->count());
    }

    public function test_another_cleaner_can_be_given_the_reclean(): void
    {
        $id = $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/operations/turnovers/'.$this->clean->getKey().'/reclean', ['assigned_to_id' => $this->omar->getKey(), 'reason' => 'Rita is off today'])
            ->assertCreated()
            ->json('data.reclean.id');

        $this->assertSame($this->omar->getKey(), Task::query()->findOrFail($id)->assigned_to_id);
        $this->assertSame(1, Notification::query()->where('user_id', $this->omar->getKey())->where('type', 'task.reclean')->count());
        $this->assertSame(0, Notification::query()->where('user_id', $this->rita->getKey())->where('type', 'task.reclean')->count());
    }

    public function test_only_a_ready_clean_can_be_sent_back(): void
    {
        $open = $this->turnoverFor($this->stay($this->property, '2026-12-15', '2026-12-18'));

        $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/operations/turnovers/'.$open->getKey().'/reclean')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Only a turnover that is Ready can be sent back for a re-clean. This one is Unassigned.');

        $this->assertSame(0, Task::query()->where('reclean_of_id', $open->getKey())->count());
        $this->assertNull($open->fresh()->needs_reclean_at);
    }

    public function test_a_cleaner_and_a_member_without_the_property_are_refused(): void
    {
        $this->actingAsUser($this->rita, $this->organization)
            ->postJson('/api/v1/operations/turnovers/'.$this->clean->getKey().'/reclean')
            ->assertForbidden();

        $other = $this->propertyIn($this->organization, 'Europe/Lisbon');
        $limited = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER]);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($other->getKey());

        $this->actingAsUser($limited, $this->organization)
            ->postJson('/api/v1/operations/turnovers/'.$this->clean->getKey().'/reclean')
            ->assertForbidden();

        $this->assertSame(0, Task::query()->where('reclean_of_id', $this->clean->getKey())->count());
    }

    public function test_clearing_an_issue_keeps_a_record_of_it(): void
    {
        $open = $this->turnoverFor($this->stay($this->property, '2026-12-15', '2026-12-18'));
        app(TaskService::class)->assign($open, $this->rita->getKey());
        $open->forceFill(['issue_flagged_at' => now()->subMinutes(20), 'issue_summary' => 'No towels left in the cupboard'])->save();

        $response = $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/operations/turnovers/'.$open->getKey().'/clear-issue', ['note' => 'Towels delivered'])
            ->assertOk();

        $this->assertSame('scheduled', $response->json('data.state'));

        $open->refresh();
        $this->assertNull($open->issue_flagged_at);
        $this->assertNull($open->issue_summary);
        $this->assertSame('No towels left in the cupboard', $open->metadata['resolved_issues'][0]['summary']);
        $this->assertSame('Ana Ferreira', $open->metadata['resolved_issues'][0]['by_name']);

        $comment = $open->comments()->first();
        $this->assertStringContainsString('No towels left in the cupboard', $comment->body);
        $this->assertStringContainsString('Towels delivered', $comment->body);
        $this->assertDatabaseHas('audit_logs', ['action' => 'task.issue_cleared', 'auditable_id' => $open->getKey()]);

        // Nothing left to clear.
        $this->postJson('/api/v1/operations/turnovers/'.$open->getKey().'/clear-issue')->assertUnprocessable();
    }

    public function test_clearing_a_blocked_clean_puts_it_back_where_it_was(): void
    {
        $open = $this->turnoverFor($this->stay($this->property, '2026-12-15', '2026-12-18'));
        $tasks = app(TaskService::class);
        $tasks->assign($open, $this->rita->getKey());
        $tasks->transitionTo($open, TaskStatus::InProgress);
        $tasks->transitionTo($open, TaskStatus::Blocked, 'The key is not in the lockbox');

        $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/operations/turnovers/'.$open->getKey().'/clear-issue')
            ->assertOk()
            ->assertJsonPath('data.state', 'in_progress');

        $this->assertSame(TaskStatus::InProgress, $open->fresh()->status);
    }

    public function test_a_cleaner_cannot_clear_an_issue(): void
    {
        $this->clean->forceFill(['status' => TaskStatus::InProgress, 'issue_flagged_at' => now(), 'issue_summary' => 'Leak'])->save();

        $this->actingAsUser($this->rita, $this->organization)
            ->postJson('/api/v1/operations/turnovers/'.$this->clean->getKey().'/clear-issue')
            ->assertForbidden();

        $this->assertNotNull($this->clean->fresh()->issue_flagged_at);
    }
}
