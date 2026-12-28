<?php

declare(strict_types=1);

namespace App\Domain\Operations\PhotoChecks;

use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\PhotoStandard;
use App\Domain\Operations\Models\Task;

/**
 * Whether a clean still needs its photo check.
 *
 * Every way of finishing a task asks {@see TaskService::completionBlockers()},
 * which asks here, so there is no side door: not the cleaner's portal, not
 * the board, not a card on a phone. An apartment without an active standard
 * is not affected at all.
 */
final class PhotoCheckGate
{
    /** What still stands in the way, in a sentence, or null when nothing does. */
    public function blocker(Task $task): ?string
    {
        if ($task->kind !== TaskKind::Cleaning) {
            return null;
        }

        $standard = PhotoStandard::forPlace((string) $task->property_id, $task->unit_id);

        if ($standard === null || ! $standard->is_active || ! $standard->readyAngles()->exists()) {
            return null;
        }

        $status = PhotoCheck::query()
            ->where('task_id', $task->getKey())
            ->where('kind', PhotoCheck::CLEANING)
            ->value('status');

        return match (true) {
            in_array($status, PhotoCheck::CLEARS_A_CLEAN, true) => null,
            $status === PhotoCheck::NEEDS_FIX => 'The photo check found things to put right. Fix them, then a supervisor photographs them again.',
            $status === PhotoCheck::NEEDS_REVIEW => 'A manager has to look at the photo check.',
            default => 'A supervisor has to pass the photo check first.',
        };
    }
}
