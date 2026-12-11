<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Contracts;

use App\Domain\Channels\Models\ChannelAccount;
use RuntimeException;

/**
 * A channel whose messages carry photos and files, both ways.
 *
 * Reading: a guest's file is a link the channel gave, which only the
 * connection's key opens. The inbox never hands that link (or the key) to a
 * browser; it asks the adapter for the bytes and serves them itself.
 *
 * Sending: {@see ChannelAdapterInterface::sendMessage()} receives the files
 * in the payload's `files` when the adapter also claims
 * {@see ChannelAdapterInterface::CAPABILITY_MESSAGE_ATTACHMENTS}, and only of
 * the types named here; anything else is refused before it is sent, in the
 * channel's name.
 */
interface CarriesMessageFiles
{
    /**
     * The types a reply may carry, as MIME types.
     *
     * @return list<string>
     */
    public function attachmentTypes(): array;

    /**
     * A guest's file, read through the connection.
     *
     * @return array{contents: string, mime_type: ?string, name: ?string}
     *
     * @throws RuntimeException when it cannot be read, with an operator's
     *                          sentence as its message
     */
    public function fetchAttachment(ChannelAccount $account, string $reference): array;

    /**
     * Whether a link is one this connection may open with its key: under its
     * own server, never anywhere else.
     */
    public function opensAttachment(ChannelAccount $account, string $reference): bool;
}
