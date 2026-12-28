<?php

declare(strict_types=1);

namespace App\Domain\Operations\PhotoChecks;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Integrations\DataObjects\AIPhotoVerdict;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Exceptions\UnitCannotBeMarkedReady;
use App\Domain\Operations\Jobs\ComparePhotoShot;
use App\Domain\Operations\Models\PhotoAngle;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\PhotoFinding;
use App\Domain\Operations\Models\PhotoReference;
use App\Domain\Operations\Models\PhotoShot;
use App\Domain\Operations\Models\PhotoStandard;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Operations\Services\UnitReadiness;
use App\Domain\Users\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A photo check, from the first photo to the clean closing.
 *
 * Every step locks the check first, so two phones, a retried upload and a
 * queue worker cannot each see half of what the others did.
 *
 * What decides a clean, in order:
 *
 *  1. A photo that cannot be judged (blurry, dark, another angle, a photo of
 *     a screen) is asked for again.
 *  2. A photo with something to put right fails. The notes go to the cleaner
 *     once the round is complete, and only those angles are photographed again.
 *  3. A photo the AI could not check, or was not sure about, is a manager's
 *     to decide. It is never a pass.
 *  4. When the latest photo of every angle passes, the clean closes by itself,
 *     unless its checklist still has something open.
 *
 * Damage is recorded and reported whatever else happens, and never holds a
 * clean open: cleaning again does not mend it.
 */
final class PhotoChecks
{
    /** Long enough to line a photo up and send it on a bad connection. */
    public const CAPTURE_MINUTES = 10;

    /** Below this, an AI's "nothing wrong" is not enough to close a clean on. */
    private const SURE_ENOUGH = 0.6;

    public function __construct(
        private readonly TaskService $tasks,
        private readonly UnitReadiness $readiness,
        private readonly PhotoCheckNotifications $notifications,
        private readonly AuditLogger $audit,
    ) {}

    // ------------------------------------------------------------------
    // Starting
    // ------------------------------------------------------------------

    /** The task's check of this kind, started if there is none. */
    public function start(Task $task, string $kind, User $by): PhotoCheck
    {
        $existing = PhotoCheck::query()->where('task_id', $task->getKey())->where('kind', $kind)->first();

        if ($existing !== null) {
            return $existing;
        }

        $this->mustBeWorkable($task);

        if (! in_array($task->kind, [TaskKind::Cleaning, TaskKind::Inspection], true)) {
            throw ValidationException::withMessages(['task_id' => 'Only a clean or an inspection has a photo check.']);
        }

        $standard = PhotoStandard::forPlace((string) $task->property_id, $task->unit_id);

        if ($standard === null || ! $standard->is_active || ! $standard->readyAngles()->exists()) {
            throw ValidationException::withMessages(['task_id' => 'This apartment has no standard in use yet. Take its reference photos and turn the check on first.']);
        }

        return PhotoCheck::query()->createOrFirst(
            ['task_id' => $task->getKey(), 'kind' => $kind],
            [
                'organization_id' => $task->organization_id,
                'photo_standard_id' => $standard->getKey(),
                'property_id' => $task->property_id,
                'unit_id' => $task->unit_id,
                'reservation_id' => $task->reservation_id,
                'started_by_id' => $by->getKey(),
            ],
        );
    }

