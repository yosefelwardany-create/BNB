<?php

declare(strict_types=1);

namespace App\Domain\Guests\Support;

use App\Domain\Guests\Models\Guest;
use App\Domain\Messaging\Support\ThreadTitle;

/**
 * Whether a guest's name is a real one, and giving a nameless guest the name a
 * channel calls them.
 *
 * An import that has no name for a guest still has to create somebody, so it
 * writes "Guest". That word is a placeholder, not a name: shown as a thread's
 * title it tells staff nothing, and a channel usually does know the name, on
 * the conversation's title or on the guest's own messages. Only a placeholder
 * is ever replaced; a name a person typed or a booking carried is left alone.
 */
final class GuestName
{
    /** What imports and older code write when they had no name. Compared lowercased. */
    private const PLACEHOLDERS = ['guest', 'airbnb guest', 'unnamed guest', 'guest guest', 'unknown', 'unknown guest'];

    public static function isPlaceholder(?string $name): bool
    {
        $name = mb_strtolower(trim((string) $name));

        return $name === '' || in_array($name, self::PLACEHOLDERS, true);
    }

    /**
     * A name from a channel worth keeping, tidied; null when it is not one: a
     * placeholder, the platform's own "Booking HB-…" label, an address, or
     * something far too long to be a name.
     */
    public static function usable(?string $name): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));

        if ($name === '' || self::isPlaceholder($name) || ThreadTitle::isBookingLabel($name)
            || mb_strlen($name) > 80 || str_contains($name, '@') || str_contains($name, '://')) {
            return null;
        }

        return $name;
    }

    /**
     * Give a guest known only by a placeholder the name a channel gave. True
     * when the guest changed.
     */
    public static function fill(?Guest $guest, ?string $name): bool
    {
        $name = self::usable($name);

        if ($guest === null || $name === null
            || ! self::isPlaceholder($guest->display_name)
            || ! self::isPlaceholder(trim($guest->first_name.' '.$guest->last_name))) {
            return false;
        }

        // Channels mostly give a first name; when there is more, the first
        // word is what a greeting uses.
        [$first, $last] = array_pad(explode(' ', $name, 2), 2, null);

        $guest->forceFill(['first_name' => $first, 'last_name' => $last, 'display_name' => $name])->save();

        return true;
    }
}
