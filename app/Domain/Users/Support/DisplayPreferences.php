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
 *  - `seen_features`: the "New" labels this person has put away or whose
 *    feature they have used. Only ever added to (see {@see seen()}), so two
 *    tabs each putting a different label away never undo each other; the
 *    labels themselves, and when they lapse, live in the browser.
 *  - `temperature_unit`: how the dashboard writes the weather where the
 *    properties are. `auto` (the default) follows the account's country, so
 *    an account in the United States reads °F and nearly everybody else °C;
 *    `c` or `f` is this person's own choice.
 *  - `background_animation`: the faint moving background behind the screens.
 *    On unless this person turns it off; a system asking for reduced motion
 *    always gets the still version whatever this says.
 */
final class DisplayPreferences
{
    public const DATE_STYLES = ['medium', 'long', 'dmy', 'mdy'];

    public const CLOCKS = ['24h', '12h'];

    public const TEMPERATURE_UNITS = ['auto', 'c', 'f'];

    /**
     * Every page the owner workspace's sidebar links to: `NAVIGATION` in
     * frontend/src/components/AppLayout.tsx, which a test holds this to.
     */
    public const NAV_PATHS = [
        '/', '/calendar', '/reservations', '/inbox', '/operations', '/turnovers',
        '/properties', '/agent', '/guests', '/owners', '/reviews', '/channels', '/pricing',
        '/financials', '/revenue', '/reports',
        '/accounts', '/websites', '/team', '/settings',
    ];

    /** More than this and "pinned" stops meaning "the few I use most". */
    public const MAX_PINNED = 20;

    /** Far more labels than are ever showing; the oldest drop off first. */
    public const MAX_SEEN = 200;

    /** A label's key: a short plain name such as "inbox-translation". */
    public const FEATURE_KEY = '/^[a-z0-9][a-z0-9-]{0,59}$/';

    public const DEFAULTS = [
        'date_style' => 'medium',
        'clock' => '24h',
        'pinned_nav' => [],
        'seen_features' => [],
        'temperature_unit' => 'auto',
        'background_animation' => true,
    ];

    /**
     * The stored choices with anything missing or unknown filled from the
     * defaults, so a client always receives every key.
     *
     * @param  array<string, mixed>|null  $stored
     * @return array{date_style: string, clock: string, pinned_nav: list<string>, seen_features: list<string>, temperature_unit: string, background_animation: bool}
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
            'seen_features' => self::seen($stored['seen_features'] ?? []),
            'temperature_unit' => in_array($stored['temperature_unit'] ?? null, self::TEMPERATURE_UNITS, true)
                ? $stored['temperature_unit'] : self::DEFAULTS['temperature_unit'],
            'background_animation' => is_bool($stored['background_animation'] ?? null)
                ? $stored['background_animation'] : self::DEFAULTS['background_animation'],
        ];
    }

    /**
     * What was seen before with the newly seen keys after it: each key once,
     * well-formed ones only, the most recent {@see MAX_SEEN}.
     *
     * @return list<string>
     */
    public static function seen(mixed $before, mixed $added = []): array
    {
        $keys = array_merge(is_array($before) ? $before : [], is_array($added) ? $added : []);

        $valid = array_values(array_unique(array_filter(
            $keys,
            static fn (mixed $key): bool => is_string($key) && preg_match(self::FEATURE_KEY, $key) === 1,
        )));

        return array_slice($valid, -self::MAX_SEEN);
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