    /**
     * Check an apartment with no clean to check: after a complaint, say. An
     * inspection task is made for it, so it has a place on the board and
     * somebody to answer for it. One already under way is carried on.
     */
    public function startInspection(PhotoStandard $standard, string $kind, User $by): PhotoCheck
    {
        return DB::transaction(function () use ($standard, $kind, $by): PhotoCheck {
            PhotoStandard::query()->whereKey($standard->getKey())->lockForUpdate()->first();

            $open = PhotoCheck::query()
                ->where('photo_standard_id', $standard->getKey())
                ->where('kind', $kind)
                ->whereIn('status', PhotoCheck::OPEN)
                ->whereHas('task', fn ($query) => $query->where('kind', TaskKind::Inspection->value)
                    ->whereNotIn('status', [TaskStatus::Completed->value, TaskStatus::Cancelled->value]))
                ->first();

            if ($open !== null) {
                return $open;
            }

            if (! $standard->is_active) {
                throw ValidationException::withMessages(['property_id' => 'Turn the photo check on for this apartment first.']);
            }

            return $this->start($this->tasks->create([
                'kind' => TaskKind::Inspection,
                'title' => $kind === PhotoCheck::CHECKOUT ? 'Photo check after checkout' : 'Photo inspection',
                'property_id' => $standard->property_id,
                'unit_id' => $standard->unit_id,
                'assigned_to_id' => $by->getKey(),
                'scheduled_start' => now(),
                'due_at' => now()->addHours(4),
                'generated_by' => 'photo_check',
            ]), $kind, $by);
        });
    }

    // ------------------------------------------------------------------
    // Photos
    // ------------------------------------------------------------------

    /**
     * Ask for one photo of one angle. Called as the camera opens: the answer
     * takes a single photo, for a few minutes.
     */
    public function requestShot(PhotoCheck $check, PhotoAngle $angle, User $by): PhotoShot
    {
        return DB::transaction(function () use ($check, $angle, $by): PhotoShot {
            $check = $this->lock($check);
            $this->mustBeOpen($check);

            if ($angle->photo_standard_id !== $check->photo_standard_id || ! $angle->reference()->exists()) {
                throw ValidationException::withMessages(['angle' => 'That angle is not part of this check.']);
            }

            $latest = $this->latestShots($check)->get($angle->getKey());

            if ($latest?->status === PhotoShot::PASS) {
                throw ValidationException::withMessages(['angle' => 'This angle has already passed.']);
            }

            if ($latest?->status === PhotoShot::CHECKING) {
                throw ValidationException::withMessages(['angle' => 'The last photo of this angle is still being checked.']);
            }

            // Opening the camera twice asks once. A fresh time limit either way.
            $shot = PhotoShot::query()
                ->where('photo_check_id', $check->getKey())
                ->where('photo_angle_id', $angle->getKey())
                ->where('taken_by_id', $by->getKey())
                ->where('status', PhotoShot::OPEN)
                ->first() ?? new PhotoShot([
                    'organization_id' => $check->organization_id,
                    'photo_check_id' => $check->getKey(),
                    'photo_angle_id' => $angle->getKey(),
                    'taken_by_id' => $by->getKey(),
                ]);

            $shot->fill(['expires_at' => now()->addMinutes(self::CAPTURE_MINUTES)])->save();

            return $shot;
        });
    }

    /**
     * The photo itself. Answers at once when it has to be taken again;
     * otherwise it is queued for the AI.
     */
    public function receive(PhotoShot $shot, UploadedFile $file, User $by): PhotoShot
    {
        $photo = PhotoFile::from($file);
        $stored = null;

        try {
            return DB::transaction(function () use ($shot, $photo, $by, &$stored): PhotoShot {
                $check = $this->lock($shot->check);
                $shot = PhotoShot::query()->whereKey($shot->getKey())->lockForUpdate()->firstOrFail();

                if ($shot->taken_by_id !== $by->getKey()) {
                    throw ValidationException::withMessages(['photo' => 'Somebody else opened the camera for this photo. Open it again.']);
                }

                if ($shot->status !== PhotoShot::OPEN) {
                    // The same photo again: the first answer got lost on the way.
                    if ($shot->sha256 === $photo->sha256) {
                        return $shot;
                    }

                    throw ValidationException::withMessages(['photo' => 'This photo was already sent. Open the camera again to take another.']);
                }

                $this->mustBeOpen($check);

                if ($shot->expires_at->isPast()) {
                    throw ValidationException::withMessages(['photo' => 'That took too long. Open the camera again and take a new photo.']);
                }

                $angle = $shot->angle;
                $reference = $angle->reference()->first();
                $problem = $this->usedBefore($shot, $photo->sha256)
                    ? 'This photo was used before. Take a new one.'
                    : $photo->problem($reference?->sharpness);

                $shot->fill([
                    'taken_at' => now(),
                    'sha256' => $photo->sha256,
                    'sharpness' => $photo->sharpness,
                    'width' => $photo->width,
                    'height' => $photo->height,
                ]);

                if ($problem !== null) {
                    $shot->fill(['status' => PhotoShot::RETAKE, 'reason' => $problem])->save();
                    $this->settle($check);

                    return $shot;
                }

                $stored = $photo->store(sprintf('organizations/%s/photo-checks/%s', $check->organization_id, $check->getKey()));

                $shot->fill([
                    ...$stored,
                    'status' => PhotoShot::CHECKING,
                    'checking_at' => now(),
                    'photo_reference_id' => $reference?->getKey(),
                    'compared_shot_id' => $check->isCheckout() ? $this->lastAccepted($shot)?->getKey() : null,
                ])->save();

                $this->settle($check);
                ComparePhotoShot::dispatch((string) $shot->getKey(), (string) $shot->organization_id);

                return $shot;
            });
        } catch (Throwable $exception) {
            if ($stored !== null) {
                Storage::disk($stored['disk'])->delete($stored['path']);
            }

            throw $exception;
        }
    }

