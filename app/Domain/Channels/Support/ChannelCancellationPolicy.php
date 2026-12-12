<?php

declare(strict_types=1);

namespace App\Domain\Channels\Support;

/**
 * The cancellation policy a channel names on a booking, when it names one.
 *
 * Channex documents no field for it on a booking revision, and none of the
 * revisions Habitat has been sent carries one; an OTA's own payload relayed
 * through Channex sometimes does, under one of a few names. Those are read
 * here, the name only, and kept on the booking at import
 * (`source_metadata.cancellation_policy`), so the inbox can say which policy
 * the guest booked under. With none of them present, nothing is kept and the
 * inbox says the channel did not provide one: a policy is never guessed.
 */
final class ChannelCancellationPolicy
{
    /** Where a name may be, each a path into the revision. */
    private const NAME_PATHS = [
        'cancellation_policy',
        'cancellation_policy_category',
        'cancellation_policy_name',
        'meta.cancellation_policy',
        'meta.cancellation_policy_category',
        'meta.cancellation_policy_name',
        'rooms.0.meta.cancellation_policy',
        'rooms.0.meta.cancellation_policy_category',
        'rooms.0.meta.cancellation_policy_name',
    ];

    private const LONG_TERM_PATHS = [
        'long_term_cancellation_policy',
        'meta.long_term_cancellation_policy',
        'rooms.0.meta.long_term_cancellation_policy',
    ];

    /**
     * @param  array<string, mixed>  $revision
     * @return array{name: string, long_term_name?: string}|null
     */
    public static function fromRevision(array $revision): ?array
    {
        $name = self::first($revision, self::NAME_PATHS);

        if ($name === null) {
            return null;
        }

        $longTerm = self::first($revision, self::LONG_TERM_PATHS);

        return ['name' => $name] + ($longTerm === null ? [] : ['long_term_name' => $longTerm]);
    }

    /**
     * @param  array<string, mixed>  $revision
     * @param  list<string>  $paths
     */
    private static function first(array $revision, array $paths): ?string
    {
        foreach ($paths as $path) {
            $value = data_get($revision, $path);

            // A name, or an object carrying one.
            if (is_array($value)) {
                $value = $value['name'] ?? $value['category'] ?? $value['type'] ?? null;
            }

            if (is_string($value) && trim($value) !== '' && mb_strlen($value) <= 80) {
                return trim($value);
            }
        }

        return null;
    }
}
