<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

/**
 * The label a thread is shown under when nobody gave it one.
 *
 * A thread opened from a booking was given the subject "Booking HB-000036".
 * That subject still matters where a subject line is sent (an email), but as
 * the thread's title it hid the guest's name behind an internal number. It is
 * recognised here so the title can prefer the guest's name, and the internal
 * code is used only when no name exists anywhere, as "Guest · HB-000036".
 */
final class ThreadTitle
{
    /** "Booking HB-000036": the subject a thread opened from a booking is given. */
    public static function isBookingLabel(?string $subject): bool
    {
        return is_string($subject) && preg_match('/^Booking\s+[A-Za-z0-9][A-Za-z0-9\-]*$/u', trim($subject)) === 1;
    }

    /** The title of a guest thread with no name anywhere. */
    public static function fallback(?string $confirmationCode): string
    {
        $code = trim((string) $confirmationCode);

        return $code === '' ? 'Guest' : 'Guest · '.$code;
    }
}
