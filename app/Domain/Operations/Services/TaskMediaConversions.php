<?php

declare(strict_types=1);

namespace App\Domain\Operations\Services;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskPriority;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskMediaConversion;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Support\TaskPhotoStorage;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationFeeClaim;
use App\Domain\Reservations\Services\ReservationFeeClaims;
use App\Domain\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A cleaner's photo or video, turned into a maintenance ticket or a damage
 * claim on the booking, in one click.
 *
 * The ticket is ordinary maintenance work for the property, made through
 * {@see TaskService}, with the media copied onto it (so the ticket keeps its
 * evidence if the clean's copy is ever removed) and a link back to the clean.
 * The claim is a round-8 fee claim of kind damage, pending, with the media
 * pointed at as its evidence and the amount left for the host to fill in.
 *
 * Once per piece of media and kind: the media row is locked while it is
 * checked, and the link is unique, so a second click (or two people at once)
 * gets what the first one made. A ticket or claim deleted since frees the
 * media for a new one.
 *
 * Nothing here charges a guest, tells a guest, or files anything with a
 * channel: an Airbnb damage claim is still filed in Airbnb's Resolution
 * Center, and the screen says so.
 */
final class TaskMediaConversions
{
    public function __construct(
        private readonly TaskService $tasks,
        private readonly ReservationFeeClaims $claims,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{title?: string|null, description?: string|null, priority?: string|null}  $data
     * @return array{ticket: Task, created: bool, media_attached: bool}
     */
    public function maintenanceTicket(TaskPhoto $photo, User $by, array $data = []): array
    {
        return DB::transaction(function () use ($photo, $by, $data): array {
            $locked = TaskPhoto::query()->whereKey($photo->getKey())->lockForUpdate()->firstOrFail();
            $existing = $this->existing($locked, TaskMediaConversion::MAINTENANCE_TICKET);

            if ($existing?->task !== null) {
                return ['ticket' => $existing->task, 'created' => false, 'media_attached' => $existing->task->photos()->exists()];
            }

            $existing?->delete();

            /** @var Task $source */
            $source = Task::query()->with('property')->findOrFail($locked->task_id);
            $who = $locked->uploadedBy?->fullName() ?? 'The cleaner';
            $what = self::what($locked);

            $ticket = $this->tasks->create([
                'kind' => TaskKind::Maintenance,
                'title' => Str::limit(trim((string) ($data['title'] ?? '')) ?: self::title($locked, $source), 250),
                'description' => Str::limit(implode("\n\n", array_filter([
                    isset($data['description']) ? trim((string) $data['description']) : null,
                    $source->issue_summary === null ? null : 'Reported: '.$source->issue_summary,
                    sprintf('From a %s %s took during %s%s.', $what, $who, $source->reference, $locked->created_at === null ? '' : ' on '.$locked->created_at->setTimezone((string) $source->property?->timezone)->format('D j M Y, H:i')),
                ])), 5000),
                'priority' => isset($data['priority']) && $data['priority'] !== null
                    ? TaskPriority::from($data['priority'])
                    : ($locked->stage === 'damage' || $source->issue_flagged_at !== null ? TaskPriority::High : TaskPriority::Normal),
                'property_id' => $source->property_id,
                'unit_id' => $source->unit_id,
                'reservation_id' => $source->reservation_id,
                'metadata' => [
                    'source' => 'turnover_media',
                    'source_task_id' => $source->getKey(),
                    'task_photo_id' => $locked->getKey(),
                ],
            ]);

            $attached = $this->copyOnto($ticket, $locked, $by);

            TaskMediaConversion::query()->create([
                'organization_id' => $locked->organization_id,
                'task_photo_id' => $locked->getKey(),
                'kind' => TaskMediaConversion::MAINTENANCE_TICKET,
                'task_id' => $ticket->getKey(),
                'created_by_id' => $by->getKey(),
            ]);

            $this->audit->record(
                action: 'task.media_converted',
                subject: $ticket,
                newValues: ['kind' => TaskMediaConversion::MAINTENANCE_TICKET, 'task_photo_id' => $locked->getKey(), 'source_task_id' => $source->getKey(), 'media_attached' => $attached],
                description: sprintf('%s raised %s from a %s on %s', $by->fullName(), $ticket->reference, $what, $source->reference),
            );

            return ['ticket' => $ticket, 'created' => true, 'media_attached' => $attached];
        });
    }

    /**
     * @param  array{description?: string|null, amount?: int|null, currency?: string|null}  $data
     * @return array{claim: ReservationFeeClaim, created: bool}
     *
     * @throws ValidationException
     */
    public function damageClaim(TaskPhoto $photo, User $by, array $data = []): array
    {
        $source = Task::query()->with(['property', 'reservation.property'])->findOrFail($photo->task_id);
        $reservation = $source->reservation;

        if ($reservation === null) {
            throw ValidationException::withMessages(['photo' => 'This clean is not tied to a booking, so there is no booking to record a damage claim on. Create a maintenance ticket instead.']);
        }

        return DB::transaction(function () use ($photo, $by, $data, $source, $reservation): array {
            $locked = TaskPhoto::query()->whereKey($photo->getKey())->lockForUpdate()->firstOrFail();
            $existing = $this->existing($locked, TaskMediaConversion::DAMAGE_CLAIM);

            if ($existing?->feeClaim !== null) {
                return ['claim' => $existing->feeClaim, 'created' => false];
            }

            $existing?->delete();

            $what = self::what($locked);
            $who = $locked->uploadedBy?->fullName() ?? 'the cleaner';

            $claim = $this->claims->create($reservation, [
                'kind' => ReservationFeeClaim::KIND_DAMAGE,
                'description' => Str::limit(trim((string) ($data['description'] ?? '')) ?: self::title($locked, $source), 250),
                // Left for the host to fill in: nobody knows the cost yet.
                'amount' => max(0, (int) ($data['amount'] ?? 0)),
                'currency' => $data['currency'] ?? null,
                'notes' => sprintf('From a %s %s took during %s. Nothing was charged and nothing was sent to the guest or the channel.', $what, $who, $source->reference),
            ], $by);

            $this->claims->linkTaskMedia($claim, $locked, $by);

            TaskMediaConversion::query()->create([
                'organization_id' => $locked->organization_id,
                'task_photo_id' => $locked->getKey(),
                'kind' => TaskMediaConversion::DAMAGE_CLAIM,
                'fee_claim_id' => $claim->getKey(),
                'created_by_id' => $by->getKey(),
            ]);

            $this->audit->record(
                action: 'task.media_converted',
                subject: $source,
                newValues: ['kind' => TaskMediaConversion::DAMAGE_CLAIM, 'task_photo_id' => $locked->getKey(), 'fee_claim_id' => $claim->getKey()],
                description: sprintf('%s recorded a damage claim on the booking from a %s on %s', $by->fullName(), $what, $source->reference),
                context: ['reservation_id' => $reservation->getKey()],
            );

            return ['claim' => $claim, 'created' => true];
        });
    }

    /** Whether the booking came through Airbnb, where a claim is filed by the host on Airbnb. */
    public static function isAirbnb(?Reservation $reservation): bool
    {
        return $reservation !== null && $reservation->bookingChannel() === 'airbnb';
    }

    private function existing(TaskPhoto $photo, string $kind): ?TaskMediaConversion
    {
        return TaskMediaConversion::query()
            ->where('task_photo_id', $photo->getKey())
            ->where('kind', $kind)
            ->with(['task', 'feeClaim'])
            ->first();
    }

    /**
     * A copy of the media in the ticket's own folder, on the disk task media
     * is kept on. False when it could not be copied: the ticket still names
     * the clean the media is on.
     */
    private function copyOnto(Task $ticket, TaskPhoto $photo, User $by): bool
    {
        $disk = TaskPhotoStorage::disk();
        $extension = pathinfo($photo->path, PATHINFO_EXTENSION) ?: ($photo->isVideo() ? 'mp4' : 'jpg');
        $path = TaskPhotoStorage::directory((string) $ticket->organization_id, (string) $ticket->getKey()).'/'.TaskPhotoStorage::fileName(strtolower($extension));

        try {
            $copied = $disk === $photo->disk
                ? Storage::disk($disk)->copy($photo->path, $path)
                : Storage::disk($disk)->writeStream($path, Storage::disk($photo->disk)->readStream($photo->path));
        } catch (\Throwable) {
            $copied = false;
        }

        if ($copied !== true) {
            return false;
        }

        TaskPhoto::query()->create([
            'organization_id' => $ticket->organization_id,
            'task_id' => $ticket->getKey(),
            'disk' => $disk,
            'path' => $path,
            'mime_type' => $photo->mime_type,
            'size_bytes' => $photo->size_bytes,
            'caption' => Str::limit($photo->caption ?? 'From the turnover', 250),
            'stage' => $photo->stage === 'damage' ? 'damage' : 'before',
            'media_type' => $photo->isVideo() ? TaskPhoto::VIDEO : TaskPhoto::IMAGE,
            'duration_seconds' => $photo->duration_seconds,
            'uploaded_by_id' => $by->getKey(),
        ]);

        return true;
    }

    private static function title(TaskPhoto $photo, Task $source): string
    {
        $caption = trim((string) $photo->caption);

        if ($caption !== '') {
            return $caption;
        }

        if ($source->issue_summary !== null && trim($source->issue_summary) !== '') {
            return trim($source->issue_summary);
        }

        return sprintf('Damage reported at %s', $source->property?->displayName() ?? 'the property');
    }

    private static function what(TaskPhoto $photo): string
    {
        return $photo->isVideo() ? 'video' : 'photo';
    }
}
