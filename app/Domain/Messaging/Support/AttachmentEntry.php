<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;

/**
 * One photo or file as the inbox shows it.
 *
 * Either a row (`message_attachments`), or one of an older message's
 * `Attachment:` lines that nobody has opened yet, addressed by the message
 * and its place among the lines ("<message id>-<n>"). Both are served by the
 * same endpoint, which keeps a row for a line once it has been opened.
 *
 * What it gives a browser is an address under the authenticated API, never
 * the channel's link or a storage key.
 */
final class AttachmentEntry
{
    private function __construct(
        public readonly string $key,
        public readonly ?string $messageId,
        public readonly string $kind,
        public readonly ?string $name,
        public readonly ?string $mimeType,
        public readonly ?int $size,
        public readonly string $source,
        public readonly int $position,
        public readonly ?MessageAttachment $row = null,
        public readonly ?string $reference = null,
        public readonly ?string $failureReason = null,
    ) {}

    public static function fromRow(MessageAttachment $row): self
    {
        return new self(
            key: (string) $row->getKey(),
            messageId: $row->message_id,
            kind: $row->kind,
            name: $row->name,
            mimeType: $row->mime_type,
            size: $row->size_bytes,
            source: $row->source,
            position: (int) $row->position,
            row: $row,
            reference: $row->external_reference,
            failureReason: $row->failure_reason,
        );
    }

    /** One of a message's `Attachment:` lines, with no row behind it yet. */
    public static function fromLink(Message $message, int $index, string $link): self
    {
        $name = AttachmentLines::nameFromLink($link);

        return new self(
            key: $message->getKey().'-'.$index,
            messageId: $message->getKey(),
            kind: AttachmentTypes::kindOf(null, $name),
            name: $name,
            mimeType: null,
            size: null,
            source: MessageAttachment::SOURCE_CHANNEL,
            position: $index,
            reference: $link,
        );
    }

    /**
     * As the API gives it. `href` and `thumbnail_href` are paths under
     * /api/v1, read with the person's own token: there is no link that opens
     * a file by itself.
     *
     * @return array<string, mixed>
     */
    public function toArray(string $conversationId): array
    {
        $href = sprintf('conversations/%s/attachments/%s', $conversationId, $this->key);

        return [
            'id' => $this->key,
            'message_id' => $this->messageId,
            'kind' => $this->kind,
            'name' => $this->name ?? ($this->kind === MessageAttachment::KIND_IMAGE ? 'Photo' : 'Attachment'),
            'mime_type' => $this->mimeType,
            'size' => $this->size,
            'source' => $this->source,
            'href' => $href,
            'thumbnail_href' => $this->kind === MessageAttachment::KIND_IMAGE ? $href.'?variant=thumb' : null,
            // A file sent from here that the channel did not pass on.
            'failure_reason' => $this->failureReason,
        ];
    }
}
