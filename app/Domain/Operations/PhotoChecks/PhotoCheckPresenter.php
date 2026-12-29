<?php

declare(strict_types=1);

namespace App\Domain\Operations\PhotoChecks;

use App\Domain\Operations\Models\PhotoAngle;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\PhotoFinding;
use App\Domain\Operations\Models\PhotoReference;
use App\Domain\Operations\Models\PhotoShot;
use App\Domain\Operations\Models\PhotoStandard;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Services\TaskService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Photo checks as the supervisor app and the web admin read them.
 */
final class PhotoCheckPresenter
{
    public function __construct(private readonly TaskService $tasks) {}

    /** @return array<string, mixed> */
    public function standard(PhotoStandard $standard): array
    {
        $standard->loadMissing(['property', 'unit', 'angles.reference.takenBy']);

        return [
            'id' => $standard->getKey(),
            'property_id' => $standard->property_id,
            'unit_id' => $standard->unit_id,
            'name' => $standard->property->displayName(),
            'unit_name' => $standard->unit?->name,
            'is_active' => $standard->is_active,
            'angles' => $standard->angles->map(fn (PhotoAngle $angle): array => $this->angle($angle))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function angle(PhotoAngle $angle): array
    {
        $angle->loadMissing('reference.takenBy');

        return [
            'id' => $angle->getKey(),
            'room' => $angle->room,
            'name' => $angle->name,
            'guidance' => $angle->guidance,
            'look_for' => $angle->look_for,
            'position' => $angle->position,
            'reference' => $angle->reference === null ? null : [
                ...$this->picture($angle->reference),
                'pose' => $angle->reference->pose(),
                'taken_at' => $angle->reference->created_at?->toIso8601String(),
                'taken_by' => $angle->reference->takenBy?->fullName(),
            ],
        ];
    }

    /**
     * One line about a check, for lists.
     *
     * @return array<string, mixed>
     */
    public function summary(PhotoCheck $check): array
    {
        return [
            'id' => $check->getKey(),
            'kind' => $check->kind,
            'status' => $check->status,
            'status_label' => PhotoCheck::statusLabel($check->status),
            'task_id' => $check->task_id,
            'rounds' => $check->rounds,
            'started_at' => $check->created_at?->toIso8601String(),
            'finished_at' => $check->finished_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function check(PhotoCheck $check): array
    {
        $check->loadMissing([
            'property', 'unit', 'task.assignee', 'startedBy', 'approvedBy', 'standard.angles.reference',
            'shots.takenBy', 'shots.comparedShot', 'shots.reference', 'shots.angle', 'shots.findings.ticket',
        ]);

        $shots = $check->shots->groupBy('photo_angle_id');

        // The angles asked for, then any that were photographed and since removed.
        $angles = $check->standard->angles->filter(fn (PhotoAngle $angle): bool => $angle->reference !== null || $shots->has($angle->getKey()));
        $gone = $check->shots->map(fn (PhotoShot $shot): PhotoAngle => $shot->angle)->unique('id')
            ->reject(fn (PhotoAngle $angle): bool => $angles->contains('id', $angle->getKey()));

        return [
            ...$this->summary($check),
            'property' => ['id' => $check->property_id, 'name' => $check->property->displayName()],
            'unit' => $check->unit === null ? null : ['id' => $check->unit_id, 'name' => $check->unit->name],
            'task' => $check->task === null ? null : [
                'id' => $check->task_id,
                'reference' => $check->task->reference,
                'kind' => $check->task->kind->value,
                'status' => $check->task->status->value,
                'status_label' => $check->task->status->label(),
                'assignee' => $check->task->assignee?->fullName(),
                'reservation_id' => $check->task->reservation_id,
                // What still keeps the clean open once the photos pass.
                'checklist_open' => $check->task->status->isOpen() ? $this->tasks->checklistBlockers($check->task) : [],
                'blocked_reason' => $check->task->blocked_reason,
            ],
            'started_by' => $check->startedBy?->fullName(),
            'approved_by' => $check->approvedBy?->fullName(),
            'approval_reason' => $check->approval_reason,
            'angles' => $angles->concat($gone)
                ->map(fn (PhotoAngle $angle): array => $this->angleOfCheck($angle, $shots->get($angle->getKey()) ?? collect()))
                ->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function shot(PhotoShot $shot): array
    {
        $shot->loadMissing(['takenBy', 'reference', 'comparedShot', 'findings.ticket']);
        $before = $shot->comparedShot ?? $shot->reference;

        return [
            'id' => $shot->getKey(),
            'angle_id' => $shot->photo_angle_id,
            'status' => $shot->status,
            'expires_at' => $shot->status === PhotoShot::OPEN ? $shot->expires_at->toIso8601String() : null,
            'taken_at' => $shot->taken_at?->toIso8601String(),
            'taken_by' => $shot->takenBy?->fullName(),
            'photo' => $shot->path === null ? null : $this->picture($shot),
            'compared_with' => $before === null ? null : [
                ...$this->picture($before),
                'is_standard' => $shot->comparedShot === null,
                'taken_at' => ($shot->comparedShot?->taken_at ?? $before->created_at)?->toIso8601String(),
            ],
            'reason' => $shot->reason,
            'summary' => $shot->summary,
            'can_recheck' => $shot->canRecheck(),
            'findings' => $shot->findings->map(fn (PhotoFinding $finding): array => $this->finding($finding))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function finding(PhotoFinding $finding): array
    {
        $finding->loadMissing('ticket');

        return [
            'id' => $finding->getKey(),
            'kind' => $finding->kind,
            'severity' => $finding->severity,
            'note' => $finding->note,
            'fix' => $finding->fix,
            'location' => $finding->location,
            'status' => $finding->status,
            'ticket' => $finding->ticket === null ? null : ['id' => $finding->ticket_id, 'reference' => $finding->ticket->reference],
            'fee_claim_id' => $finding->fee_claim_id,
        ];
    }

    /**
     * Damage, with where it is and both photos.
     *
     * @return array<string, mixed>
     */
    public function damage(PhotoFinding $finding): array
    {
        $check = $finding->check;

        return [
            ...$this->finding($finding),
            'check_id' => $finding->photo_check_id,
            'check_kind' => $check->kind,
            'found_at' => $finding->created_at?->toIso8601String(),
            'property' => ['id' => $finding->property_id, 'name' => $finding->property->displayName()],
            'unit' => $check->unit === null ? null : ['id' => $check->unit_id, 'name' => $check->unit->name],
            'angle' => $finding->angle->label(),
            'reservation' => $check->reservation === null ? null : [
                'id' => $check->reservation_id,
                'reference' => $check->reservation->confirmation_code,
            ],
            'shot' => $this->shot($finding->shot->setRelation('findings', new EloquentCollection)),
        ];
    }

    /**
     * What a cleaner has to put right, in their own portal: words and the
     * photo, nothing about how the check works.
     *
     * @return array{status: string, status_label: string, notes: list<array<string, mixed>>}|null
     */
    public function forCleaner(Task $task): ?array
    {
        $check = PhotoCheck::query()->where('task_id', $task->getKey())->where('kind', PhotoCheck::CLEANING)
            ->with(['shots.angle', 'shots.findings'])->first();

        if ($check === null) {
            return null;
        }

        $notes = $check->status !== PhotoCheck::NEEDS_FIX ? [] : $check->shots->keyBy('photo_angle_id')
            ->filter(fn (PhotoShot $shot): bool => $shot->status === PhotoShot::FAIL)
            ->map(fn (PhotoShot $shot): array => [
                'room' => $shot->angle->room,
                'photo_id' => $shot->getKey(),
                'photo_url' => $shot->url(),
                'fixes' => $shot->findings
                    ->filter(fn (PhotoFinding $finding): bool => ! $finding->isDamage() && $finding->status === PhotoFinding::OPEN)
                    ->map(fn (PhotoFinding $finding): string => ($finding->fix ?? $finding->note).($finding->location === null ? '' : ' ('.$finding->location.')'))
                    ->values()->all(),
            ])->values()->all();

        return ['status' => $check->status, 'status_label' => PhotoCheck::statusLabel($check->status), 'notes' => $notes];
    }

    /**
     * @param  Collection<int, PhotoShot>  $shots  oldest first
     * @return array<string, mixed>
     */
    private function angleOfCheck(PhotoAngle $angle, Collection $shots): array
    {
        return [
            'id' => $angle->getKey(),
            'room' => $angle->room,
            'name' => $angle->name,
            'guidance' => $angle->guidance,
            'reference' => $angle->reference === null ? null : [
                ...$this->picture($angle->reference),
                'pose' => $angle->reference->pose(),
            ],
            'shot' => $shots->isEmpty() ? null : $this->shot($shots->last()),
            // Earlier photos worth seeing again: the ones that were judged.
            'earlier' => $shots->slice(0, -1)
                ->filter(fn (PhotoShot $shot): bool => $shot->path !== null)
                ->map(fn (PhotoShot $shot): array => $this->shot($shot))->values()->all(),
        ];
    }

    /** @return array{id: string, url: string|null, width: int|null, height: int|null} */
    private function picture(PhotoReference|PhotoShot $photo): array
    {
        return ['id' => (string) $photo->getKey(), 'url' => $photo->url(), 'width' => $photo->width, 'height' => $photo->height];
    }
}