    /** Ask the AI again about a photo it could not check. */
    public function recheck(PhotoShot $shot): PhotoShot
    {
        return DB::transaction(function () use ($shot): PhotoShot {
            $check = $this->lock($shot->check);
            $this->mustBeOpen($check);
            $shot = PhotoShot::query()->whereKey($shot->getKey())->lockForUpdate()->firstOrFail();

            if (! $shot->canRecheck() || ! $this->isLatest($check, $shot)) {
                throw ValidationException::withMessages(['photo' => 'This photo does not need checking again.']);
            }

            $shot->update(['status' => PhotoShot::CHECKING, 'checking_at' => now(), 'reason' => null]);
            $this->settle($check);
            ComparePhotoShot::dispatch((string) $shot->getKey(), (string) $shot->organization_id);

            return $shot;
        });
    }

    // ------------------------------------------------------------------
    // Answers
    // ------------------------------------------------------------------

    /** What the AI said about a photo. */
    public function record(PhotoShot $shot, AIPhotoVerdict $verdict): void
    {
        $check = DB::transaction(function () use ($shot, $verdict): ?PhotoCheck {
            $check = $this->lock($shot->check);
            $shot = PhotoShot::query()->whereKey($shot->getKey())->lockForUpdate()->firstOrFail();

            if ($shot->status !== PhotoShot::CHECKING) {
                return null;
            }

            $shot->fill([
                'checked_at' => now(),
                'provider' => $verdict->provider === '' ? null : Str::limit($verdict->provider, 32, ''),
                'model' => $verdict->model,
                'confidence' => $verdict->checked ? $verdict->confidence : null,
                'summary' => $verdict->summary === null ? null : Str::limit($verdict->summary, 990),
            ]);

            if (! $verdict->checked) {
                $shot->fill(['status' => PhotoShot::UNCHECKED, 'reason' => Str::limit((string) $verdict->note, 490)])->save();
                $this->settle($check);

                return $check;
            }

            if ($verdict->comparable !== AIPhotoVerdict::OK) {
                $shot->fill(['status' => PhotoShot::RETAKE, 'reason' => self::retakeReason($verdict->comparable)])->save();
                $this->settle($check);

                return $check;
            }

            // This photo is the truth about the angle now.
            PhotoFinding::query()
                ->where('photo_check_id', $check->getKey())
                ->where('photo_angle_id', $shot->photo_angle_id)
                ->where('kind', '!=', PhotoFinding::DAMAGE)
                ->where('status', PhotoFinding::OPEN)
                ->update(['status' => PhotoFinding::RESOLVED, 'decided_at' => now()]);

            $findings = $this->keepFindings($check, $shot, $verdict);
            $damage = $findings->filter(fn (PhotoFinding $finding): bool => $finding->isDamage());
            $toFix = ! $check->isCheckout() && $damage->count() < $findings->count();
            $unsure = ! $toFix && $verdict->confidence < self::SURE_ENOUGH;

            $shot->fill([
                'status' => match (true) {
                    $toFix => PhotoShot::FAIL,
                    $unsure => PhotoShot::UNCHECKED,
                    default => PhotoShot::PASS,
                },
                'reason' => $unsure ? 'The AI was not sure about this photo.' : null,
            ])->save();

            if ($damage->isNotEmpty()) {
                $this->notifications->damage($check, $damage);
            }

            $this->settle($check);

            return $check;
        });

        if ($check !== null) {
            $this->closeTask($check->refresh());
        }
    }

