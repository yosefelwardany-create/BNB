<?php

declare(strict_types=1);

namespace App\Domain\Operations\Services;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Operations\CleanerPortal\MediaRules;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Exceptions\InvalidTaskTransitionException;
use App\Domain\Operations\Exceptions\UnitCannotBeMarkedReady;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskChecklistItem;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\PhotoChecks\PhotoCheckGate;
use App\Domain\Operations\PhotoChecks\PhotoCheckNotifications;
use App\Domain\Operations\Support\TaskPhotoStorage;
use App\Domain\Operations\Support\TurnoverStaff;
use App\Domain\Users\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * "Mark unit ready": a clean finished, with photographs to prove it.
 *
 * The clean is completed through {@see TaskService} like any other, so the
 * lifecycle and the checklist still decide whether it may be: a blocked or
 * cancelled clean is refused with the reason, and outstanding checklist items
 * are listed. Ticking items in the same request is allowed, because the sheet
 * shows them and asks.
 *
 * Idempotent. The task row is locked while it is checked and changed, and a
 * clean already marked ready answers with what was recorded rather than
 * storing the photographs again or telling anybody twice, which is what a
 * retried upload on a bad connection needs.
 *
 * Staff are told in Habitat, never the guest: nothing here sends a message
 * or calls a channel.
 */
final class UnitReadiness
{
    public const NOTIFICATION = 'task.unit_ready';

    /** Refused because a supervisor has not passed the photo check yet. */
    public const PHOTO_CHECK = 'photo_check';

    public function __construct(
        private readonly TaskService $tasks,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly TurnoverStaff $staff,
        private readonly PhotoCheckGate $photoChecks,
        private readonly PhotoCheckNotifications $photoCheckNotifications,
    ) {}

    /**
     * Why this clean cannot be marked ready, or null when it can (or already
     * was, which is not a refusal: asking again is answered with the record).
     *
     * @return array{reason: string, message: string}|null
     */
    public function refusal(Task $task): ?array
    {
        if (self::readyInfo($task) !== null) {
            return null;
        }

        if (! $task->kind->blocksArrival()) {
            return [
                'reason' => 'kind',
                'message' => 'Only cleaning, preparation and inspection work marks a unit ready.',
            ];
        }

        return match ($task->status) {
            TaskStatus::Completed => [
                'reason' => 'completed',
                'message' => 'This clean was already completed without photos, so it cannot be marked ready again. Nothing was changed.',
            ],
            TaskStatus::Cancelled => [
                'reason' => 'cancelled',
                'message' => 'This clean was cancelled'.(self::reason($task->cancellation_reason) ?? '.').' There is nothing to mark ready.',
            ],
            TaskStatus::Blocked => [
                'reason' => 'blocked',
                'message' => sprintf(
                    'This clean is blocked: %s. A coordinator has to unblock it before the unit can be marked ready.',
                    rtrim(trim((string) $task->blocked_reason), '.') ?: 'no reason was given',
                ),
            ],
            default => null,
        };
    }

    /**
     * What was recorded when the unit was marked ready, or null if it was not.
     *
     * @return array{at: string, by_id: string|null, by_name: string|null, photos: int, videos: int, note: string|null}|null
     */
    public static function readyInfo(Task $task): ?array
    {
        $ready = $task->metadata['ready'] ?? null;

        if (! is_array($ready) || ! isset($ready['at'])) {
            return null;
        }

        return [
            'at' => (string) $ready['at'],
            'by_id' => isset($ready['by_id']) ? (string) $ready['by_id'] : null,
            'by_name' => isset($ready['by_name']) ? (string) $ready['by_name'] : null,
            'photos' => (int) ($ready['photos'] ?? 0),
            'videos' => (int) ($ready['videos'] ?? 0),
            'note' => isset($ready['note']) && $ready['note'] !== '' ? (string) $ready['note'] : null,
        ];
    }

