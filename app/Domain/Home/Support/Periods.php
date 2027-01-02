<?php

declare(strict_types=1);

namespace App\Domain\Home\Support;

use Carbon\CarbonImmutable;

/**
 * The periods somebody means when they ask how things went: "last month",
 * "the month before", "November", "last 30 days", with exact dates.
 *
 * Worked out on the workspace's own day, never the server's. A month is moved
 * by months, not by thirty days or by the day of the month: on the 31st,
 * "last month" is still the month that just ended.
 */
final class Periods
{
    private const MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];

    /**
     * What the text asks about, and what to compare it with.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable, against_from: CarbonImmutable, against_to: CarbonImmutable}
     */
    public static function read(string $text, CarbonImmutable $today): array
    {
        $text = mb_strtolower($text);
        $named = self::months($text, $today);

        [$from, $to] = match (true) {
            $named !== [] => $named[0],
            (bool) preg_match('/\blast month\b|\bprevious month\b/', $text) => self::month($today->startOfMonth()->subMonthNoOverflow()),
            (bool) preg_match('/\bthis month\b|\bmonth so far\b|\bmonth to date\b/', $text) => [$today->startOfMonth(), $today],
            (bool) preg_match('/\blast year\b/', $text) && ! preg_match('/\b(than|with|to|versus|vs)\b.*\blast year\b/', $text) => [$today->startOfYear()->subYearNoOverflow(), $today->startOfYear()->subDay()],
            (bool) preg_match('/\bthis year\b|\byear to date\b/', $text) => [$today->startOfYear(), $today],
            (bool) preg_match('/\blast week\b/', $text) => [$today->startOfWeek()->subWeek(), $today->startOfWeek()->subDay()],
            (bool) preg_match('/\bthis week\b/', $text) => [$today->startOfWeek(), $today],
            (bool) preg_match('/\byesterday\b/', $text) => [$today->subDay(), $today->subDay()],
            (bool) preg_match('/\b(?:last|past) (\d{1,3}) (?:days|nights)\b/', $text, $match) => [$today->subDays(max(1, (int) $match[1])), $today->subDay()],
            default => self::month($today->startOfMonth()->subMonthNoOverflow()),
        };

        $from = $from->startOfDay();
        $to = $to->startOfDay();

        [$againstFrom, $againstTo] = match (true) {
            isset($named[1]) => $named[1],
            (bool) preg_match('/\b(same (?:month|period|time)|a) (?:the )?(?:last year|year (?:ago|before|earlier))\b|\b(?:than|with|to|versus|vs\.?) (?:the same \w+ )?last year\b|\byear (?:before|ago)\b/', $text) => [$from->subYearNoOverflow(), self::endLike($from, $to, $to->subYearNoOverflow())],
            default => self::before($from, $to),
        };

        return ['from' => $from, 'to' => $to, 'against_from' => $againstFrom->startOfDay(), 'against_to' => $againstTo->startOfDay()];
    }

    /**
     * The period just before this one, of the shape a person means: a whole
     * month against the whole month before, a month so far against the same
     * days of the month before, anything else against as many days.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public static function before(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $start = $from->startOfMonth();

        if ($from->isSameDay($start) && $to->isSameDay($from->endOfMonth())) {
            return self::month($start->subMonthNoOverflow());
        }

        if ($from->isSameDay($start) && $from->format('Y-m') === $to->format('Y-m')) {
            $before = $start->subMonthNoOverflow();

            return [$before, $before->addDays(min($to->day, $before->daysInMonth) - 1)];
        }

        $days = (int) $from->diffInDays($to) + 1;

        return [$from->subDays($days), $from->subDay()];
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private static function month(CarbonImmutable $first): array
    {
        $first = $first->startOfMonth();

        return [$first, $first->endOfMonth()->startOfDay()];
    }

    /** A month's last day stays a month's last day, a year earlier. */
    private static function endLike(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $earlier): CarbonImmutable
    {
        return $to->isSameDay($to->endOfMonth()) ? $earlier->endOfMonth()->startOfDay() : $earlier;
    }

    /**
     * Months named in the text, in order: the latest one that has started.
     *
     * @return list<array{CarbonImmutable, CarbonImmutable}>
     */
    private static function months(string $text, CarbonImmutable $today): array
    {
        $found = [];

        if (preg_match_all('/\b('.implode('|', self::MONTHS).')\b(?:\s+(20\d{2}))?/', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                // "may" is a word before it is a month.
                if ($match[1] === 'may' && ! isset($match[2]) && ! preg_match('/\b(?:in|for|during|of|last|with|to|and|versus|vs|compare|from) may\b/', $text)) {
                    continue;
                }

                $number = (int) array_search($match[1], self::MONTHS, true) + 1;
                $first = CarbonImmutable::create(isset($match[2]) ? (int) $match[2] : $today->year, $number, 1, 0, 0, 0, $today->getTimezone());

                if (! isset($match[2]) && $first->greaterThan($today)) {
                    $first = $first->subYearNoOverflow();
                }

                [$from, $to] = self::month($first);
                $found[] = [$from, $to->greaterThan($today) && $from->lessThanOrEqualTo($today) ? $today->startOfDay() : $to];
            }
        }

        return $found;
    }
}
