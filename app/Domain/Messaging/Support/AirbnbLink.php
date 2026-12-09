<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Reservations\Models\Reservation;

/**
 * Where "Open on Airbnb" goes for a conversation, and what kind of page that is.
 *
 * Airbnb's own conversation when its thread id is known; Channex documents no
 * field carrying it, so it is used only when a thread brings one. Otherwise
 * the reservation's page, by its Airbnb confirmation code. An inquiry has no
 * booking and so no code: the host's Airbnb inbox is the best there is.
 *
 * Worked out when the thread is imported and kept in the conversation's
 * metadata (`airbnb_link`); one imported before that is worked out when read.
 * Not an Airbnb conversation: no link at all.
 */
final class AirbnbLink
{
    public const META = 'airbnb_link';

    public const THREAD = 'thread';

    public const RESERVATION = 'reservation';

    public const INBOX = 'inbox';

    public const LABELS = [
        self::THREAD => 'Airbnb conversation',
        self::RESERVATION => 'Airbnb reservation',
        self::INBOX => 'Airbnb inbox (no booking yet)',
    ];

    /**
     * @return array{kind: string, url: string, label: string}
     */
    public static function make(?string $threadId, ?string $confirmationCode): array
    {
        $threadId = is_string($threadId) && preg_match('/^\d{4,20}$/', $threadId) === 1 ? $threadId : null;
        $code = self::code($confirmationCode);

        [$kind, $url] = match (true) {
            $threadId !== null => [self::THREAD, 'https://www.airbnb.com/hosting/inbox/folder/all/thread/'.$threadId],
            $code !== null => [self::RESERVATION, 'https://www.airbnb.com/hosting/reservations/details/'.$code],
            default => [self::INBOX, 'https://www.airbnb.com/hosting/inbox'],
        };

        return ['kind' => $kind, 'url' => $url, 'label' => self::LABELS[$kind]];
    }

    /**
     * The link for a conversation: the one kept at import, else worked out
     * from its reservation (only when that is already loaded, so a list of
     * conversations does not read one reservation per row). Null when the
     * conversation did not come from Airbnb.
     *
     * @return array{kind: string, url: string, label: string}|null
     */
    public static function forConversation(Conversation $conversation): ?array
    {
        $kept = $conversation->metadata[self::META] ?? null;

        if (is_array($kept) && isset($kept['kind'], $kept['url'])) {
            $kind = (string) $kept['kind'];

            return ['kind' => $kind, 'url' => (string) $kept['url'], 'label' => self::LABELS[$kind] ?? 'Airbnb'];
        }

        if ($conversation->reservation_id !== null && ! $conversation->relationLoaded('reservation')) {
            // Not loaded: nothing to say rather than a wrong "no booking yet".
            return null;
        }

        return self::compute($conversation, $conversation->reservation);
    }

    /**
     * Worked out afresh, ignoring what was kept: at import, when the
     * thread may have gained its booking since.
     *
     * @return array{kind: string, url: string, label: string}|null
     */
    public static function compute(Conversation $conversation, ?Reservation $reservation): ?array
    {
        if (! self::isAirbnb($conversation, $reservation)) {
            return null;
        }

        $threadId = $conversation->metadata['ota_thread_id'] ?? null;

        return self::make(is_string($threadId) ? $threadId : null, self::codeOf($reservation));
    }

    public static function isAirbnb(Conversation $conversation, ?Reservation $reservation = null): bool
    {
        $source = $conversation->metadata['source_channel'] ?? $reservation?->source ?? $conversation->channel;

        return is_string($source) && mb_strtolower($source) === 'airbnb';
    }

    private static function codeOf(?Reservation $reservation): ?string
    {
        if ($reservation === null) {
            return null;
        }

        return self::code($reservation->external_confirmation_code) ?? self::code($reservation->external_reservation_id);
    }

    /**
     * An Airbnb confirmation code ("HMABC12345"), not an inquiry's key or a
     * Channex booking's id.
     */
    private static function code(?string $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return preg_match('/^[A-Z0-9]{6,14}$/', $value) === 1 ? $value : null;
    }
}
