<?php

declare(strict_types=1);

namespace App\Domain\Integrations\DataObjects;

/**
 * A guest message travelling to or from a channel's own inbox.
 */
final class ChannelMessagePayload
{
    /**
     * @param  array<string, mixed>  $attachments  despite the name, what an
     *                                             adapter knows about the message's place: its listing, the OTA,
     *                                             the guest's name, who sent it
     * @param  list<array<string, mixed>>  $files  the message's photos and files.
     *                                             Coming in: `reference` (the channel's link, read with the
     *                                             connection's key), and `name`, `mime_type`, `size` when the
     *                                             channel says. Going out: `id` (the attachment here), `name`,
     *                                             `mime_type`, `size` and `contents`, a callable that reads the
     *                                             bytes only when the adapter sends them
     */
    public function __construct(
        public readonly string $body,
        public readonly ?string $externalThreadId = null,
        public readonly ?string $externalMessageId = null,
        public readonly ?string $externalReservationId = null,
        public readonly ?string $senderName = null,
        public readonly ?\DateTimeImmutable $sentAt = null,
        public readonly array $attachments = [],
        public readonly array $files = [],
    ) {}
}
