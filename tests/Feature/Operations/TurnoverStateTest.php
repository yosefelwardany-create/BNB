<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Enums\TurnoverState;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskChecklistItem;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Operations\Concerns\BuildsTurnovers;
use Tests\TestCase;

/**
 * One rule for where a turnover stands, so the host's schedule, the cleaner's
 * portal and every filter say the same thing.
 */
class TurnoverStateTest extends TestCase
{
    use BuildsTurnovers;
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private User $cleaner;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-14 12:00:00', 'UTC'));

        $this->organization = $this->createOrganization();
        $this->cleaner = $this->createUser($this->organization, [RoleRegistry::CLEANER]);
        $this->property = $this->propertyIn($this->organization, 'America/Toronto', ['name' => 'Grey Room']);
        $this->task = $this->turnoverFor($this->stay($this->property, '2026-12-10', '2026-12-14'));
    }

    public function test_status_maps_to_the_words_hosts_use(): void
    {
        $this->assertSame(TurnoverState::Unassigned, TurnoverState::of($this->task));

        $cases = [
            [TaskStatus::Assigned, TurnoverState::Scheduled],
            [TaskStatus::Accepted, TurnoverState::Accepted],
            [TaskStatus::InProgress, TurnoverState::InProgress],
            [TaskStatus::Completed, TurnoverState::Ready],
            [TaskStatus::Blocked, TurnoverState::IssueFlagged],
            [TaskStatus::Cancelled, TurnoverState::Cancelled],
        ];

        foreach ($cases as [$status, $state]) {
            $this->task->status = $status;
            $this->task->assigned_to_id = $this->cleaner->getKey();

            $this->assertSame($state, TurnoverState::of($this->task), $status->value);
        }
    }

    public function test_pending_work_with_a_crew_is_scheduled_not_unassigned(): void
    {
        $this->task->assigned_to_id = $this->cleaner->getKey();

        $this->assertSame(TaskStatus::Pending, $this->task->status);
        $this->assertSame(TurnoverState::Scheduled, TurnoverState::of($this->task));
    }

    public function test_an_issue_on_open_work_wins_over_its_status(): void
    {
        $this->task->status = TaskStatus::InProgress;
        $this->task->issue_flagged_at = now()->toImmutable();

        $this->assertSame(TurnoverState::IssueFlagged, TurnoverState::of($this->task));

        // Once the clean is done, the issue is history, not the state.
        $this->task->status = TaskStatus::Completed;
        $this->assertSame(TurnoverState::Ready, TurnoverState::of($this->task));
    }

    public function test_a_re_clean_request_wins_over_ready_and_cancelled_wins_over_all(): void
    {
        $this->task->status = TaskStatus::Completed;
        $this->task->needs_reclean_at = now()->toImmutable();

        $this->assertSame(TurnoverState::NeedsReclean, TurnoverState::of($this->task));

        $this->task->status = TaskStatus::Cancelled;
        $this->assertSame(TurnoverState::Cancelled, TurnoverState::of($this->task));
    }

    public function test_every_state_names_the_statuses_a_filter_starts_from(): void
    {
        foreach (TurnoverState::cases() as $state) {
            $this->assertNotSame([], $state->statuses(), $state->value);
            $this->assertNotSame('', $state->label());
        }
    }

    public function test_the_new_columns_default_to_what_existing_rows_already_are(): void
    {
        $fresh = $this->task->fresh();

        $this->assertNull($fresh->issue_flagged_at);
        $this->assertNull($fresh->needs_reclean_at);
        $this->assertNull($fresh->reclean_of_id);

        $photo = TaskPhoto::query()->create([
            'organization_id' => $this->organization->getKey(),
            'task_id' => $this->task->getKey(),
            'path' => 'tasks/x.jpg',
        ]);

        $this->assertSame(TaskPhoto::IMAGE, $photo->fresh()->media_type);
        $this->assertFalse($photo->fresh()->isVideo());

        $item = TaskChecklistItem::query()->create([
            'organization_id' => $this->organization->getKey(),
            'task_id' => $this->task->getKey(),
            'label' => 'Photograph the made bed',
            'requires_photo' => true,
        ]);

        // An item that asked for a photo before still does.
        $this->assertSame(TaskChecklistItem::PROOF_PHOTO, $item->fresh()->proofRequired());

        $item->update(['proof' => TaskChecklistItem::PROOF_VIDEO]);
        $this->assertSame(TaskChecklistItem::PROOF_VIDEO, $item->fresh()->proofRequired());
    }
}
