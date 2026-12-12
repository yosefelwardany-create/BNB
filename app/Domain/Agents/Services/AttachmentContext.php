<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\DataObjects\ThreadFiles;
use App\Domain\Channels\Support\GoLive;
use App\Domain\Documents\Models\Document;
use App\Domain\Guests\Models\Guest;
use App\Domain\Integrations\DataObjects\AIAttachment;
use App\Domain\Integrations\Support\AttachmentBlocks;
use App\Domain\Messaging\Exceptions\AttachmentUnavailable;
use App\Domain\Messaging\Models\AttachmentReading;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\MessageAttachments;
use App\Domain\Messaging\Support\AttachmentEntry;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Messaging\Support\AttachmentTypes;
use App\Domain\Properties\Models\Unit;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The photos and files the agent is shown with a conversation.
 *
 * Gathered from the same window of messages the agent reads, in the same
 * order, so each file goes with the message it came with. The newest
 * pictures and PDFs go whole (within {@see AttachmentBlocks}'s limits); every
 * other file goes as what an earlier reading saw, or by name. A file on a
 * message from before go-live is history: never sent whole, only its reading
 * if a person asked for one.
 *
 * Internal notes are not in the window, so neither are their files: a
 * passport the team shared among themselves is not shown to the agent that
 * answers the guest.
 *
 * Nothing here calls a model. It runs where the agent runs, in a queued job
 * or in an explicit request to the agent, never when a thread is listed or
 * opened.
 */
class AttachmentContext
{
    /** How many of the booking's own files are considered, newest first. */
    private const BOOKING_FILES = 4;

    /** How many of a guest's recent messages a manager's chat looks through. */
    private const OPERATOR_MESSAGES = 20;

    private ?CarbonImmutable $goLive = null;

    public function __construct(
        private readonly MessageAttachments $attachments,
        private readonly PhotoTriage $triage,
    ) {}

    /**
     * The files on these messages, and what the agent is told about the
     * newest guest message's photos.
     *
     * @param  list<string>  $messageIds  in the order the agent is shown them; the last is the one being answered
     * @param  bool  $fetch  read a guest's file from the channel if no copy is kept here yet (queued work only)
     * @param  bool  $bookingFiles  add the booking's and unit's own files a guest may see
     */
    public function forThread(Conversation $conversation, array $messageIds, bool $fetch = true, bool $bookingFiles = true): ThreadFiles
    {
        if ($messageIds === []) {
            return new ThreadFiles;
        }

        $messages = Message::query()
            ->where('conversation_id', $conversation->getKey())
            ->whereIn('id', $messageIds)
            ->with('files')
            ->get()
            ->keyBy(fn (Message $message): string => (string) $message->getKey());

        $ordered = [];

        foreach ($messageIds as $turn => $id) {
            if (isset($messages[$id])) {
                $ordered[$turn] = $messages[$id];
            }
        }

        $files = $this->collect($conversation, $ordered, $fetch, withTurns: true);

        $latest = $messages[end($messageIds)] ?? null;
        $guidance = null;

        if ($latest !== null && $latest->direction === Message::INBOUND && $this->isCurrent($latest)) {
            $conversation->loadMissing(['property', 'reservation.property']);
            $readings = AttachmentReading::query()
                ->where('message_id', $latest->getKey())
                ->where('status', AttachmentReading::STATUS_READ)
                ->get()
                ->all();

            $guidance = $this->triage->guidance($readings, $conversation->property ?? $conversation->reservation?->property);
        }

        // The booking's and the unit's own files, where a guest may see them.
        if ($bookingFiles) {
            $conversation->loadMissing('reservation');
        }

        $booking = ! $bookingFiles || $conversation->reservation === null ? [] : $this->documents($conversation->reservation, guestFacing: true);

        return new ThreadFiles([...$booking, ...$files], $guidance);
    }

    /**
     * What a manager's chat about a booking is shown: the files in its guest
     * conversations (kept copies only, nothing fetched from a channel) and
     * the files on the booking and its unit.
     *
     * @return list<AIAttachment>
     */
    public function forReservation(Reservation $reservation): array
    {
        $conversations = Conversation::query()
            ->where('reservation_id', $reservation->getKey())
            ->where('participant_type', 'guest')
            ->get();

        return [...$this->documents($reservation, guestFacing: false), ...$this->recent($conversations)];
    }

    /**
     * What a manager's chat about a guest is shown: what earlier readings saw
     * in the files in their recent conversations, on the properties this
     * person may see. Never the files themselves: that chat keeps the guest's
     * contact details out of the prompt, and a screenshot cannot be scrubbed.
     *
     * @param  list<string>|null  $restricted  the properties a restricted member may see; null for all
     * @return list<AIAttachment>
     */
    public function forGuest(Guest $guest, ?array $restricted = null): array
    {
        $conversations = Conversation::query()
            ->where('guest_id', $guest->getKey())
            ->where('participant_type', 'guest')
            ->when($restricted !== null, fn ($query) => $query->whereIn('property_id', $restricted))
            ->get();

        return $this->recent($conversations, withBytes: false);
    }

    /**
     * @param  Collection<int, Conversation>  $conversations
     * @return list<AIAttachment>
     */
    private function recent(Collection $conversations, bool $withBytes = true): array
    {
        if ($conversations->isEmpty()) {
            return [];
        }

        $messages = Message::query()
            ->whereIn('conversation_id', $conversations->modelKeys())
            ->where('is_internal_note', false)
            ->where('direction', '!=', Message::INTERNAL)
            ->whereHas('files')
            ->with('files')
            ->orderByRaw('COALESCE(sent_at, created_at) DESC')
            ->orderByDesc('id')
            ->limit(self::OPERATOR_MESSAGES)
            ->get()
            ->reverse()
            ->values();

        $byConversation = $conversations->keyBy(fn (Conversation $conversation): string => (string) $conversation->getKey());
        $files = [];

        foreach ($messages->groupBy('conversation_id') as $conversationId => $group) {
            $conversation = $byConversation[(string) $conversationId] ?? null;

            if ($conversation !== null) {
                $files = [...$files, ...$this->collect($conversation, $group->values()->all(), fetch: false, withTurns: false, withBytes: $withBytes)];
            }
        }

        return $files;
    }

    /**
     * @param  array<int, Message>  $messages  by the turn each is in the transcript
     * @return list<AIAttachment>
     */
    private function collect(Conversation $conversation, array $messages, bool $fetch, bool $withTurns, bool $withBytes = true): array
    {
        $entries = [];

        foreach ($messages as $turn => $message) {
            foreach ($this->attachments->entries($message) as $entry) {
                $entries[] = [$turn, $entry, $message];
            }
        }

        if ($entries === []) {
            return [];
        }

        $rowIds = array_values(array_filter(array_map(
            static fn (array $item): ?string => $item[1]->row?->getKey(),
            $entries,
        )));

        $readings = $rowIds === [] ? collect() : AttachmentReading::query()
            ->whereIn('message_attachment_id', $rowIds)
            ->get()
            ->keyBy('message_attachment_id');

        $images = 0;
        $pdfs = 0;
        $files = [];
        // The message the newest files came with: those go as themselves.
        // Older ones already read go as what was read, which is most of what
        // a photo is worth to a later reply and a fraction of the tokens.
        $newest = $entries[count($entries) - 1][2]->getKey();

        // Newest first, so the bytes fetched are the ones the request keeps.
        for ($index = count($entries) - 1; $index >= 0; $index--) {
            /** @var AttachmentEntry $entry */
            [$turn, $entry, $message] = $entries[$index];

            $mime = $entry->mimeType ?? (AttachmentTypes::SERVED[AttachmentTypes::extensionOf($entry->name) ?? ''] ?? null);
            $image = in_array(mb_strtolower((string) $mime), AttachmentTypes::IMAGE_MIMES, true);
            $pdf = $mime === 'application/pdf';
            $textual = in_array($mime, ['text/plain', 'text/csv', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'], true);

            $reading = $entry->row === null ? null : ($readings[$entry->row->getKey()] ?? null);
            $readEarlier = $message->getKey() !== $newest && $reading !== null && $reading->isRead()
                && trim((string) $reading->summary) !== '';

            $wanted = $withBytes && $this->isCurrent($message) && ! $readEarlier
                && (($image && $images < AttachmentBlocks::MAX_IMAGES) || ($pdf && $pdfs < AttachmentBlocks::MAX_PDFS) || $textual);

            $bytes = $wanted ? $this->bytes($conversation, $entry, $fetch) : null;

            if ($bytes !== null) {
                $images += $image ? 1 : 0;
                $pdfs += $pdf ? 1 : 0;
            }

            $files[$index] = new AIAttachment(
                id: $entry->key,
                origin: $message->direction === Message::INBOUND ? AIAttachment::ORIGIN_GUEST : AIAttachment::ORIGIN_STAFF,
                filename: $entry->name ?? ($image ? 'photo' : 'attachment'),
                mediaType: $mime,
                bytes: $bytes,
                text: $reading?->asText(),
                turn: $withTurns ? $turn : null,
                note: match (true) {
                    $bytes !== null => null,
                    $readEarlier => 'sent earlier in the conversation',
                    $wanted => 'it could not be fetched just now',
                    ! $this->isCurrent($message) => 'it was sent before the agent went live and is not read automatically',
                    default => null,
                },
            );
        }

        ksort($files);

        return array_values($files);
    }

    /**
     * The booking's and its unit's own files: never an identity document or
     * one marked as holding personal data, and for a guest's agent only what
     * the guest may see.
     *
     * @return list<AIAttachment>
     */
    private function documents(Reservation $reservation, bool $guestFacing): array
    {
        $documents = Document::query()
            ->where(function ($query) use ($reservation): void {
                $query->where(fn ($q) => $q->where('documentable_type', $reservation->getMorphClass())->where('documentable_id', $reservation->getKey()));

                if ($reservation->unit_id !== null) {
                    $query->orWhere(fn ($q) => $q->where('documentable_type', (new Unit)->getMorphClass())->where('documentable_id', $reservation->unit_id));
                }
            })
            ->where('kind', '!=', Document::IDENTIFICATION)
            ->where('contains_personal_data', false)
            ->when($guestFacing, fn ($query) => $query->where('is_guest_visible', true))
            ->latest()
            ->limit(self::BOOKING_FILES)
            ->get()
            ->reverse()
            ->values();

        return $documents->map(function (Document $document): AIAttachment {
            $readable = in_array($document->mime_type, [...AttachmentTypes::IMAGE_MIMES, 'application/pdf', 'text/plain', 'text/csv'], true)
                && ($document->size_bytes === null || $document->size_bytes <= AttachmentBlocks::MAX_PDF_BYTES);
            $bytes = null;

            if ($readable) {
                try {
                    $bytes = Storage::disk((string) $document->disk)->get((string) $document->path);
                } catch (Throwable) {
                    $bytes = null;
                }
            }

            return new AIAttachment(
                id: (string) $document->getKey(),
                origin: $document->documentable_type === 'unit' ? AIAttachment::ORIGIN_UNIT : AIAttachment::ORIGIN_RESERVATION,
                filename: (string) $document->name,
                mediaType: $document->mime_type,
                bytes: is_string($bytes) && $bytes !== '' ? $bytes : null,
                text: $document->description,
            );
        })->all();
    }

    /**
     * A kept copy's bytes, or the channel's when allowed; null when neither
     * can be had.
     */
    private function bytes(Conversation $conversation, AttachmentEntry $entry, bool $fetch): ?string
    {
        $row = $entry->row;

        if ($row !== null && $row->size_bytes !== null && $row->size_bytes > AttachmentTypes::MAX_FETCH_BYTES) {
            return null;
        }

        try {
            if ($row !== null && $row->isStored() && AttachmentStorage::stillHas((string) $row->path)) {
                $bytes = AttachmentStorage::disk()->get((string) $row->path);

                return is_string($bytes) && $bytes !== '' ? $bytes : null;
            }

            if (! $fetch) {
                return null;
            }

            [$stored, $contents] = $this->attachments->open($conversation, $entry);
            $bytes = $contents ?? AttachmentStorage::disk()->get((string) $stored->path);

            return is_string($bytes) && $bytes !== '' ? $bytes : null;
        } catch (AttachmentUnavailable) {
            return null;
        } catch (Throwable) {
            return null;
        }
    }

    /** Written after go-live: a file on it may be read. */
    private function isCurrent(Message $message): bool
    {
        $at = $message->sent_at ?? $message->created_at;

        return $at !== null && CarbonImmutable::instance($at)->greaterThanOrEqualTo($this->goLive());
    }

    private function goLive(): CarbonImmutable
    {
        return $this->goLive ??= GoLive::at();
    }
}