    /**
     * @param  list<UploadedFile>  $photos  At least one, or proof already on the task; the controller insists.
     * @param  list<string>  $ticked  Checklist items the cleaner ticked in the sheet.
     * @param  array<string, UploadedFile>  $itemPhotos  A photo for an item that needs its own.
     * @param  array{image?: int, video?: int}  $proofOnFile  Proof the cleaner uploaded during the clean (round 9).
     * @param  array<int, int>  $durations  A video's length in seconds, by its place in `$photos`.
     * @return array{task: Task, already_ready: bool}
     *
     * @throws UnitCannotBeMarkedReady
     */
    public function markReady(Task $task, User $by, array $photos, ?string $note = null, array $ticked = [], array $itemPhotos = [], array $proofOnFile = [], string $stage = 'after', array $durations = []): array
    {
        $note = $note === null || trim($note) === '' ? null : trim($note);

        /** @var list<array{0: string, 1: string}> $stored */
        $stored = [];

        try {
            $result = DB::transaction(function () use ($task, $by, $photos, $note, $ticked, $itemPhotos, $proofOnFile, $stage, $durations, &$stored): array {
                $locked = Task::query()->whereKey($task->getKey())->lockForUpdate()->firstOrFail();

                if (self::readyInfo($locked) !== null) {
                    return ['task' => $locked, 'already_ready' => true];
                }

                if (($refusal = $this->refusal($locked)) !== null) {
                    throw new UnitCannotBeMarkedReady($refusal['reason'], $refusal['message']);
                }

                $disk = TaskPhotoStorage::disk();
                $items = $locked->checklistItems()->get()->keyBy(fn (TaskChecklistItem $item): string => (string) $item->getKey());

                foreach (array_values(array_unique($ticked)) as $itemId) {
                    $item = $items->get((string) $itemId);

                    if ($item === null) {
                        throw new UnitCannotBeMarkedReady('checklist', 'A ticked checklist item belongs to another task. Reload the list and try again.');
                    }

                    if ($item->isDone()) {
                        continue;
                    }

                    if (isset($itemPhotos[$item->getKey()])) {
                        $stored[] = $this->keep($locked, $itemPhotos[$item->getKey()], $by, $disk, $item, $stage);
                    }

                    $this->tasks->completeChecklistItem($item, TaskChecklistItem::PASSED);
                }

                foreach (array_values($photos) as $index => $photo) {
                    $stored[] = $this->keep($locked, $photo, $by, $disk, null, $stage, $durations[$index] ?? null);
                }

                $blockers = $this->tasks->checklistBlockers($locked);

                if ($blockers !== []) {
                    throw new UnitCannotBeMarkedReady('checklist', 'Finish the checklist first: '.implode(' ', $blockers), $blockers);
                }

                if (($waiting = $this->photoChecks->blocker($locked)) !== null) {
                    throw new UnitCannotBeMarkedReady(self::PHOTO_CHECK, $waiting, [$waiting]);
                }

                if (in_array($locked->status, [TaskStatus::Pending, TaskStatus::Assigned, TaskStatus::Accepted], true)) {
                    $this->tasks->transitionTo($locked, TaskStatus::InProgress);
                }

                try {
                    $this->tasks->transitionTo($locked, TaskStatus::Completed);
                } catch (InvalidTaskTransitionException $exception) {
                    throw new UnitCannotBeMarkedReady(
                        $exception->blockers === [] ? 'status' : 'checklist',
                        $exception->getMessage(),
                        $exception->blockers,
                    );
                }

                $videos = count(array_filter($stored, static fn (array $kept): bool => $kept[2] === TaskPhoto::VIDEO)) + (int) ($proofOnFile['video'] ?? 0);
                $images = count($stored) + (int) ($proofOnFile['image'] ?? 0) + (int) ($proofOnFile['video'] ?? 0) - $videos;

                $locked->metadata = array_merge($locked->metadata ?? [], ['ready' => [
                    'at' => now()->toIso8601String(),
                    'by_id' => $by->getKey(),
                    'by_name' => $by->fullName(),
                    'photos' => $images,
                    'videos' => $videos,
                    'note' => $note,
                ]]);
                $locked->save();

                $this->audit->record(
                    action: 'task.unit_ready',
                    subject: $locked,
                    newValues: ['status' => TaskStatus::Completed->value, 'photos' => $images, 'videos' => $videos, 'note' => $note !== null],
                    description: sprintf('%s marked the unit ready with %s', $by->fullName(), self::proofWords($images, $videos)),
                );

                return ['task' => $locked, 'already_ready' => false];
            });
        } catch (Throwable $exception) {
            // Nothing was recorded, so nothing is kept: a retry starts clean.
            foreach ($stored as [$disk, $path]) {
                Storage::disk($disk)->delete($path);
            }

            if ($exception instanceof UnitCannotBeMarkedReady && $exception->reason === self::PHOTO_CHECK) {
                $this->askForPhotoCheck($task, $by);
            }

            throw $exception;
        }

        if (! $result['already_ready']) {
            $this->tellStaff($result['task'], $by);
        }

        return $result;
    }

    /**
     * The cleaner is done and only the photo check is left: tell the
     * supervisors, once per half hour however often the button is pressed.
     */
    private function askForPhotoCheck(Task $task, User $by): void
    {
        $asked = Cache::add('photo-check-wanted:'.$task->getKey(), true, now()->addMinutes(30));

        if ($asked) {
            $this->photoCheckNotifications->wanted($task->loadMissing(['property', 'unit']), $by);
        }
    }

