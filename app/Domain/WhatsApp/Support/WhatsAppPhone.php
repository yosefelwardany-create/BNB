<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Support;

/**
 * A WhatsApp number as WhatsApp gives it (`wa_id`: the country code and the
 * number, digits only) and as people read it.
 */
final class WhatsAppPhone
{
    /** Digits only; null when there are too few to be a phone number. */
    public static function digits(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        return strlen($digits) >= 7 && strlen($digits) <= 20 ? $digits : null;
    }

    /** E.164, such as "+905551234567"; null when it is not a number. */
    public static function e164(?string $phone): ?string
    {
        $digits = self::digits($phone);

        return $digits === null ? null : '+'.$digits;
    }
}
