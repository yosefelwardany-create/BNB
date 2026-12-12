<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Support;

use App\Domain\Organization\Models\Organization;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\DisplayPreferences;

/**
 * °C or °F, for one person in one account.
 *
 * A person's own choice in Settings > Display wins. Left on Automatic, the
 * account's country decides — the United States and the handful of places
 * that also read Fahrenheit get °F, everybody else °C — and an account with
 * no country falls back to the region in its locale, then in the person's
 * ("en-US" reads °F). Nothing known at all is °C, which is what most of the
 * world reads.
 */
final class TemperatureUnit
{
    public const CELSIUS = 'c';

    public const FAHRENHEIT = 'f';

    /** Where a thermometer reads Fahrenheit, US territories included. */
    private const FAHRENHEIT_COUNTRIES = ['US', 'PR', 'GU', 'VI', 'AS', 'MP', 'UM', 'BS', 'BZ', 'KY', 'LR', 'PW', 'FM', 'MH'];

    /**
     * @return array{unit: string, source: string} `source` is `chosen` or `account`
     */
    public static function for(User $user, ?Organization $organization): array
    {
        $chosen = DisplayPreferences::resolve($user->display_preferences)['temperature_unit'];

        if ($chosen === self::CELSIUS || $chosen === self::FAHRENHEIT) {
            return ['unit' => $chosen, 'source' => 'chosen'];
        }

        $country = $organization?->country_code
            ?? self::region($organization?->locale)
            ?? self::region($user->locale ?? null);

        return [
            'unit' => self::forCountry($country),
            'source' => 'account',
        ];
    }

    public static function forCountry(?string $country): string
    {
        return $country !== null && in_array(strtoupper($country), self::FAHRENHEIT_COUNTRIES, true)
            ? self::FAHRENHEIT
            : self::CELSIUS;
    }

    /** "en-US" and "en_US" both name the United States; "en" names nowhere. */
    private static function region(?string $locale): ?string
    {
        if ($locale === null || preg_match('/^[a-z]{2,3}[-_]([a-z]{2})\b/i', $locale, $match) !== 1) {
            return null;
        }

        return strtoupper($match[1]);
    }
}
