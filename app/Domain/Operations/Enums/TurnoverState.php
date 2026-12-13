<?php

declare(strict_types=1);

namespace App\Domain\Operations\Enums;

use App\Domain\Operations\Models\Task;

/**
 * Where a turnover stands, in the words a host and a cleaner use.
 *
 *   Unassigned → Scheduled → Accepted → In progress → Ready
 *                       └──── Issue flagged ────┘        └→ Needs re-clean
 *
 * Derived, never stored: the task's own status is the record, and the two
 * flags (an issue on open work, a re-clean asked of finished work) sit beside
 * it. One function decides the state so the host's schedule, the cleaner's
 * portal and every filter agree.
 *
 * Precedence: cancelled, then needs re-clean, then an issue on open work
 * (a blocked clean counts as one), then the status itself.
 */
enum TurnoverState: string
{
    case Unassigned = 'unassigned';
    case Scheduled = 'scheduled';
    case Accepted = 'accepted';
    case InProgress = 'in_progress';
    case Ready = 'ready';
    case IssueFlagged = 'issue_flagged';
    case NeedsReclean = 'needs_reclean';
    case Cancelled = 'cancelled';

    public static function of(Task $task): self
    {
        $status = $task->status;

        if ($status === TaskStatus::Cancelled) {
            return self::Cancelled;
        }

        if ($task->needs_reclean_at !== null) {
            return self::NeedsReclean;
        }

        if ($status->isOpen() && ($task->issue_flagged_at !== null || $status === TaskStatus::Blocked)) {
            return self::IssueFlagged;
        }

        return match ($status) {
            TaskStatus::Pending => $task->isAssigned() ? self::Scheduled : self::Unassigned,
            TaskStatus::Assigned => self::Scheduled,
            TaskStatus::Accepted => self::Accepted,
            TaskStatus::InProgress => self::InProgress,
            TaskStatus::Completed => self::Ready,
            // Handled above; listed so the match stays exhaustive.
            TaskStatus::Blocked => self::IssueFlagged,
            TaskStatus::Cancelled => self::Cancelled,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Unassigned => 'Unassigned',
            self::Scheduled => 'Scheduled',
            self::Accepted => 'Accepted',
            self::InProgress => 'In progress',
            self::Ready => 'Ready',
            self::IssueFlagged => 'Issue flagged',
            self::NeedsReclean => 'Needs re-clean',
            self::Cancelled => 'Cancelled',
        };
    }

    /** The chip colour, the same as the client's (components/Chip). */
    public function colour(): string
    {
        return match ($this) {
            self::Unassigned => 'orange',
            self::Scheduled => 'sky',
            self::Accepted => 'indigo',
            self::InProgress => 'amber',
            self::Ready => 'emerald',
            self::IssueFlagged, self::NeedsReclean => 'rose',
            self::Cancelled => 'zinc',
        };
    }

    /**
     * The task statuses a filter on this state starts from. The flags still
     * have to be checked on each row; this narrows the query.
     *
     * @return list<string>
     */
    public function statuses(): array
    {
        return match ($this) {
            self::Unassigned, self::Scheduled => [TaskStatus::Pending->value, TaskStatus::Assigned->value],
            self::Accepted => [TaskStatus::Accepted->value],
            self::InProgress => [TaskStatus::InProgress->value],
            self::Ready, self::NeedsReclean => [TaskStatus::Completed->value],
            self::IssueFlagged => [
                TaskStatus::Pending->value, TaskStatus::Assigned->value, TaskStatus::Accepted->value,
                TaskStatus::InProgress->value, TaskStatus::Blocked->value,
            ],
            self::Cancelled => [TaskStatus::Cancelled->value],
        };
    }
}
