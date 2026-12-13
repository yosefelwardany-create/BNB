<?php

declare(strict_types=1);

namespace App\Domain\Operations\CleanerPortal;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskChecklistItem;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Models\TurnoverReport;
use App\Domain\Operations\Models\TurnoverSupplyFlag;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Operations\Support\TaskPhotoStorage;
use App\Domain\Users\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * What a cleaner does to their turnover from the portal.
 *
 * Every status change goes through {@see TaskService}, so the lifecycle's
 * rules hold here as everywhere. Each action is safe to repeat: a second tap
 * on Accept or Start, a retried upload or report, a supply flagged twice,
 * all answer with what is already recorded and tell nobody twice. The task
 * row is locked while it is checked and changed.
 *
 * Refusals are thrown as HTTP errors with words a cleaner can act on.
 */
final class CleanerWork
{
    public function __construct(
        private readonly TaskService $tasks,
        private readonly TurnoverAlerts $alerts,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{task: Task, already: bool} */
    public function accept(Task $task, User $by): array
    {
        $result = DB::transaction(function () use ($task): array {
            $locked = $this->lock($task);

            if (in_array($locked->status, [TaskStatus::Accepted, TaskStatus::InProgress, TaskStatus::Completed], true)) {
                return ['task' => $locked, 'already' => true];
            }

            $this->refuseIfClosed($locked);

            if ($locked->status === TaskStatus::Pending) {
                $this->tasks->transitionTo($locked, TaskStatus::Assigned);
            }

            $this->tasks->transitionTo($locked, TaskStatus::Accepted);

            return ['task' => $locked, 'already' => false];
        });

        if (! $result['already']) {
            $this->alerts->accepted($result['task'], $by);
        }

        return $result;
    }

    /** @return array{task: Task, already: bool} */
    public function start(Task $task, User $by): array
    {
        $result = DB::transaction(function () use ($task): array {
            $locked = $this->lock($task);

            if (in_array($locked->status, [TaskStatus::InProgress, TaskStatus::Completed], true)) {
                return ['task' => $locked, 'already' => true];
            }

            $this->refuseIfClosed($locked);

            // Starts the timer: started_at is set once, on the first start.
            $this->tasks->transitionTo($locked, TaskStatus::InProgress);

            return ['task' => $locked, 'already' => false];
        });

        if (! $result['already']) {
            $this->alerts->started($result['task'], $by);
        }

        return $result;
    }

    /**
     * Tick, fail or untick one checklist item, as it is tapped.
     */
    public function checklist(Task $task, TaskChecklistItem $item, string $status, ?string $note, ?string $severity): TaskChecklistItem
    {
        abort_unless($item->task_id === $task->getKey(), 404);

        if ($task->status !== TaskStatus::InProgress) {
            $this->refuseIfClosed($task, finished: 'This clean is finished: its checklist can no longer change.');
            abort(409, 'Tap Start before ticking the checklist: it starts the timer.');
        }

        if ($status === TaskChecklistItem::PASSED && $item->proofRequired() !== null && ! $item->canComplete()) {
            abort(response()->json([
                'message' => sprintf('Add %s to "%s" before ticking it.', $item->proofWords(), $item->label),
                'reason' => 'proof',
                'item_id' => $item->getKey(),
            ], 422));
        }

        $item = $this->tasks->completeChecklistItem($item, $status, $note, $status === TaskChecklistItem::FAILED ? $severity : null);

        if ($status === TaskChecklistItem::PENDING) {
            $item->forceFill(['completed_by_id' => null, 'completed_at' => null])->save();
        }

        return $item;
    }

    /**
     * Keep one photo or video on the turnover, or on one of its checklist
     * items, optionally in place of one the cleaner took before.
     *
     * @return array{media: TaskPhoto, created: bool}
     */
    public function addMedia(
        Task $task,
        User $by,
        UploadedFile $file,
        string $stage,
        ?TaskChecklistItem $item = null,
        ?int $duration = null,
        ?UploadedFile $poster = null,
        ?string $caption = null,
        ?string $replaces = null,
        ?string $clientKey = null,
    ): array {
        $this->refuseIfFinished($task);

        if ($clientKey !== null && ($known = TaskPhoto::query()->where('task_id', $task->getKey())->where('client_key', $clientKey)->first()) !== null) {
            return ['media' => $known, 'created' => false];
        }

        $old = null;

        if ($replaces !== null) {
            $old = TaskPhoto::query()->where('task_id', $task->getKey())->whereKey($replaces)->first();
            abort_if($old === null, 404, 'The photo or video to replace is not on this turnover.');
            abort_unless($old->uploaded_by_id === $by->getKey(), 403, 'Only whoever took a photo or video can replace it.');
        }

        $media = $this->store($task, $by, $file, $stage, $item, $duration, $poster, $caption, $clientKey);

        if ($old !== null) {
            $this->forget($old);
        }

        return ['media' => $media, 'created' => true];
    }

    public function removeMedia(Task $task, User $by, TaskPhoto $media): void
    {
        abort_unless($media->task_id === $task->getKey(), 404);
        abort_unless($media->uploaded_by_id === $by->getKey(), 403, 'Only whoever took a photo or video can remove it.');
        $this->refuseIfFinished($task);

        $item = $media->checklistItem;

        if ($item !== null && $item->status === TaskChecklistItem::PASSED && $item->proofRequired() !== null) {
            $others = $item->photos()->whereKeyNot($media->getKey())->get();
            $stillMet = match ($item->proofRequired()) {
                TaskChecklistItem::PROOF_PHOTO => $others->contains(fn (TaskPhoto $photo): bool => ! $photo->isVideo()),
                TaskChecklistItem::PROOF_VIDEO => $others->contains(fn (TaskPhoto $photo): bool => $photo->isVideo()),
                default => $others->isNotEmpty(),
            };

            abort_unless($stillMet, 409, sprintf('This is the proof for "%s", which is ticked. Replace it, or untick the item first.', $item->label));
        }

        $this->forget($media);
    }

    /**
     * Flag a supply as running low. A second tap on the same item while the
     * first flag is open is the same flag (its note updated), and tells
     * nobody again.
     *
     * @return array{flag: TurnoverSupplyFlag, already: bool}
     */
    public function flagSupply(Task $task, User $by, string $item, ?string $note, ?UploadedFile $photo): array
    {
        $this->refuseIfCancelled($task);
        $note = self::clean($note);

        $result = DB::transaction(function () use ($task, $by, $item, $note): array {
            $this->lock($task);

            $flag = TurnoverSupplyFlag::query()
                ->where('task_id', $task->getKey())
                ->where('item', $item)
                ->whereNull('resolved_at')
                ->first();

            if ($flag !== null) {
                if ($note !== null) {
                    $flag->forceFill(['note' => $note])->save();
                }

                return ['flag' => $flag, 'already' => true];
            }

            $flag = TurnoverSupplyFlag::query()->create([
                'organization_id' => $task->organization_id,
                'task_id' => $task->getKey(),
                'property_id' => $task->property_id,
                'item' => $item,
                'note' => $note,
                'flagged_by_id' => $by->getKey(),
            ]);

            return ['flag' => $flag, 'already' => false];
        });

        if ($photo !== null) {
            $media = $this->store($task, $by, $photo, 'supplies', caption: $result['flag']->label());
            $media->forceFill(['supply_flag_id' => $result['flag']->getKey()])->save();
        }

        if (! $result['already']) {
            $this->alerts->suppliesLow($task, $by, $result['flag']);
        }

        return $result;
    }

    /** A mistaken tap, withdrawn by whoever made it. */
    public function withdrawSupply(Task $task, User $by, TurnoverSupplyFlag $flag): TurnoverSupplyFlag
    {
        abort_unless($flag->task_id === $task->getKey(), 404);
        abort_unless($flag->flagged_by_id === $by->getKey(), 403, 'Only whoever flagged a supply can take the flag back.');

        if ($flag->isOpen()) {
            $flag->forceFill(['resolved_at' => now(), 'resolved_by_id' => $by->getKey()])->save();
        }

        return $flag;
    }

    /**
     * Report an issue, damage or something left behind, with its media. An
     * issue or damage flags the turnover (the cleaner keeps working); a
     * retried report with the same key is the same report.
     *
     * @param  list<UploadedFile>  $media
     * @param  array<int, int>  $durations
     * @return array{report: TurnoverReport, already: bool}
     */
    public function report(Task $task, User $by, string $kind, ?string $severity, string $summary, ?string $details, ?string $clientKey, array $media, array $durations): array
    {
        $this->refuseIfCancelled($task);

        if ($clientKey !== null && ($known = TurnoverReport::query()->where('task_id', $task->getKey())->where('client_key', $clientKey)->first()) !== null) {
            return ['report' => $known, 'already' => true];
        }

        $stored = [];

        try {
            $report = DB::transaction(function () use ($task, $by, $kind, $severity, $summary, $details, $clientKey, $media, $durations, &$stored): TurnoverReport {
                $locked = $this->lock($task);

                $report = TurnoverReport::query()->create([
                    'organization_id' => $locked->organization_id,
                    'task_id' => $locked->getKey(),
                    'property_id' => $locked->property_id,
                    'kind' => $kind,
                    'severity' => $kind === TurnoverReport::LEFT_BEHIND ? null : ($severity ?? 'moderate'),
                    'summary' => trim($summary),
                    'details' => self::clean($details),
                    'client_key' => $clientKey,
                    'reported_by_id' => $by->getKey(),
                ]);

                foreach (array_values($media) as $index => $file) {
                    $photo = $this->store($locked, $by, $file, $kind, duration: $durations[$index] ?? null, caption: $report->summary);
                    $photo->forceFill(['turnover_report_id' => $report->getKey()])->save();
                    $stored[] = $photo;
                }

                if ($report->flagsTheTurnover()) {
                    $locked->forceFill([
                        'issue_flagged_at' => $locked->issue_flagged_at ?? now(),
                        'issue_summary' => mb_substr($report->summary, 0, 280),
                    ])->save();
                }

                $this->audit->record(
                    action: 'task.turnover_reported',
                    subject: $locked,
                    newValues: ['kind' => $kind, 'severity' => $report->severity, 'media' => count($media)],
                    description: sprintf('%s reported %s', $by->fullName(), strtolower(TurnoverReport::kindLabel($kind))),
                );

                return $report;
            });
        } catch (Throwable $exception) {
            foreach ($stored as $photo) {
                Storage::disk($photo->disk)->delete(array_filter([$photo->path, $photo->poster_path]));
            }

            throw $exception;
        }

        $this->alerts->reported($task, $by, $report, count($media));

        return ['report' => $report, 'already' => false];
    }

    // ------------------------------------------------------------------

    private function store(
        Task $task,
        User $by,
        UploadedFile $file,
        string $stage,
        ?TaskChecklistItem $item = null,
        ?int $duration = null,
        ?UploadedFile $poster = null,
        ?string $caption = null,
        ?string $clientKey = null,
    ): TaskPhoto {
        $type = MediaRules::typeOf($file) === 'video' ? TaskPhoto::VIDEO : TaskPhoto::IMAGE;
        $disk = TaskPhotoStorage::disk();
        $directory = TaskPhotoStorage::directory((string) $task->organization_id, (string) $task->getKey());
        [$mime, $extension] = MediaRules::storedAs($file);

        $path = $file->storeAs($directory, TaskPhotoStorage::fileName($extension), ['disk' => $disk]);
        abort_unless(is_string($path) && $path !== '', 503, 'The file could not be saved. Try again.');

        $posterPath = null;

        if ($type === TaskPhoto::VIDEO && $poster !== null) {
            $stored = $poster->storeAs($directory, TaskPhotoStorage::fileName('jpg'), ['disk' => $disk]);
            $posterPath = is_string($stored) && $stored !== '' ? $stored : null;
        }

        try {
            return TaskPhoto::query()->create([
                'organization_id' => $task->organization_id,
                'task_id' => $task->getKey(),
                'checklist_item_id' => $item?->getKey(),
                'disk' => $disk,
                'path' => $path,
                'mime_type' => $mime ?? $file->getClientMimeType(),
                'size_bytes' => $file->getSize(),
                'caption' => $caption ?? $item?->label,
                'stage' => $stage,
                'uploaded_by_id' => $by->getKey(),
                'media_type' => $type,
                'duration_seconds' => $type === TaskPhoto::VIDEO && $duration !== null && $duration > 0 ? $duration : null,
                'poster_path' => $posterPath,
                'client_key' => $clientKey,
            ]);
        } catch (Throwable $exception) {
            Storage::disk($disk)->delete(array_filter([$path, $posterPath]));

            throw $exception;
        }
    }

    private function forget(TaskPhoto $media): void
    {
        Storage::disk($media->disk)->delete(array_filter([$media->path, $media->poster_path]));
        $media->delete();
    }

    private function lock(Task $task): Task
    {
        return Task::query()->whereKey($task->getKey())->lockForUpdate()->firstOrFail();
    }

    /** Cancelled, or on hold: say so in a cleaner's words. */
    private function refuseIfClosed(Task $task, ?string $finished = null): void
    {
        $this->refuseIfCancelled($task);

        if ($task->status === TaskStatus::Blocked) {
            $reason = rtrim(trim((string) $task->blocked_reason), '.');
            abort(409, sprintf('This clean is on hold: %s. Your coordinator has to release it first.', $reason === '' ? 'no reason was given' : $reason));
        }

        if ($task->status === TaskStatus::Completed) {
            abort(409, $finished ?? 'This clean is already finished.');
        }
    }

    private function refuseIfCancelled(Task $task): void
    {
        abort_if($task->status === TaskStatus::Cancelled, 409, 'This clean was cancelled. There is nothing to do.');
    }

    private function refuseIfFinished(Task $task): void
    {
        $this->refuseIfCancelled($task);
        abort_if($task->status === TaskStatus::Completed, 409, 'This clean is finished: its photos and videos are part of its record.');
    }

    private static function clean(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }
}
