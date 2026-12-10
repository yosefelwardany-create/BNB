<?php

declare(strict_types=1);

namespace App\Domain\Users\Support;

/**
 * How one person wants the screen: dates, times and their own sidebar.
 *
 * Only the choices are stored. The writing itself happens in the browser, in
 * one formatter every screen uses, so a choice made here changes the inbox,
 * the calendar and the reviews alike.
 *
 *  - `date_style`: medium "19 Nov 2026" (what everybody saw before there was a
 *    choice), long "Tuesday, November 19, 2026", dmy "19/11/2026" or
 *    mdy "11/19/2026".
 *  - `clock`: 24h "16:20" or 12h "4:20 PM".
 *  - `pinned_nav`: the sidebar pages this person pinned to the top, in their
 *    order. Kept on the account rather than in the browser, so the pages
 *    somebody reaches for follow them to another device. Paths from the
 *    sidebar only; a pinned page the person may not open is simply not drawn.
 */
final class DisplayPreferences
{
    public const DATE_STYLES = ['medium', 'long', 'dmy', 'mdy'];

    public const CLOCKS = ['24h', '12h'];

    /**
     * Every page the owner workspace's sidebar links to: `NAVIGATION` in
     * frontend/src/components/AppLayout.tsx, which a test holds this to.
     */
    public const NAV_PATHS = [
        '/', '/calendar', '/reservations', '/inbox', '/operations',
        '/properties', '/agent', '/guests', '/owners', '/reviews', '/channels', '/pricing',
        '/financials', '/revenue', '/reports',
        '/accounts', '/websites', '/team', '/settings',
    ];

    /** More than this and "pinned" stops meaning "the few I use most". */
    public const MAX_PINNED = 20;

    public const DEFAULTS = ['date_style' => 'medium', 'clock' => '24h', 'pinned_nav' => []];

    /**
     * The stored choices with anything missing or unknown filled from the
     * defaults, so a client always receives every key.
     *
     * @param  array<string, mixed>|null  $stored
     * @return array{date_style: string, clock: string, pinned_nav: list<string>}
     */
    public static function resolve(?array $stored): array
    {
        $stored ??= [];

        return [
            'date_style' => in_array($stored['date_style'] ?? null, self::DATE_STYLES, true)
                ? $stored['date_style'] : self::DEFAULTS['date_style'],
            'clock' => in_array($stored['clock'] ?? null, self::CLOCKS, true)
                ? $stored['clock'] : self::DEFAULTS['clock'],
            'pinned_nav' => self::pinned($stored['pinned_nav'] ?? []),
        ];
    }

    /**
     * Sidebar paths, known ones only, each once, in the order given, at most
     * {@see MAX_PINNED}. A page dropped from the sidebar later drops out of
     * everybody's pins rather than leaving a link to nowhere.
     *
     * @return list<string>
     */
    public static function pinned(mixed $paths): array
    {
        if (! is_array($paths)) {
            return [];
        }

        $known = array_values(array_filter(
            $paths,
            static fn (mixed $path): bool => is_string($path) && in_array($path, self::NAV_PATHS, true),
        ));

        return array_slice(array_values(array_unique($known)), 0, self::MAX_PINNED);
    }
}