    /** A check that died part-way. */
    public function couldNotCheck(string $shotId, string $why): void
    {
        $shot = PhotoShot::query()->find($shotId);

        if ($shot !== null) {
            $this->record($shot, AIPhotoVerdict::notChecked('', $why));
        }
    }

    // ------------------------------------------------------------------
    // Managers
    // ------------------------------------------------------------------

    /** Pass a clean by hand, with a reason that stays on record. */
    public function approve(PhotoCheck $check, User $by, string $reason): PhotoCheck
    {
        $check = DB::transaction(function () use ($check, $by, $reason): PhotoCheck {
            $check = $this->lock($check);
            $this->mustBeOpen($check);

            if ($check->isCheckout()) {
                throw ValidationException::withMessages(['reason' => 'A checkout check records how the apartment was left. There is nothing to approve.']);
            }

            $was = $check->status;
            $check->update([
                'status' => PhotoCheck::APPROVED,
                'approved_by_id' => $by->getKey(),
                'approval_reason' => $reason,
                'finished_at' => now(),
            ]);

            $this->audit->record(
                action: 'photo_check.approved',
                subject: $check->task,
                oldValues: ['photo_check' => $was],
                newValues: ['photo_check' => PhotoCheck::APPROVED],
                description: sprintf('%s approved the photo check by hand: %s', $by->fullName(), $reason),
            );

            return $check;
        });

        $this->closeTask($check);

        return $check->refresh();
    }

    /**
     * Decide a finding: not a problem (`dismissed`), or damage that has been
     * dealt with (`resolved`). The last thing to fix being waved through
     * passes its photo.
     */
    public function decide(PhotoFinding $finding, string $status, User $by): PhotoFinding
    {
        $check = DB::transaction(function () use ($finding, $status, $by): PhotoCheck {
            $check = $this->lock($finding->check);
            $finding->refresh();

            if ($finding->status !== PhotoFinding::OPEN) {
                return $check;
            }

            if ($status === PhotoFinding::RESOLVED && ! $finding->isDamage()) {
                throw ValidationException::withMessages(['status' => 'Take a new photo of this angle once it is put right.']);
            }

            $finding->update(['status' => $status, 'decided_by_id' => $by->getKey(), 'decided_at' => now()]);

            $this->audit->record(
                action: 'photo_check.finding_'.$status,
                subject: $check->task,
                oldValues: ['finding' => $finding->note],
                newValues: ['status' => $status],
                description: sprintf('%s marked "%s" as %s', $by->fullName(), $finding->note, $status === PhotoFinding::DISMISSED ? 'not a problem' : 'dealt with'),
            );

            $shot = $finding->shot;

            if ($check->isOpen() && $shot->status === PhotoShot::FAIL
                && ! $shot->findings()->where('kind', '!=', PhotoFinding::DAMAGE)->where('status', PhotoFinding::OPEN)->exists()) {
                $shot->update(['status' => PhotoShot::PASS]);
                $this->settle($check);
            }

            return $check;
        });

        $this->closeTask($check->refresh());

        return $finding->refresh();
    }

