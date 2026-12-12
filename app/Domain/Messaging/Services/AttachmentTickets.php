<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Integrations\DataObjects\AIAttachmentReading;
use App\Domain\Messaging\Exceptions\AttachmentUnavailable;
use App\Domain\Messaging\Models\AttachmentReading;
use App\Domain\Messaging\Models\AttachmentTask;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Support\AttachmentEntry;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Messaging\Support\AttachmentTypes;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskPriority;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Properties\Models\Unit;
use App\Domain\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A maintenance or cleaner ticket raised from a photo or file in a guest chat.
 *
 * Created through the Operations task service like any other task, with the
 * conversation's property, unit and booking attached and the guest noted, and
 * the photo copied into the task's own photo storage (the disk task photos
 * are kept on), so the ticket keeps its evidence whatever happens to the
 * conversation.
 *
 * One ticket per file: the link is unique on the attachment and taken under a
 * lock on it, so a second click, or two people clicking at once, get the
 * ticket that exists. A ticket whose task was since deleted frees the file for
 * a new one.
 *
 * Nothing here messages the guest.
 */
class AttachmentTickets
{
    public function __construct(
        private readonly MessageAttachments $attachments,
        private readonly TaskService $tasks,
    ) {}

    /** The ticket already raised from this file, if its task still exists. */
    public function existing(MessageAttachment $row): ?AttachmentTask
    {
        $link = AttachmentTask::query()
            ->where('message_attachment_id', $row->getKey())
            ->with('task')
            ->first();

        return $link?->task === null ? null : $link;
    }

    /**
     * Raise the ticket, or return the one that exists.
     *
     * @param  array{kind: string, title: string, description?: string|null, priority?: string|null, unit_id?: string|null}  $data
     * @return array{link: AttachmentTask, created: bool, photo_attached: bool, photo_note: string|null}
     *
     * @throws ValidationException
     */
    public function create(Conversation $conversation, AttachmentEntry $entry, array $data, User $by): array
    {
        $row = $this->attachments->rowFor($conversation, $entry);

        if ($row === null) {
            throw ValidationException::withMessages(['attachment' => 'This file is no longer on the conversation.']);
        }

        $existing = $this->existing($row);

        if ($existing !== null) {
            return ['link' => $existing, 'created' => false, 'photo_attached' => $this->hasPhoto($existing), 'photo_note' => null];
        }

        $conversation->loadMissing('reservation');
        $reservation = $conversation->reservation;
        $propertyId = $conversation->property_id ?? $reservation?->property_id;

        if ($propertyId === null) {
            throw ValidationException::withMessages(['attachment' => 'This conversation is not linked to a property, so a ticket cannot be raised from it. Link it to a property first.']);
        }

        $unitId = $data['unit_id'] ?? $reservation?->unit_id;

        if ($unitId !== null && ! Unit::query()->whereKey($unitId)->where('property_id', $propertyId)->exists()) {
            throw ValidationException::withMessages(['unit_id' => 'That unit is not part of this conversation\'s property.']);
        }

        // The bytes before the transaction: a guest's file not yet kept here
        // is read from the channel, which must not hold a lock open.
        [$bytes, $mime, $photoNote] = $this->photo($conversation, $row, $entry);

        $reading = AttachmentReading::query()->where('message_attachment_id', $row->getKey())->first();

        $link = DB::transaction(function () use ($conversation, $row, $data, $by, $propertyId, $unitId, $reservation, $bytes, $mime, $reading): AttachmentTask {
            MessageAttachment::query()->whereKey($row->getKey())->lockForUpdate()->first();

            // Somebody else's click got here first.
            $raised = AttachmentTask::query()->where('message_attachment_id', $row->getKey())->with('task')->first();

            if ($raised?->task !== null) {
                return $raised;
            }

            // A ticket whose task was deleted since: the file is free again.
            $raised?->delete();

            $kind = TaskKind::from($data['kind']);
            $name = $row->name ?? 'file';

            $task = $this->tasks->create([
                'kind' => $kind,
                'title' => Str::limit(trim($data['title']), 250),
                'description' => Str::limit(trim(implode("\n\n", array_filter([
                    isset($data['description']) ? trim((string) $data['description']) : null,
                    $bytes === null ? sprintf('From the guest conversation: %s (kept in the conversation).', $name) : null,
                ]))), 5000) ?: null,
                'priority' => isset($data['priority']) && $data['priority'] !== null ? TaskPriority::from($data['priority']) : $kind->defaultPriority(),
                'property_id' => $propertyId,
                'unit_id' => $unitId,
                'reservation_id' => $reservation?->getKey(),
                'metadata' => array_filter([
                    'source' => 'guest_conversation',
                    'conversation_id' => $conversation->getKey(),
                    'message_attachment_id' => $row->getKey(),
                    'guest_id' => $conversation->guest_id,
                ]),
            ]);

            if ($bytes !== null) {
                $this->keepPhoto($task, $bytes, (string) $mime, $name, $by, $reading);
            }

            return AttachmentTask::query()->create([
                'organization_id' => $conversation->organization_id,
                'message_attachment_id' => $row->getKey(),
                'conversation_id' => $conversation->getKey(),
                'task_id' => $task->getKey(),
                'created_by_id' => $by->getKey(),
            ]);
        });

        $created = $link->wasRecentlyCreated;

        return [
            'link' => $link->load('task'),
            'created' => $created,
            'photo_attached' => $this->hasPhoto($link),
            'photo_note' => $created ? $photoNote : null,
        ];
    }

