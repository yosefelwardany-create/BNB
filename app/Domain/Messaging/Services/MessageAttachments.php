<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Integrations\Contracts\CarriesMessageFiles;
use App\Domain\Integrations\Contracts\ChannelAdapterInterface;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Messaging\Exceptions\AttachmentUnavailable;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Support\AttachmentEntry;
use App\Domain\Messaging\Support\AttachmentLines;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Messaging\Support\AttachmentTypes;
use App\Domain\Users\Models\User;
use App\Domain\WhatsApp\Services\WhatsAppMedia;
use App\Domain\WhatsApp\Support\WhatsApp;
use Carbon\CarbonImmutable;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Photos and files on messages: listing them, keeping them, sending them.
 *
 * ## Where a file comes from
 *
 * A guest's arrives as a link under the channel's API, which only the
 * connection's key opens. It is recorded as a row when the message is
 * imported, and read through the adapter the first time somebody opens it;
 * the copy is then kept on the private disk, so the channel is asked once.
 * Messages imported before rows existed carry the links only as
 * `Attachment:` lines in their words ({@see AttachmentLines}); they are
 * listed from those, and get a row when first opened.
 *
 * A person's is uploaded from the composer before the message is sent, kept
 * on the private disk at once, and linked to the message the send writes.
 *
 * ## What it never does
 *
 * Hand a browser the channel's link, the connection's key, or a storage
 * address. Everything is served by the inbox's endpoint after its checks.
 */
class MessageAttachments
{
    /** Below this a photo is its own thumbnail. */
    private const THUMBNAIL_FROM_BYTES = 200 * 1024;

    private const THUMBNAIL_EDGE = 640;

    public function __construct(private readonly ChannelAdapterRegistry $adapters) {}

    /**
     * A message's photos and files, in order: its lines (as their rows, once
     * there are), then what was attached here.
     *
     * @return list<AttachmentEntry>
     */
    public function entries(Message $message): array
    {
        /** @var Collection<int, MessageAttachment> $rows */
        $rows = $message->relationLoaded('files') ? $message->files : $message->files()->get();
        $links = AttachmentLines::appliesTo($message->channel, (bool) $message->is_internal_note)
            ? AttachmentLines::split((string) $message->body)['links']
            : [];

        $entries = [];
        $used = [];

        foreach ($links as $index => $link) {
            $row = $rows->first(fn (MessageAttachment $file): bool => $file->external_reference === $link && ! in_array($file->getKey(), $used, true));

            if ($row !== null) {
                $used[] = $row->getKey();
                $entries[] = AttachmentEntry::fromRow($row);
            } else {
                $entries[] = AttachmentEntry::fromLink($message, $index, $link);
            }
        }

        foreach ($rows as $row) {
            // A row for one of the lines is already listed; a second for the
            // same line (two people opening it at once) is not listed twice.
            if (in_array($row->getKey(), $used, true)
                || ($row->source === MessageAttachment::SOURCE_CHANNEL && in_array($row->external_reference, $links, true))) {
                continue;
            }

            $entries[] = AttachmentEntry::fromRow($row);
        }

        return $entries;
    }

