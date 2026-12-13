<?php

declare(strict_types=1);

namespace App\Domain\Operations\Listeners;

use App\Domain\Notifications\Services\Notifier;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Events\TaskAssigned;
use App\Domain\Operations\Events\TaskCreated;
use App\Domain\Operations\Models\Task;
use App\Domain\Users\Enums\MembershipStatus;
use App\Domain\Users\Models\Membership;

/**
 * A cleaner hears in Habitat when a turnover becomes theirs, and when one
 * stops being theirs.
 *
 * One listener for every way it happens: the scheduler creating a turnover
 * already assigned, a host's "assign unassigned turnovers", a cleaner being
 * switched off and their work handed on, and the plain `tasks/{task}/assign`
 * a host's 1-click reassign uses.
 *
 * What it says is the property, the day and the time in the property's own
 * zone, and the task's reference: never the guest, the booking or a price.
 * Nobody is told about their own action, and nobody switched off is told
 * anything.
 */
class NotifyAssignedCleaner
{
    public const ASSIGNED = 'task.assigned';

    public const MOVED = 'task.unassigned';

    public function __construct(private readonly Notifier $notifier) {}

    public function handleCreated(TaskCreated $event): void
    {
        $task = $event->task;

        // A re-clean is announced by its own notice, which says why it is
        // needed; telling the cleaner "new turnover" as well is noise.
        if ($task->reclean_of_id !== null) {
            return;
        }

        if ($this->isTurnover($task) && $task->assigned_to_id !== null) {
            $this->tellAssigned($task, (string) $task->assigned_to_id);
        }
    }

    public function handleAssigned(TaskAssigned $event): void
    {
        $task = $event->task;

        if (! $this->isTurnover($task)) {
            return;
        }

        $now = $task->assigned_to_id === null ? null : (string) $task->assigned_to_id;
        $before = $event->previousAssigneeId;

        if ($now === $before) {
            return;
        }

        if ($now !== null) {
            $this->tellAssigned($task, $now);
        }

        if ($before !== null) {
            $this->tellMoved($task, $before);
        }
    }

    private function tellAssigned(Task $task, string $userId): void
    {
        if (! $this->shouldTell($task, $userId)) {
            return;
        }

        $this->notifier->notify(
            recipient: $userId,
            type: self::ASSIGNED,
            title: sprintf('New turnover: %s · %s', $this->place($task), $this->when($task)),
            body: sprintf('%s %s. Times are %s time.', $task->kind->label(), $task->reference, $task->property?->timezone ?? 'local'),
            subject: $task,
            url: sprintf('/turnovers?task=%s', $task->getKey()),
            icon: 'sparkles',
            data: ['task_id' => $task->getKey(), 'property_id' => $task->property_id],
            organizationId: (string) $task->organization_id,
        );
    }

    private function tellMoved(Task $task, string $userId): void
    {
        if (! $this->shouldTell($task, $userId)) {
            return;
        }

        $this->notifier->notify(
            recipient: $userId,
            type: self::MOVED,
            title: sprintf('Turnover moved: %s · %s', $this->place($task), $this->when($task)),
            body: sprintf('%s is no longer yours: it was given to someone else.', $task->reference),
            subject: $task,
            url: '/turnovers',
            icon: 'sparkles',
            data: ['task_id' => $task->getKey(), 'property_id' => $task->property_id],
            organizationId: (string) $task->organization_id,
        );
    }

    private function isTurnover(Task $task): bool
    {
        return $task->kind === TaskKind::Cleaning && ! $task->is_recurring_template;
    }

    /** Never yourself, and never somebody who can no longer sign in here. */
    private function shouldTell(Task $task, string $userId): bool
    {
        if ($userId === (string) auth()->id()) {
            return false;
        }

        return Membership::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $task->organization_id)
            ->where('user_id', $userId)
            ->where('status', MembershipStatus::Active->value)
            ->exists();
    }

    private function place(Task $task): string
    {
        $task->loadMissing(['property', 'unit']);
        $property = $task->property?->displayName() ?? 'A property';

        return $task->unit?->name !== null && $task->unit->name !== ''
            ? sprintf('%s, %s', $property, $task->unit->name)
            : $property;
    }

    private function when(Task $task): string
    {
        $start = $task->scheduled_start ?? $task->due_at;

        if ($start === null) {
            return 'no time set';
        }

        $zone = $task->property?->timezone;
        $local = $zone !== null && in_array($zone, timezone_identifiers_list(), true) ? $start->setTimezone($zone) : $start;

        return $local->format('D j M, H:i');
    }
}