    /**
     * The picture to copy onto the ticket, or why there is none.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    private function photo(Conversation $conversation, MessageAttachment $row, AttachmentEntry $entry): array
    {
        if ($row->kind === MessageAttachment::KIND_FILE) {
            return [null, null, 'Only photos are copied onto a ticket; this file stays in the conversation and the ticket names it.'];
        }

        try {
            [$stored, $contents] = $this->attachments->open($conversation, $entry->row === null ? AttachmentEntry::fromRow($row) : $entry);
        } catch (AttachmentUnavailable $unavailable) {
            return [null, null, 'The photo could not be copied onto the ticket: '.$unavailable->getMessage()];
        }

        if (! in_array((string) $stored->mime_type, AttachmentTypes::IMAGE_MIMES, true)) {
            return [null, null, 'Only photos are copied onto a ticket; this file stays in the conversation and the ticket names it.'];
        }

        $bytes = $contents ?? AttachmentStorage::disk()->get((string) $stored->path);

        if (! is_string($bytes) || $bytes === '') {
            return [null, null, 'The photo could not be copied onto the ticket: it is no longer kept here.'];
        }

        return [$bytes, (string) $stored->mime_type, null];
    }

    /**
     * Into the task's own photos, on the disk task photos are kept on.
     */
    private function keepPhoto(Task $task, string $bytes, string $mime, string $name, User $by, ?AttachmentReading $reading): void
    {
        $disk = (string) config('filesystems.default', 'local');
        $extension = array_search($mime, AttachmentTypes::SERVED, true) ?: 'jpg';
        $path = sprintf('organizations/%s/tasks/%s/%s.%s', $task->organization_id, $task->getKey(), Str::random(40), $extension);

        if (! Storage::disk($disk)->put($path, $bytes)) {
            return;
        }

        TaskPhoto::query()->create([
            'organization_id' => $task->organization_id,
            'task_id' => $task->getKey(),
            'disk' => $disk,
            'path' => $path,
            'mime_type' => $mime,
            'size_bytes' => strlen($bytes),
            'caption' => Str::limit('From the guest conversation: '.$name, 250),
            'stage' => $reading?->category === AIAttachmentReading::DAMAGE ? 'damage' : null,
            'uploaded_by_id' => $by->getKey(),
        ]);
    }

    private function hasPhoto(AttachmentTask $link): bool
    {
        return TaskPhoto::query()->where('task_id', $link->task_id)->exists();
    }
}