    /** After an angle was removed: what is left may already be complete. */
    public function reconsider(PhotoStandard $standard): void
    {
        foreach (PhotoCheck::query()->where('photo_standard_id', $standard->getKey())->whereIn('status', PhotoCheck::OPEN)->get() as $open) {
            $this->closeTask(DB::transaction(function () use ($open): PhotoCheck {
                $check = $this->lock($open);
                $this->settle($check);

                return $check;
            }));
        }
    }

    // ------------------------------------------------------------------
    // State
    // ------------------------------------------------------------------

    /**
     * The latest photo of each angle, by angle.
     *
     * @return Collection<string, PhotoShot>
     */
    public function latestShots(PhotoCheck $check): Collection
    {
        return $check->shots()->get()->keyBy('photo_angle_id');
    }

    /** Work out where the check stands. The caller holds its lock. */
    private function settle(PhotoCheck $check): void
    {
        if (! $check->isOpen()) {
            return;
        }

        $latest = $this->latestShots($check);
        $statuses = $check->standard->readyAngles()->pluck('id')
            ->map(fn (mixed $id): ?string => $latest->get((string) $id)?->status);

        if ($statuses->isEmpty()) {
            return;
        }

        $waiting = $statuses->contains(fn (?string $status): bool => in_array($status, [null, PhotoShot::CHECKING, PhotoShot::RETAKE], true));
        $failed = $statuses->contains(PhotoShot::FAIL);

        $status = match (true) {
            // A round of fixes is over only when every photo has an answer.
            $waiting => $failed && $check->status === PhotoCheck::NEEDS_FIX ? PhotoCheck::NEEDS_FIX : PhotoCheck::IN_PROGRESS,
            $check->isCheckout() => PhotoCheck::RECORDED,
            $failed => PhotoCheck::NEEDS_FIX,
            $statuses->contains(PhotoShot::UNCHECKED) => PhotoCheck::NEEDS_REVIEW,
            default => PhotoCheck::PASSED,
        };

        $was = $check->status;
        $check->status = $status;

        if (in_array($status, [PhotoCheck::PASSED, PhotoCheck::RECORDED], true)) {
            $check->finished_at = now();
        }

        if ($status === PhotoCheck::NEEDS_FIX && ! $waiting) {
            $this->sendFixNotes($check, $latest);
        }

        $check->save();

        if ($status === PhotoCheck::NEEDS_REVIEW && $was !== PhotoCheck::NEEDS_REVIEW) {
            $this->notifications->needsReview($check);
        }
    }

    /**
     * One message per round, with what is new in it.
     *
     * @param  Collection<string, PhotoShot>  $latest
     */
    private function sendFixNotes(PhotoCheck $check, Collection $latest): void
    {
        $fresh = $latest->filter(fn (PhotoShot $shot): bool => $shot->status === PhotoShot::FAIL && $shot->notified_at === null)
            ->map(fn (PhotoShot $shot): string => (string) $shot->getKey())
            ->values();

        $findings = PhotoFinding::query()->with('angle')
            ->whereIn('photo_shot_id', $fresh)
            ->where('kind', '!=', PhotoFinding::DAMAGE)
            ->where('status', PhotoFinding::OPEN)
            ->orderBy('id')
            ->get();

        if ($findings->isEmpty()) {
            return;
        }

        PhotoShot::query()->whereKey($fresh->all())->update(['notified_at' => now()]);

        $check->rounds++;
        $check->notes_sent_at = now();
        $this->notifications->fixNotes($check, $findings);
    }

    /**
     * Close the task the check was for, once it is clear to. A clean whose
     * checklist is not finished, or that is blocked, stays open: the photo
     * check is no longer what holds it, and the app says what does.
     */
    private function closeTask(PhotoCheck $check): void
    {
        $task = $check->task;

        if ($task === null || ! $task->status->isOpen()) {
            return;
        }

        $clear = $check->isCheckout()
            // How the guest left it says nothing about the clean to come.
            ? $check->status === PhotoCheck::RECORDED && $task->kind === TaskKind::Inspection
            : in_array($check->status, PhotoCheck::CLEARS_A_CLEAN, true);

        $by = $check->approvedBy ?? $check->startedBy;

        if (! $clear || $by === null) {
            return;
        }

        try {
            $this->readiness->markReady($task, $by, [], proofOnFile: ['image' => $this->latestShots($check)->count()]);
        } catch (UnitCannotBeMarkedReady) {
            // Said on the check, from the task itself.
        }
    }

