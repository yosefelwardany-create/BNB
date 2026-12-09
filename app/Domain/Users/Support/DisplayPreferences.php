<?php

declare(strict_types=1);

namespace App\Domain\Users\Support;

/**
 * How one person wants dates and times written on screen.
 *
 * Only the choices are stored. The writing itself happens in the browser, in
 * one formatter every screen uses, so a choice made here changes the inbox,
 * the calendar and the reviews alike.
 *
 *  - `date_style`: medium "19 Nov 2026" (what everybody saw before there was a
 *    choice), long "Tuesday, November 19, 2026", dmy "19/11/2026" or
 *    mdy "11/19/2026".
 *  - `clock`: 24h "16:20" or 12h "4:20 PM".
 */
final class DisplayPreferences
{
    public const DATE_STYLES = ['medium', 'long', 'dmy', 'mdy'];

    public const CLOCKS = ['24h', '12h'];

    public const DEFAULTS = ['date_style' => 'medium', 'clock' => '24h'];

    /**
     * The stored choices with anything missing or unknown filled from the
     * defaults, so a client always receives both keys.
     *
     * @param  array<string, mixed>|null  $stored
     * @return array{date_style: string, clock: string}
     */
    public static function resolve(?array $stored): array
    {
        $stored ??= [];

        return [
            'date_style' => in_array($stored['date_style'] ?? null, self::DATE_STYLES, true)
                ? $stored['date_style'] : self::DEFAULTS['date_style'],
            'clock' => in_array($stored['clock'] ?? null, self::CLOCKS, true)
                ? $stored['clock'] : self::DEFAULTS['clock'],
        ];
    }
}
