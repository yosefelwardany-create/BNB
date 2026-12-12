<?php

declare(strict_types=1);

namespace App\Domain\Operations\Services;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Exceptions\InvalidTaskTransitionException;
use App\Domain\Operations\Exceptions\UnitCannotBeMarkedReady;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskChecklistItem;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Support\TaskPhotoStorage;
use App\Domain\Properties\Models\PropertyHelper;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Http\UploadedFile;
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

    public function __construct(
        private readonly TaskService $tasks,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly AccessControl $access,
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
     * @return array{at: string, by_id: string|null, by_name: string|null, photos: int, note: string|null}|null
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
            'note' => isset($ready['note']) && $ready['note'] !== '' ? (string) $ready['note'] : null,
        ];
    }

    /**
     * @param  list<UploadedFile>  $photos  At least one; the controller insists.
     * @param  list<string>  $ticked  Checklist items the cleaner ticked in the sheet.
     * @param  array<string, UploadedFile>  $itemPhotos  A photo for an item that needs its own.
     * @return array{task: Task, already_ready: bool}
     *
     * @throws UnitCannotBeMarkedReady
     */
    public function markReady(Task $task, User $by, array $photos, ?string $note = null, array $ticked = [], array $itemPhotos = []): array
    {
        $note = $note === null || trim($note) === '' ? null : trim($note);

        /** @var list<array{0: string, 1: string}> $stored */
        $stored = [];

        try {
            $result = DB::transaction(function () use ($task, $by, $photos, $note, $ticked, $itemPhotos, &$stored): array {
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
                        $stored[] = $this->keep($locked, $itemPhotos[$item->getKey()], $by, $disk, $item);
                    }

                    $this->tasks->completeChecklistItem($item, TaskChecklistItem::PASSED);
                }

                foreach ($photos as $photo) {
                    $stored[] = $this->keep($locked, $photo, $by, $disk);
                }

                $blockers = $this->tasks->completionBlockers($locked);

                if ($blockers !== []) {
                    throw new UnitCannotBeMarkedReady('checklist', 'Finish the checklist first: '.implode(' ', $blockers), $blockers);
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

                $locked->metadata = array_merge($locked->metadata ?? [], ['ready' => [
                    'at' => now()->toIso8601String(),
                    'by_id' => $by->getKey(),
                    'by_name' => $by->fullName(),
                    'photos' => count($stored),
                    'note' => $note,
                ]]);
                $locked->save();

                $this->audit->record(
                    action: 'task.unit_ready',
                    subject: $locked,
                    newValues: ['status' => TaskStatus::Completed->value, 'photos' => count($stored), 'note' => $note !== null],
                    description: sprintf('%s marked the unit ready with %d photo(s)', $by->fullName(), count($stored)),
                );

                return ['task' => $locked, 'already_ready' => false];
            });
        } catch (Throwable $exception) {
            // Nothing was recorded, so nothing is kept: a retry starts clean.
            foreach ($stored as [$disk, $path]) {
                Storage::disk($disk)->delete($path);
            }

            throw $exception;
        }

        if (! $result['already_ready']) {
            $this->tellStaff($result['task'], $by);
        }

        return $result;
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
     * Store one photograph against the task and return where it went, so a
     * failure later in the request can take it away again.
     *
     * @return array{0: string, 1: string}
     */
    private function keep(Task $task, UploadedFile $file, User $by, string $disk, ?TaskChecklistItem $item = null): array
    {
        $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'jpg');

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
            'mime_type' => $file->getMimeType() ?? $file->getClientMimeType(),
            'size_bytes' => $file->getSize(),
            'caption' => $item === null ? 'Unit ready' : $item->label,
            'stage' => 'after',
            'uploaded_by_id' => $by->getKey(),
        ]);

        return [$disk, $path];
    }

    /**
     * Tell the people running the day, in Habitat: whoever holds `tasks.view`
     * and may see this property, and the property's own manager where one is
     * named on it. Not the person who just did it.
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

        $place = $task->unit?->name !== null && $task->unit->name !== ''
            ? sprintf('%s, %s', $property->displayName(), $task->unit->name)
            : $property->displayName();

        $day = $task->reservation?->check_out_date?->toDateString() ?? $property->localNow()->toDateString();

        $memberships = Membership::query()
            ->withoutGlobalScope('organization')
            ->with('user')
            ->where('organization_id', $organizationId)
            ->where('status', 'active')
            ->get();

        $managers = PropertyHelper::query()
            ->where('property_id', $property->getKey())
            ->where('role', PropertyHelper::ROLE_MANAGER)
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        $told = [];

        foreach ($memberships as $membership) {
            $user = $membership->user;

            if ($user === null || $user->getKey() === $by->getKey() || isset($told[$user->getKey()])) {
                continue;
            }

            $runsTheDay = $this->access->allows($user, 'tasks.view', $organizationId)
                && $this->mayReach($user, $organizationId, (string) $property->getKey());

            if (! $runsTheDay && ! in_array((string) $user->getKey(), $managers, true)) {
                continue;
            }

            $told[$user->getKey()] = true;

            $this->notifier->notify(
                recipient: $user,
                type: self::NOTIFICATION,
                title: sprintf('Unit ready: %s · by %s · %d %s', $place, $by->fullName(), $photos, $photos === 1 ? 'photo' : 'photos'),
                body: $ready['note'] ?? sprintf('%s is done, with photos on the task.', $task->reference),
                subject: $task,
                url: sprintf('/turnovers?date=%s&task=%s', $day, $task->getKey()),
                icon: 'sparkles',
                data: [
                    'task_id' => $task->getKey(),
                    'property_id' => $property->getKey(),
                    'reservation_id' => $task->reservation_id,
                    'photos' => $photos,
                ],
                organizationId: $organizationId,
            );
        }
    }

    private function mayReach(User $user, string $organizationId, string $propertyId): bool
    {
        $allowed = $this->access->restrictedPropertyIds($user, $organizationId);

        return $allowed === null || in_array($propertyId, $allowed, true);
    }

    private static function reason(?string $reason): ?string
    {
        $reason = rtrim(trim((string) $reason), '.');

        return $reason === '' ? null : ': '.$reason.'.';
    }
}
