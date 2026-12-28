<?php

declare(strict_types=1);

namespace App\Domain\Operations\PhotoChecks;

use App\Domain\Operations\Models\PhotoFinding;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Services\TaskMediaConversions;
use App\Domain\Operations\Support\TaskPhotoStorage;
use App\Domain\Reservations\Models\ReservationFeeClaim;
use App\Domain\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Possible damage a photo check found, turned into work or a claim.
 *
 * The photo is put on the task it was taken for, as a damage photo, and goes
 * through {@see TaskMediaConversions} like one a cleaner took: the same
 * ticket, the same pending claim, once each. Nothing charges or tells a guest.
 */
final class PhotoDamage
{
    public function __construct(private readonly TaskMediaConversions $conversions) {}

    public function ticket(PhotoFinding $finding, User $by): Task
    {
        $photo = $this->taskPhoto($finding, $by);
        $ticket = $this->conversions->maintenanceTicket($photo, $by, [
            'title' => $finding->angle->room.': '.$finding->note,
            'description' => sprintf('Seen by the photo check at "%s"%s.', $finding->angle->label(), $finding->location === null ? '' : ', '.$finding->location),
        ])['ticket'];

        $finding->update(['ticket_id' => $ticket->getKey()]);

        return $ticket;
    }

    /** @throws ValidationException when the photo is not tied to a booking */
    public function claim(PhotoFinding $finding, User $by): ReservationFeeClaim
    {
        $claim = $this->conversions->damageClaim($this->taskPhoto($finding, $by), $by, [
            'description' => $finding->angle->room.': '.$finding->note,
        ])['claim'];

        $finding->update(['fee_claim_id' => $claim->getKey()]);

        return $claim;
    }

    /** The photo, on the task: copied there the first time it is needed. */
    private function taskPhoto(PhotoFinding $finding, User $by): TaskPhoto
    {
        return DB::transaction(function () use ($finding, $by): TaskPhoto {
            $finding = PhotoFinding::query()->whereKey($finding->getKey())->lockForUpdate()->firstOrFail();

            if (! $finding->isDamage()) {
                throw ValidationException::withMessages(['finding' => 'Only damage becomes a ticket or a claim.']);
            }

            $existing = $finding->task_photo_id === null ? null : TaskPhoto::query()->find($finding->task_photo_id);

            if ($existing !== null) {
                return $existing;
            }

            $shot = $finding->shot;
            $bytes = Storage::disk((string) $shot->disk)->get((string) $shot->path);

            if ($bytes === null) {
                throw ValidationException::withMessages(['finding' => 'The photo is no longer in storage.']);
            }

            $disk = TaskPhotoStorage::disk();
            $path = TaskPhotoStorage::directory((string) $finding->organization_id, (string) $finding->check->task_id).'/'.TaskPhotoStorage::fileName('jpg');
            Storage::disk($disk)->put($path, $bytes);

            $photo = TaskPhoto::query()->create([
                'organization_id' => $finding->organization_id,
                'task_id' => $finding->check->task_id,
                'disk' => $disk,
                'path' => $path,
                'mime_type' => 'image/jpeg',
                'size_bytes' => strlen($bytes),
                'caption' => $finding->angle->room.': '.$finding->note,
                'stage' => 'damage',
                'uploaded_by_id' => $shot->taken_by_id ?? $by->getKey(),
            ]);

            $finding->update(['task_photo_id' => $photo->getKey()]);

            return $photo;
        });
    }
}