    // ------------------------------------------------------------------

    /** @return Collection<int, PhotoFinding> */
    private function keepFindings(PhotoCheck $check, PhotoShot $shot, AIPhotoVerdict $verdict): Collection
    {
        $kinds = $check->isCheckout() ? [PhotoFinding::DAMAGE, 'missing'] : PhotoFinding::KINDS;

        return collect($verdict->findings)
            ->filter(fn (array $finding): bool => in_array($finding['kind'], $kinds, true))
            ->take(20)
            ->map(fn (array $finding): PhotoFinding => PhotoFinding::query()->create([
                'organization_id' => $check->organization_id,
                'photo_check_id' => $check->getKey(),
                'photo_shot_id' => $shot->getKey(),
                'photo_angle_id' => $shot->photo_angle_id,
                'property_id' => $check->property_id,
                // Gone after a guest left: for operations, as damage is.
                'kind' => $check->isCheckout() ? PhotoFinding::DAMAGE : $finding['kind'],
                'severity' => in_array($finding['severity'], PhotoFinding::SEVERITIES, true) ? $finding['severity'] : 'moderate',
                'note' => Str::limit($finding['note'], 290),
                'fix' => $finding['fix'] === null ? null : Str::limit($finding['fix'], 290),
                'location' => $finding['location'] === null ? null : Str::limit($finding['location'], 150),
            ]))
            ->values();
    }

    /** The last photo of this angle that passed a clean: how the guest found it. */
    private function lastAccepted(PhotoShot $shot): ?PhotoShot
    {
        return PhotoShot::query()
            ->where('photo_angle_id', $shot->photo_angle_id)
            ->where('status', PhotoShot::PASS)
            ->where('photo_check_id', '!=', $shot->photo_check_id)
            ->whereHas('check', fn ($query) => $query->where('kind', PhotoCheck::CLEANING)->whereIn('status', PhotoCheck::CLEARS_A_CLEAN))
            ->latest('id')
            ->first();
    }

    private function usedBefore(PhotoShot $shot, string $sha256): bool
    {
        return PhotoShot::query()->where('sha256', $sha256)->whereKeyNot($shot->getKey())->exists()
            || PhotoReference::query()->where('sha256', $sha256)->exists();
    }

    private function isLatest(PhotoCheck $check, PhotoShot $shot): bool
    {
        return $this->latestShots($check)->get($shot->photo_angle_id)?->is($shot) === true;
    }

    private function lock(PhotoCheck $check): PhotoCheck
    {
        return PhotoCheck::query()->whereKey($check->getKey())->lockForUpdate()->firstOrFail();
    }

    private function mustBeOpen(PhotoCheck $check): void
    {
        if (! $check->isOpen()) {
            throw ValidationException::withMessages(['check' => 'This photo check is finished.']);
        }

        $this->mustBeWorkable($check->task);
    }

    private function mustBeWorkable(?Task $task): void
    {
        if ($task === null || ! $task->status->isOpen()) {
            throw ValidationException::withMessages(['task_id' => 'This task is already finished or was cancelled.']);
        }
    }

    private static function retakeReason(string $comparable): string
    {
        return match ($comparable) {
            'different_place' => 'This looks like another room. Check which angle you are on and take it again.',
            'different_angle' => 'This is from another angle. Line it up with the reference photo and take it again.',
            'too_dark' => 'This photo is too dark. Turn the lights on and take it again.',
            'obstructed' => 'Something is in the way. Clear the view and take it again.',
            'not_live' => 'This looks like a photo of a screen or a print. Photograph the room itself.',
            default => 'This photo is blurry. Hold the phone still, let it focus and take it again.',
        };
    }
}