    /**
     * One photo or file in a conversation, by the id the API gave it: a row's
     * id, or "<message id>-<n>" for a line not opened yet.
     */
    public function find(Conversation $conversation, string $key): ?AttachmentEntry
    {
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $key) === 1) {
            $row = MessageAttachment::query()
                ->where('conversation_id', $conversation->getKey())
                ->whereKey($key)
                ->first();

            return $row === null ? null : AttachmentEntry::fromRow($row);
        }

        if (preg_match('/^([0-9A-HJKMNP-TV-Z]{26})-(\d{1,3})$/i', $key, $match) !== 1) {
            return null;
        }

        $message = Message::query()
            ->where('conversation_id', $conversation->getKey())
            ->whereKey($match[1])
            ->first();

        if ($message === null) {
            return null;
        }

        // Opened since the list was drawn, the line has a row now: the same
        // file, found by its link.
        $link = AttachmentLines::appliesTo($message->channel, (bool) $message->is_internal_note)
            ? (AttachmentLines::split((string) $message->body)['links'][(int) $match[2]] ?? null)
            : null;

        foreach ($this->entries($message) as $entry) {
            if ($entry->key === $key || ($link !== null && $entry->row !== null && $entry->reference === $link)) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * A stored copy of the file, fetching a guest's from the channel the
     * first time. Returns the row and, when it could not be kept (storage not
     * set up), the bytes for this one answer.
     *
     * @return array{0: MessageAttachment, 1: ?string}
     *
     * @throws AttachmentUnavailable
     */
    public function open(Conversation $conversation, AttachmentEntry $entry): array
    {
        if ($entry->row !== null && $entry->row->isStored()) {
            if (AttachmentStorage::stillHas((string) $entry->row->path)) {
                return [$entry->row, null];
            }

            // Kept on the server's own disk, which a deploy has replaced: the
            // row stops claiming a copy, and the channel's is read again.
            $entry->row->forceFill(['disk' => null, 'path' => null, 'thumbnail_path' => null])->save();
        }

        $reference = $entry->row?->external_reference ?? $entry->reference;

        if ($reference === null) {
            if ($entry->row?->source === MessageAttachment::SOURCE_UPLOAD) {
                throw new AttachmentUnavailable(AttachmentStorage::LOST_IN_DEPLOY, gone: true);
            }

            throw new AttachmentUnavailable('This file is no longer kept here.');
        }

        [$adapter, $account] = $this->channelOf($conversation);

        if (! $adapter->opensAttachment($account, $reference)) {
            throw new AttachmentUnavailable('This file is on the channel and cannot be opened from here. Open it on the channel itself.');
        }

        try {
            $file = $adapter->fetchAttachment($account, $reference);
        } catch (RuntimeException $exception) {
            throw new AttachmentUnavailable(
                $exception->getMessage(),
                property_exists($exception, 'retryable') && $exception->retryable === true,
            );
        }

        $contents = $file['contents'];
        $sniffed = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        $name = $entry->row?->name ?? $file['name'] ?? $entry->name;
        $mime = AttachmentTypes::servedType(is_string($sniffed) ? $sniffed : $file['mime_type'], $name);
        $name ??= $this->defaultName($mime);

        $row = $entry->row ?? $this->rowForLine($conversation, $entry, $reference);

        $row->fill([
            'kind' => AttachmentTypes::kindOf($mime, $name),
            'name' => $row->name ?? $name,
            'mime_type' => $mime,
            'size_bytes' => strlen($contents),
            'fetched_at' => CarbonImmutable::now(),
        ]);

        $kept = false;

        if (AttachmentStorage::problem() === null) {
            $path = AttachmentStorage::newPath((string) $conversation->organization_id, (string) $conversation->getKey());

            if (AttachmentStorage::disk()->put($path, $contents)) {
                $row->forceFill(['disk' => AttachmentStorage::DISK, 'path' => $path]);
                $kept = true;
            }
        }

        $row->save();

        return [$row, $kept ? null : $contents];
    }

    /**
     * A small copy of a stored photo for a thumbnail, made once and kept
     * beside it. Null when the photo is small enough to be its own, or
     * cannot be read as a picture here.
     */
    public function thumbnail(MessageAttachment $row): ?string
    {
        if ($row->kind !== MessageAttachment::KIND_IMAGE || ! $row->isStored()
            || ($row->size_bytes !== null && $row->size_bytes < self::THUMBNAIL_FROM_BYTES)
            || ! function_exists('imagecreatefromstring')) {
            return null;
        }

        $disk = AttachmentStorage::disk();

        if ($row->thumbnail_path !== null && $disk->exists($row->thumbnail_path)) {
            return $row->thumbnail_path;
        }

        try {
            $source = @imagecreatefromstring((string) $disk->get((string) $row->path));

            if ($source === false) {
                return null;
            }

            $width = imagesx($source);
            $height = imagesy($source);
            $scale = min(1, self::THUMBNAIL_EDGE / max($width, $height, 1));
            $thumb = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));

            // A transparent PNG on white, as the thread's light bubble shows it.
            imagefill($thumb, 0, 0, (int) imagecolorallocate($thumb, 255, 255, 255));
            imagecopyresampled($thumb, $source, 0, 0, 0, 0, imagesx($thumb), imagesy($thumb), $width, $height);

            ob_start();
            imagejpeg($thumb, null, 80);
            $bytes = (string) ob_get_clean();
        } catch (Throwable) {
            return null;
        }

        $path = $row->path.'-thumb';

        if (! $disk->put($path, $bytes)) {
            return null;
        }

        $row->forceFill(['thumbnail_path' => $path])->save();

        return $path;
    }

    /**
     * A file a person attached in the composer, kept at once and waiting for
     * the send that carries it.
     *
     * @throws ValidationException
     * @throws AttachmentUnavailable
     */
    public function upload(Conversation $conversation, UploadedFile $file, ?User $user): MessageAttachment
    {
        $problem = AttachmentStorage::problem();

        if ($problem !== null) {
            throw new AttachmentUnavailable($problem);
        }

        $name = $this->cleanName($file->getClientOriginalName());
        $extension = AttachmentTypes::extensionOf($name);
        // What the bytes are, read from them: never the name or the type the
        // browser claimed.
        $real = $file->getRealPath();
        $sniffed = is_string($real) && $real !== '' ? (new finfo(FILEINFO_MIME_TYPE))->file($real) : false;
        $sniffed = is_string($sniffed) ? $sniffed : null;

        if (! AttachmentTypes::allowsUpload($extension, $sniffed)) {
            throw ValidationException::withMessages(['file' => sprintf(
                '%s is not a file that can be attached. Attach photos (JPEG, PNG, GIF, WebP, HEIC), PDFs or office documents.',
                $name,
            )]);
        }

        $waiting = MessageAttachment::query()
            ->where('conversation_id', $conversation->getKey())
            ->whereNull('message_id')
            ->where('uploaded_by_id', $user?->getKey())
            ->count();

        if ($waiting >= AttachmentTypes::MAX_FILES) {
            throw ValidationException::withMessages(['file' => sprintf('A message can carry up to %d files. Send or remove one first.', AttachmentTypes::MAX_FILES)]);
        }

        $path = AttachmentStorage::newPath((string) $conversation->organization_id, (string) $conversation->getKey());

        if (AttachmentStorage::disk()->putFileAs(dirname($path), $file, basename($path)) === false) {
            throw new AttachmentUnavailable('The file could not be kept just now. Try again in a moment.', true);
        }

        $mime = AttachmentTypes::servedType($sniffed, $name);

        $row = MessageAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->getKey(),
            'uploaded_by_id' => $user?->getKey(),
            'source' => MessageAttachment::SOURCE_UPLOAD,
            'kind' => AttachmentTypes::kindOf($mime, $name),
            'name' => $name,
            'mime_type' => $mime,
            'size_bytes' => $file->getSize(),
            'disk' => AttachmentStorage::DISK,
            'path' => $path,
        ]);

        // What the agent saw in it, read in the background.
        app(AttachmentReadings::class)->queueArrived($row);

        return $row;
    }

    /**
     * The row for a photo or file, making one for a line nobody has opened
     * yet (without reading it from the channel), so something can be kept
     * about it: what the agent saw, the ticket raised from it.
     */
    public function rowFor(Conversation $conversation, AttachmentEntry $entry): ?MessageAttachment
    {
        if ($entry->row !== null) {
            return $entry->row;
        }

        if ($entry->reference === null || $entry->messageId === null) {
            return null;
        }

        return $this->rowForLine($conversation, $entry, $entry->reference);
    }

    /**
     * The uploads a send names, still waiting in this conversation, in the
     * order named.
     *
     * @param  list<string>  $ids
     * @return Collection<int, MessageAttachment>
     *
     * @throws ValidationException
     */
    public function waiting(Conversation $conversation, array $ids): Collection
    {
        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return collect();
        }

        if (count($ids) > AttachmentTypes::MAX_FILES) {
            throw ValidationException::withMessages(['attachment_ids' => sprintf('A message can carry up to %d files.', AttachmentTypes::MAX_FILES)]);
        }

        $rows = MessageAttachment::query()
            ->where('conversation_id', $conversation->getKey())
            ->where('source', MessageAttachment::SOURCE_UPLOAD)
            ->whereNull('message_id')
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        if ($rows->count() !== count($ids)) {
            throw ValidationException::withMessages(['attachment_ids' => 'One of those files is no longer waiting to be sent: it was sent already, removed, or belongs to another conversation. Attach it again.']);
        }

        // Waiting on the server's own disk through a deploy, which replaced
        // it: refused now, rather than sent to the guest as an empty file.
        foreach ($rows as $row) {
            if (! $row->isStored() || ! AttachmentStorage::stillHas((string) $row->path)) {
                throw ValidationException::withMessages(['attachment_ids' => sprintf(
                    '%s was lost when the server was replaced by a deploy, so nothing was sent. Attach it again.',
                    $row->name ?? 'A file',
                )]);
            }
        }

        return collect($ids)->map(fn (string $id): MessageAttachment => $rows[$id])->values();
    }

    /**
     * Put waiting uploads on the message that carries them.
     *
     * @param  Collection<int, MessageAttachment>  $files
     */
    public function attach(Message $message, Collection $files): void
    {
        foreach ($files->values() as $position => $file) {
            $file->forceFill(['message_id' => $message->getKey(), 'position' => $position])->save();
        }

        $message->setRelation('files', $files->values());
    }

    /**
     * A guest's files, recorded with the message the channel brought.
     *
     * @param  list<array<string, mixed>>  $files  as an adapter gives them
     */
    public function recordFromChannel(Message $message, array $files): void
    {
        $existing = $message->files()->pluck('external_reference')->all();
        $rows = [];

        foreach (array_values($files) as $position => $file) {
            $reference = $file['reference'] ?? null;

            if (! is_string($reference) || $reference === '' || in_array($reference, $existing, true)) {
                continue;
            }

            $name = is_string($file['name'] ?? null) && $file['name'] !== '' ? $this->cleanName($file['name']) : AttachmentLines::nameFromLink($reference);
            $mime = is_string($file['mime_type'] ?? null) ? mb_strtolower($file['mime_type']) : null;

            $rows[] = MessageAttachment::query()->create([
                'organization_id' => $message->organization_id,
                'conversation_id' => $message->conversation_id,
                'message_id' => $message->getKey(),
                'source' => MessageAttachment::SOURCE_CHANNEL,
                'kind' => AttachmentTypes::kindOf($mime, $name),
                'name' => $name,
                'mime_type' => $mime,
                'size_bytes' => is_int($file['size'] ?? null) ? $file['size'] : null,
                'position' => $position,
                'external_reference' => $reference,
            ]);
        }

        if ($rows !== []) {
            $message->setRelation('files', $message->files()->get());

            // What the agent saw in each, read in the background, for a file
            // that arrived after go-live; history is never read on its own.
            foreach ($rows as $row) {
                $row->setRelation('message', $message);
                app(AttachmentReadings::class)->queueArrived($row);
            }
        }
    }

    /**
     * A message's files as a transport carries them: the bytes read only
     * when the transport sends them.
     *
     * @return list<array{id: string, name: string, mime_type: string, size: ?int, contents: \Closure(): string}>
     */
    public function outbound(Message $message): array
    {
        $message->loadMissing('files');

        return $message->files
            ->filter(fn (MessageAttachment $file): bool => $file->source === MessageAttachment::SOURCE_UPLOAD && $file->isStored())
            ->map(fn (MessageAttachment $file): array => [
                'id' => (string) $file->getKey(),
                'name' => (string) $file->name,
                'mime_type' => (string) ($file->mime_type ?? 'application/octet-stream'),
                'size' => $file->size_bytes,
                'contents' => fn (): string => (string) AttachmentStorage::disk()->get((string) $file->path),
            ])
            ->values()
            ->all();
    }

    /**
     * What the channel did with each file, onto its row: its ids there, or
     * why it did not pass it on.
     *
     * @param  array<string, array<string, mixed>>  $outcomes  by attachment id
     */
    public function recordDelivery(Message $message, array $outcomes): void
    {
        foreach ($outcomes as $id => $outcome) {
            MessageAttachment::query()
                ->where('message_id', $message->getKey())
                ->whereKey((string) $id)
                ->update(array_filter([
                    'external_id' => is_string($outcome['external_id'] ?? null) ? $outcome['external_id'] : null,
                    'external_message_id' => is_string($outcome['external_message_id'] ?? null) ? $outcome['external_message_id'] : null,
                    'failure_reason' => is_string($outcome['failure_reason'] ?? null) ? $outcome['failure_reason'] : null,
                ], static fn (mixed $value): bool => $value !== null));
        }
    }

    /**
     * Where the channel keeps a file sent from here, as the pull that brings
     * it back says, so it is read from there if this server's copy is lost.
     * Only fills a file that has no channel link yet.
     *
     * @param  list<array<string, mixed>>  $files  as an adapter gives them
     */
    public function rememberChannelCopy(ChannelAccount $account, string $externalMessageId, array $files): void
    {
        $references = array_values(array_filter(
            array_map(static fn (array $file): mixed => $file['reference'] ?? null, $files),
            static fn (mixed $reference): bool => is_string($reference) && $reference !== '',
        ));

        if ($references === []) {
            return;
        }

        MessageAttachment::query()
            ->where('external_message_id', $externalMessageId)
            ->where('source', MessageAttachment::SOURCE_UPLOAD)
            ->whereNull('external_reference')
            ->whereHas('conversation', fn ($query) => $query->where('channel_account_id', $account->getKey()))
            ->orderBy('position')
            ->get()
            ->each(function (MessageAttachment $file, int $index) use ($references): void {
                // Each file travels as its own message: one link for one file.
                if (isset($references[$index])) {
                    $file->forceFill(['external_reference' => $references[$index]])->save();
                }
            });
    }

    /**
     * Whether the channel message with this id is one of the files sent from
     * here, so its copy on the next pull is not taken for a new message.
     */
    public function isSentFromHere(ChannelAccount $account, string $externalMessageId): bool
    {
        return MessageAttachment::query()
            ->where('external_message_id', $externalMessageId)
            ->whereHas('conversation', fn ($query) => $query->where('channel_account_id', $account->getKey()))
            ->exists();
    }

    /** Remove an upload that was never sent, and its file. */
    public function discard(MessageAttachment $file): void
    {
        $this->deleteFiles($file);
        $file->delete();
    }

    /**
     * Uploads left in a composer and never sent: removed after a day, so a
     * guest's passport attached and then thought better of is not kept.
     */
    public function prune(CarbonImmutable $before): int
    {
        $count = 0;

        MessageAttachment::query()
            ->withoutGlobalScopes()
            ->whereNull('message_id')
            ->where('source', MessageAttachment::SOURCE_UPLOAD)
            ->where('created_at', '<', $before)
            ->orderBy('id')
            ->each(function (MessageAttachment $file) use (&$count): void {
                $this->deleteFiles($file);
                $file->delete();
                $count++;
            });

        return $count;
    }

    /**
     * What this conversation's composer may attach: to a reply (only through
     * a transport that carries files, and only its types) and to a note.
     *
     * @return array{reply: array{allowed: bool, reason: ?string, types: list<string>}, note: array{allowed: bool, reason: ?string, types: list<string>}, max_files: int, max_bytes: int, notice: ?string}
     */
    public function support(Conversation $conversation): array
    {
        $everything = array_values(array_unique(array_values(AttachmentTypes::SERVED)));
        $problem = AttachmentStorage::problem();
        $reply = ['allowed' => true, 'reason' => null, 'types' => $everything];
        $channelKeepsSentFiles = false;

        if ($problem !== null) {
            $reply = ['allowed' => false, 'reason' => $problem, 'types' => []];
        } elseif ($conversation->channel === WhatsApp::CHANNEL) {
            // Photos and documents, each sent as a WhatsApp message of its own.
            $reply['types'] = WhatsAppMedia::TYPES;
        } elseif ($conversation->channel !== null && $conversation->external_thread_id !== null) {
            $adapter = $this->adapters->has($conversation->channel) ? $this->adapters->make($conversation->channel) : null;

            if ($adapter instanceof CarriesMessageFiles && $adapter->supports(ChannelAdapterInterface::CAPABILITY_MESSAGE_ATTACHMENTS)) {
                $reply['types'] = $adapter->attachmentTypes();
                $channelKeepsSentFiles = true;
            } else {
                $name = $adapter?->displayName() ?? $conversation->channel;
                $reply = [
                    'allowed' => false,
                    'reason' => sprintf(
                        '%s does not carry files in a reply, so a photo or document cannot reach this guest from here. Attach it to an internal note for your team, or send it on %s itself.',
                        $name,
                        $name,
                    ),
                    'types' => [],
                ];
            }
        }

        return [
            'reply' => $reply,
            'note' => $problem === null
                ? ['allowed' => true, 'reason' => null, 'types' => $everything]
                : ['allowed' => false, 'reason' => $problem, 'types' => []],
            'max_files' => AttachmentTypes::MAX_FILES,
            'max_bytes' => AttachmentTypes::MAX_BYTES,
            'notice' => AttachmentStorage::notice($channelKeepsSentFiles),
        ];
    }

    /**
     * The adapter and connection a conversation's files are read through.
     *
     * @return array{0: CarriesMessageFiles, 1: ChannelAccount}
     *
     * @throws AttachmentUnavailable
     */
    private function channelOf(Conversation $conversation): array
    {
        $account = $conversation->channel_account_id !== null
            ? ChannelAccount::query()->find($conversation->channel_account_id)
            : ($conversation->channel === null ? null : ChannelAccount::query()->connected()->forChannel($conversation->channel)->first());

        if ($account === null) {
            throw new AttachmentUnavailable('The channel connection this file came through is gone, so it cannot be opened here.');
        }

        $adapter = match (true) {
            // A WhatsApp file is read from Meta by its media id.
            $account->channel === WhatsApp::CHANNEL => app(WhatsAppMedia::class),
            $this->adapters->has($account->channel) => $this->adapters->make($account->channel),
            default => null,
        };

        if (! $adapter instanceof CarriesMessageFiles) {
            throw new AttachmentUnavailable('This channel\'s files cannot be opened from here. Open it on the channel itself.');
        }

        return [$adapter, $account];
    }

    /**
     * The row for one of a message's lines, made the first time it is
     * opened: under a lock on the message, so two people opening it at once
     * make one.
     */
    private function rowForLine(Conversation $conversation, AttachmentEntry $entry, string $reference): MessageAttachment
    {
        return DB::transaction(function () use ($conversation, $entry, $reference): MessageAttachment {
            Message::query()->whereKey($entry->messageId)->lockForUpdate()->first();

            return MessageAttachment::query()
                ->where('message_id', $entry->messageId)
                ->where('external_reference', $reference)
                ->first()
                ?? MessageAttachment::query()->create([
                    'organization_id' => $conversation->organization_id,
                    'conversation_id' => $conversation->getKey(),
                    'message_id' => $entry->messageId,
                    'source' => MessageAttachment::SOURCE_CHANNEL,
                    'kind' => $entry->kind,
                    'name' => $entry->name,
                    'position' => $entry->position,
                    'external_reference' => $reference,
                ]);
        });
    }

    private function deleteFiles(MessageAttachment $file): void
    {
        if (! $file->isStored()) {
            return;
        }

        $disk = AttachmentStorage::disk();
        $disk->delete((string) $file->path);

        if ($file->thumbnail_path !== null) {
            $disk->delete($file->thumbnail_path);
        }
    }

    /**
     * A file name fit to show and to send: no folders, no control
     * characters, not longer than a line.
     */
    private function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $name));

        if ($name === '' || $name === '.' || $name === '..') {
            return 'file';
        }

        if (mb_strlen($name) > 150) {
            $extension = AttachmentTypes::extensionOf($name);
            $name = mb_substr($name, 0, 140).($extension === null ? '' : '.'.$extension);
        }

        return $name;
    }

    private function defaultName(string $mime): string
    {
        $extension = array_search($mime, AttachmentTypes::SERVED, true);

        return $extension === false ? 'attachment' : (str_starts_with($mime, 'image/') ? 'photo' : 'attachment').'.'.$extension;
    }
}
