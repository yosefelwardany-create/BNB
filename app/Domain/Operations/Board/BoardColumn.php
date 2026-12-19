<?php

declare(strict_types=1);

namespace App\Domain\Operations\Board;

use App\Domain\Operations\Enums\TaskStatus;

/**
 * The four columns of the Operations board, read from a task's status.
 *
 * The status stays the truth: a column is only a way of looking at it, so a
 * card moved on the board is a task moved through its own lifecycle, with
 * everything that comes with that (the completion checks, the audit trail).
 * A cancelled task is on no column.
 */
enum BoardColumn: string
{
    case Todo = 'todo';
    case InProgress = 'in_progress';
    case Blocked = 'blocked';
    case Done = 'done';

    public static function of(TaskStatus $status): ?self
    {
        return match ($status) {
            TaskStatus::Pending, TaskStatus::Assigned, TaskStatus::Accepted => self::Todo,
            TaskStatus::InProgress => self::InProgress,
            TaskStatus::Blocked => self::Blocked,
            TaskStatus::Completed => self::Done,
            TaskStatus::Cancelled => null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Todo => 'To do',
            self::InProgress => 'In progress',
            self::Blocked => 'Blocked',
            self::Done => 'Done',
        };
    }

    /**
     * The statuses shown in this column.
     *
     * @return list<string>
     */
    public function statuses(): array
    {
        return match ($this) {
            self::Todo => [TaskStatus::Pending->value, TaskStatus::Assigned->value, TaskStatus::Accepted->value],
            self::InProgress => [TaskStatus::InProgress->value],
            self::Blocked => [TaskStatus::Blocked->value],
            self::Done => [TaskStatus::Completed->value],
        };
    }
}