    /**
     * The task as the sheet needs it back.
     *
     * @return array<string, mixed>
     */
    public function describe(Task $task): array
    {
        return [
            'id' => $task->getKey(),
            'reference' => $task->reference,
            'status' => $task->status->value,
            'status_label' => $task->status->label(),
            'status_colour' => $task->status->colour(),
            'completed_at' => $task->completed_at?->toIso8601String(),
            'ready' => self::readyInfo($task),
        ];
    }

    /**
     * Store one photograph or video against the task and return where it
     * went, so a failure later in the request can take it away again.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function keep(Task $task, UploadedFile $file, User $by, string $disk, ?TaskChecklistItem $item = null, string $stage = 'after', ?int $duration = null): array
    {
        $type = MediaRules::typeOf($file) === 'video' ? TaskPhoto::VIDEO : TaskPhoto::IMAGE;
        [$mime, $extension] = MediaRules::storedAs($file);

        $path = $file->storeAs(
            TaskPhotoStorage::directory((string) $task->organization_id, (string) $task->getKey()),
            TaskPhotoStorage::fileName($extension),
            ['disk' => $disk],
        );

        if (! is_string($path) || $path === '') {
            throw new UnitCannotBeMarkedReady('storage', 'A photo could not be saved, so nothing was changed. Try again.');
        }

        TaskPhoto::query()->create([
            'organization_id' => $task->organization_id,
            'task_id' => $task->getKey(),
            'checklist_item_id' => $item?->getKey(),
            'disk' => $disk,
            'path' => $path,
            'mime_type' => $mime ?? $file->getClientMimeType(),
            'size_bytes' => $file->getSize(),
            'caption' => $item === null ? 'Unit ready' : $item->label,
            'stage' => $stage,
            'uploaded_by_id' => $by->getKey(),
            'media_type' => $type,
            'duration_seconds' => $type === TaskPhoto::VIDEO && $duration !== null && $duration > 0 ? $duration : null,
        ]);

        return [$disk, $path, $type];
    }

    /** "2 photos", "1 video", "1 photo, 1 video". */
    public static function proofWords(int $photos, int $videos): string
    {
        $say = static fn (int $count, string $noun): string => sprintf('%d %s', $count, $count === 1 ? $noun : $noun.'s');

        return match (true) {
            $videos === 0 => $say($photos, 'photo'),
            $photos === 0 => $say($videos, 'video'),
            default => $say($photos, 'photo').', '.$say($videos, 'video'),
        };
    }

    /**
     * Tell the people running the day, in Habitat: whoever holds `tasks.view`
     * and may see this property, and the property's own manager where one is
     * named on it ({@see TurnoverStaff}). Not the person who just did it.
     */
    private function tellStaff(Task $task, User $by): void
    {
        $task->loadMissing(['property', 'unit', 'reservation']);
        $property = $task->property;

        if ($property === null) {
            return;
        }

        $organizationId = (string) $task->organization_id;
        $ready = self::readyInfo($task);
        $photos = (int) ($ready['photos'] ?? 0);
        $videos = (int) ($ready['videos'] ?? 0);

        $place = $task->unit?->name !== null && $task->unit->name !== ''
            ? sprintf('%s, %s', $property->displayName(), $task->unit->name)
            : $property->displayName();

        $day = $task->reservation?->check_out_date?->toDateString() ?? $property->localNow()->toDateString();

        foreach ($this->staff->toTell($task, $by) as $user) {
            $this->notifier->notify(
                recipient: $user,
                type: self::NOTIFICATION,
                title: sprintf('Unit ready: %s · by %s · %s', $place, $by->fullName(), self::proofWords($photos, $videos)),
                body: $ready['note'] ?? sprintf('%s is done, with %s on the task.', $task->reference, $videos > 0 ? 'proof' : 'photos'),
                subject: $task,
                url: sprintf('/turnovers?date=%s&task=%s', $day, $task->getKey()),
                icon: 'sparkles',
                data: [
                    'task_id' => $task->getKey(),
                    'property_id' => $property->getKey(),
                    'reservation_id' => $task->reservation_id,
                    'photos' => $photos,
                    'videos' => $videos,
                ],
                organizationId: $organizationId,
            );
        }
    }

    private static function reason(?string $reason): ?string
    {
        $reason = rtrim(trim((string) $reason), '.');

        return $reason === '' ? null : ': '.$reason.'.';
    }
}
