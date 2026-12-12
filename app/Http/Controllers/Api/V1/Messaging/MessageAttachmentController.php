<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Messaging\Exceptions\AttachmentUnavailable;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Services\MessageAttachments;
use App\Domain\Messaging\Support\AttachmentEntry;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Messaging\Support\AttachmentTypes;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response as BaseResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Photos and files on a conversation's messages: the one way to read them,
 * and the composer's uploads.
 *
 * Every read goes through here, after the same checks as opening the
 * conversation: the organisation (the route finds conversations in the
 * person's own account only), `messages.view`, and the person's properties.
 * Nothing about a file has a link of its own — not the channel's, which
 * needs the connection's key, and not the storage's, which is private — so
 * a passport a guest sent cannot be opened by anybody this does not let in.
 *
 * The answer is never cached by anything shared (`private, no-store`), is
 * not sniffed into something else (`nosniff`), and is a download unless it
 * is a photo or a PDF.
 */
class MessageAttachmentController extends Controller
{
    public function __construct(private readonly MessageAttachments $attachments) {}

    /**
     * Keep a file the composer attached, ready for the send that carries it.
     */
    public function store(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('send', $conversation);

        $request->validate([
            'file' => ['required', 'file', 'max:'.intdiv(AttachmentTypes::MAX_BYTES, 1024)],
        ], [
            'file.max' => sprintf('Files can be up to %d MB each.', intdiv(AttachmentTypes::MAX_BYTES, 1024 * 1024)),
            'file.uploaded' => sprintf('The file could not be uploaded. Files can be up to %d MB each.', intdiv(AttachmentTypes::MAX_BYTES, 1024 * 1024)),
        ]);

        try {
            $file = $this->attachments->upload($conversation, $request->file('file'), $this->currentUser());
        } catch (AttachmentUnavailable $unavailable) {
            return response()->json(['message' => $unavailable->getMessage()], 503);
        }

        return response()->json(['data' => AttachmentEntry::fromRow($file)->toArray((string) $conversation->getKey())], 201);
    }

    /**
     * Take an attached file off the composer before it is sent.
     */
    public function destroy(Conversation $conversation, string $attachment): Response
    {
        $this->authorize('send', $conversation);

        $file = MessageAttachment::query()
            ->where('conversation_id', $conversation->getKey())
            ->where('source', MessageAttachment::SOURCE_UPLOAD)
            ->whereKey($attachment)
            ->first();

        abort_if($file === null, 404);
        // Once sent it is part of what the guest was given, and stays.
        abort_unless($file->isPending(), 422, 'This file was sent with a message and stays with it.');

        $this->attachments->discard($file);

        return response()->noContent();
    }

    /**
     * What a file is, for one whose link said nothing: read from the channel
     * (and kept) so the thread can show it as a photo or as a file.
     */
    public function details(Conversation $conversation, string $attachment): JsonResponse
    {
        $this->authorize('view', $conversation);

        $entry = $this->attachments->find($conversation, $attachment);

        abort_if($entry === null, 404);

        if ($entry->row === null || ! $entry->row->isStored()) {
            try {
                [$row] = $this->attachments->open($conversation, $entry);
                $entry = AttachmentEntry::fromRow($row);
            } catch (AttachmentUnavailable $unavailable) {
                return response()->json(['message' => $unavailable->getMessage()], $unavailable->retryable ? 503 : ($unavailable->gone ? 410 : 404));
            }
        }

        return response()->json(['data' => $entry->toArray((string) $conversation->getKey())]);
    }

    /**
     * The file itself. `?variant=thumb` asks for a photo's small copy;
     * `?download=1` asks to save it rather than open it.
     */
    public function show(Request $request, Conversation $conversation, string $attachment): BaseResponse
    {
        $this->authorize('view', $conversation);

        $entry = $this->attachments->find($conversation, $attachment);

        abort_if($entry === null, 404);

        try {
            [$row, $contents] = $this->attachments->open($conversation, $entry);
        } catch (AttachmentUnavailable $unavailable) {
            return response()->json(['message' => $unavailable->getMessage()], $unavailable->retryable ? 503 : ($unavailable->gone ? 410 : 404));
        }

        $type = $row->mime_type ?? 'application/octet-stream';
        $name = str_replace(['/', '\\'], '_', $row->name ?? 'attachment');
        $path = $row->path;

        if ($contents === null && $request->query('variant') === 'thumb') {
            $thumbnail = $this->attachments->thumbnail($row);

            if ($thumbnail !== null) {
                $path = $thumbnail;
                $type = 'image/jpeg';
            }
        }

        $inline = $request->query('download') === null && in_array($type, AttachmentTypes::INLINE_MIMES, true);
        $headers = [
            'Content-Type' => $type,
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
                $name,
                $this->asciiName($name),
            ),
            'X-Content-Type-Options' => 'nosniff',
            // A guest's passport is not kept by a proxy, or on the browser's disk.
            'Cache-Control' => 'private, no-store, max-age=0',
            // Whatever it is, it runs nothing if opened directly.
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox",
            'Referrer-Policy' => 'no-referrer',
        ];

        if ($contents !== null) {
            return response($contents, 200, $headers + ['Content-Length' => (string) strlen($contents)]);
        }

        $disk = AttachmentStorage::disk();
        $stream = $disk->readStream((string) $path);

        abort_if($stream === null || $stream === false, 404, 'This file is no longer kept here.');

        $size = $disk->size((string) $path);

        return new StreamedResponse(function () use ($stream): void {
            fpassthru($stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, $headers + (is_int($size) ? ['Content-Length' => (string) $size] : []));
    }

    /** The name in plain ASCII, for browsers that read only `filename=`. */
    private function asciiName(string $name): string
    {
        $ascii = (string) preg_replace('/[^\x20-\x7E]|["\\\\%\/]/', '_', $name);

        return trim($ascii) === '' ? 'attachment' : $ascii;
    }
}
