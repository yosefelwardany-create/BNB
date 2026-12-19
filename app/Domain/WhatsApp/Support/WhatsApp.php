<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Support;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;

/**
 * The WhatsApp Inbox's names, in one place.
 *
 * WhatsApp is a channel account like the OTAs (one per organization, its
 * credentials encrypted on the row) and a conversation channel of its own,
 * answered through the `whatsapp` transport. It is not a distribution
 * channel: it has no listings, calendars or bookings, so the channel syncs
 * leave it out ({@see ChannelAccount::scopeDistribution()}).
 */
final class WhatsApp
{
    /** The channel on the account and on its conversations and messages. */
    public const CHANNEL = 'whatsapp';

    /** The message transport that sends through Meta's Cloud API. */
    public const TRANSPORT = 'whatsapp';

    /** How long after the customer's latest message free text may be sent. */
    public const WINDOW_HOURS = 24;

    /** The `code` of the refusal a closed window answers with. */
    public const WINDOW_CLOSED_CODE = 'whatsapp_window_closed';

    public const WINDOW_CLOSED_MESSAGE = 'The 24-hour WhatsApp window is closed. Send an approved template instead.';

    /** Where the conversation metadata keeps the number and the window. */
    public const METADATA = 'whatsapp';

    /**
     * A conversation's address in the app: the WhatsApp Inbox for a
     * WhatsApp thread, the Inbox for everything else.
     */
    public static function conversationUrl(Conversation $conversation): string
    {
        return ($conversation->channel === self::CHANNEL ? '/whatsapp' : '/inbox').'?conversation='.$conversation->getKey();
    }
}
