<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Support;

/**
 * The WMO weather interpretation codes Open-Meteo reports, in a few words.
 *
 * Short on purpose: the words sit on a chip beside a city's time and
 * temperature. Anything unknown is said plainly rather than guessed at.
 */
final class WeatherCode
{
    public static function condition(int $code): string
    {
        return match (true) {
            $code === 0 => 'Clear',
            $code === 1 => 'Mostly clear',
            $code === 2 => 'Partly cloudy',
            $code === 3 => 'Overcast',
            $code === 45 || $code === 48 => 'Fog',
            $code >= 51 && $code <= 57 => 'Drizzle',
            $code >= 61 && $code <= 67 => 'Rain',
            $code >= 71 && $code <= 77 => 'Snow',
            $code >= 80 && $code <= 82 => 'Showers',
            $code === 85 || $code === 86 => 'Snow showers',
            $code >= 95 && $code <= 99 => 'Thunderstorm',
            default => 'Unknown',
        };
    }
}
