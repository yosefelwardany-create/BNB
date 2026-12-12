<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Support;

/**
 * Airbnb's standard cancellation policies, as Airbnb publishes them for hosts,
 * for a booking Habitat knows only by its policy's name.
 *
 * Airbnb decides every refund itself (and adds its own rules: its service
 * fee, extenuating circumstances, a guest's 24-hour grace on some bookings),
 * so what is worked out from these is always shown as an estimate. They are
 * kept as data, one entry per policy, so a change Airbnb makes is a change
 * here and nowhere else.
 *
 * Every deadline is measured back from the listing's local check-in time:
 *
 *  - `full_hours`: a full refund up to this long before check-in.
 *  - `partial_hours` and `partial_percent`: then this share of the nights,
 *    up to this long before check-in.
 *  - `late`: after the last deadline and before check-in, the first
 *    `nonrefundable_nights` are kept and `percent` of the rest refunded
 *    (Flexible and Moderate); without it, no nights are refunded.
 *  - `after_check_in`: once the stay has started, the nights after the one
 *    under way and `additional_nights` more are refunded at `percent`;
 *    without it, none are.
 *  - `grace`: a full refund within 48 hours of booking, when check-in is at
 *    least `grace_days` away.
 *  - `first_nights_kept`: long stays: the first this many nights are kept.
 *
 * Cleaning and the other refundable fees go back in full when a guest
 * cancels before check-in, under every policy here, and not after.
 */
final class AirbnbCancellationPolicies
{
    /** Stays this long or longer follow Airbnb's long-term policies. */
    public const LONG_TERM_NIGHTS = 28;

    /**
     * @var array<string, array<string, mixed>>
     */
    public const RULES = [
        'flexible' => [
            'name' => 'Flexible',
            'summary' => 'Full refund up to 24 hours before check-in; after that the first night is not refunded.',
            'full_hours' => 24,
            'late' => ['nonrefundable_nights' => 1, 'percent' => 100],
            'after_check_in' => ['additional_nights' => 1, 'percent' => 100],
        ],
        'moderate' => [
            'name' => 'Moderate',
            'summary' => 'Full refund up to 5 days before check-in; after that the first night is not refunded and half of the other nights are.',
            'full_hours' => 120,
            'late' => ['nonrefundable_nights' => 1, 'percent' => 50],
            'after_check_in' => ['additional_nights' => 1, 'percent' => 50],
        ],
        'firm' => [
            'name' => 'Firm',
            'summary' => 'Full refund up to 30 days before check-in, 50% up to 7 days before, then no refund of the nights.',
            'full_hours' => 720,
            'partial_hours' => 168,
            'partial_percent' => 50,
            'grace' => ['grace_days' => 14],
        ],
        'strict' => [
            'name' => 'Strict',
            'summary' => 'Full refund within 48 hours of booking if check-in is at least 14 days away; 50% up to 7 days before check-in, then no refund of the nights.',
            'partial_hours' => 168,
            'partial_percent' => 50,
            'grace' => ['grace_days' => 14],
        ],
        'super_strict_30' => [
            'name' => 'Super Strict 30 Days',
            'summary' => '50% of the nights up to 30 days before check-in, then no refund of the nights.',
            'partial_hours' => 720,
            'partial_percent' => 50,
        ],
        'super_strict_60' => [
            'name' => 'Super Strict 60 Days',
            'summary' => '50% of the nights up to 60 days before check-in, then no refund of the nights.',
            'partial_hours' => 1440,
            'partial_percent' => 50,
        ],
        'non_refundable' => [
            'name' => 'Non-refundable',
            'summary' => 'The nights are not refunded.',
        ],
        'long_term' => [
            'name' => 'Long-term (strict)',
            'summary' => 'Full refund within 48 hours of booking if check-in is at least 28 days away; after that the first 30 nights are not refunded.',
            'grace' => ['grace_days' => 28],
            'first_nights_kept' => 30,
        ],
        'long_term_firm' => [
            'name' => 'Long-term (firm)',
            'summary' => 'Full refund up to 30 days before check-in; after that the first 30 nights are not refunded.',
            'full_hours' => 720,
            'first_nights_kept' => 30,
        ],
    ];

    /** How Airbnb, and channel managers relaying it, spell each policy. */
    private const ALIASES = [
        'flexible' => 'flexible',
        'flexible_new' => 'flexible',
        'moderate' => 'moderate',
        'firm' => 'firm',
        'better_strict' => 'firm',
        'better_strict_with_grace_period' => 'firm',
        'strict' => 'strict',
        'strict_14' => 'strict',
        'strict_14_with_grace_period' => 'strict',
        'strict_with_grace_period' => 'strict',
        'super_strict_30' => 'super_strict_30',
        'super_strict_30_days' => 'super_strict_30',
        'super_strict_60' => 'super_strict_60',
        'super_strict_60_days' => 'super_strict_60',
        'non_refundable' => 'non_refundable',
        'nonrefundable' => 'non_refundable',
        'no_refund' => 'non_refundable',
        'long_term' => 'long_term',
        'longterm' => 'long_term',
        'long_term_strict' => 'long_term',
        'strict_long_term' => 'long_term',
        'long_term_firm' => 'long_term_firm',
        'firm_long_term' => 'long_term_firm',
    ];

    /**
     * The key of a policy Habitat knows the rules of, from however it was
     * spelled, or null for one it knows only by name.
     */
    public static function key(?string $name): ?string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower(trim((string) $name))), '_');

        return self::ALIASES[$slug] ?? null;
    }

    public static function isLongTerm(string $key): bool
    {
        return isset(self::RULES[$key]['first_nights_kept']);
    }

    /**
     * A name for a policy known only by its spelling: "super_strict_90"
     * becomes "Super strict 90".
     */
    public static function displayName(?string $name): ?string
    {
        $key = self::key($name);

        if ($key !== null) {
            return self::RULES[$key]['name'];
        }

        $words = trim((string) preg_replace('/[_\s]+/', ' ', trim((string) $name)));

        return $words === '' ? null : mb_strtoupper(mb_substr($words, 0, 1)).mb_substr($words, 1);
    }
}
