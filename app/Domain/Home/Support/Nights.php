<?php

declare(strict_types=1);

namespace App\Domain\Home\Support;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Pricing\Assistant\DatePhrases;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The nights somebody names, read for closing and opening a calendar.
 *
 * {@see DatePhrases} reads dates to look prices up, where a guess costs
 * nothing: it leaves a typed year out and stops after two months. Here the
 * nights are taken off sale, so a year is kept, a range runs to where it was
 * said to end, and words that could mean other nights are asked about.
 */
final class Nights
{
    private const MONTH = 'jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?(?:ember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?';

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    private const TO = '(?:-|–|—|to|until|till|til|through|thru)';

    /**
     * @return array{from: string, to: string}|HomeAnswer|null Null when no dates were said at all.
     */
    public static function find(string $text, CarbonImmutable $today): array|HomeAnswer|null
    {
        $text = Str::lower(str_replace(["'", '’'], '', $text));
        $today = $today->startOfDay();

        if (preg_match('/\bnext (\d{1,3}) (?:days|nights)\b/', $text, $match) === 1) {
            return self::range($today, $today->addDays(max(1, (int) $match[1]) - 1));
        }

        $said = self::said($text);

        if ($said === []) {
            return DatePhrases::find($text, $today);
        }

        if (count($said) > 2) {
            return new HomeAnswer('That names more than two dates. Say one stretch of nights at a time, like “12 to 15 March”.');
        }

        $first = self::resolve($said[0], $said[1] ?? null, $today);

        if ($first === null) {
            return new HomeAnswer('That date is not in the calendar. Which nights do you mean?');
        }

        if (! isset($said[1])) {
            return match (true) {
                preg_match('/\b(?:until|till|til|up to|through|thru|to)\s*(?:the\s+)?$/', $said[0]['before']) === 1 => $first->lessThan($today) ? self::range($first, $first) : self::range($today, $first),
                preg_match('/\b(?:from|after|since|starting|start)\s*(?:on\s+)?(?:the\s+)?$/', $said[0]['before']) === 1 => new HomeAnswer('From '.Words::date($first).' until when? For example: “12 to 15 March”.'),
                default => self::range($first, $first),
            };
        }

        // "3 March and 7 March" is two nights, not the five between them.
        if (preg_match('/^\s*'.self::TO.'\s*(?:the\s+)?$/u', $said[1]['before']) !== 1
            && ! (preg_match('/\bbetween\s*(?:the\s+)?$/', $said[0]['before']) === 1 && preg_match('/^\s*and\s*(?:the\s+)?$/', $said[1]['before']) === 1)) {
            return new HomeAnswer('Is that one stretch of nights, or separate ones? Say one stretch at a time, like “12 to 15 March”.');
        }

        $last = self::resolve($said[1], null, $first);

        if ($last === null) {
            return new HomeAnswer('That date is not in the calendar. Which nights do you mean?');
        }

        return $last->lessThan($first)
            ? new HomeAnswer('That ends before it starts: '.Words::date($first).' to '.Words::date($last).'. Which nights do you mean?')
            : self::range($first, $last);
    }

    /**
     * Every date named, in the order it was said, each with the words just
     * before it.
     *
     * @return list<array{before: string, year: int|null, month: int|null, day: int|null, offset: int|null}>
     */
    private static function said(string $text): array
    {
        $day = '(?<![\d:.,])(?<d%d>\d{1,2})(?:st|nd|rd|th)?(?![\d:]|\s*(?:nights|days|guests|percent|%%|am|pm)\b)';
        $year = '(?:,?\s+(?<y%d>20\d{2})\b)?';
        $pattern = '/'.implode('|', [
            '\b(?<y1>20\d{2})-(?<m1>\d{2})-(?<d1>\d{2})\b',
            // "12 March 2027", "12th of March".
            sprintf($day, 2).'\s+(?:of\s+)?(?<m2>'.self::MONTH.')\b'.sprintf($year, 2),
            // "March 12, 2027".
            '\b(?<m3>'.self::MONTH.')\s+(?:the\s+)?'.sprintf($day, 3).sprintf($year, 3),
            // The 12 of "12 to 15 March", and the 15 of "March 12 to 15".
            sprintf($day, 4).'(?=\s*(?:'.self::TO.'|and)\s*(?:the\s+)?\d{1,2}(?:st|nd|rd|th)?\s+(?:of\s+)?(?:'.self::MONTH.')\b)',
            '(?<=-|–|to |until |till |through |and )'.sprintf($day, 5).sprintf($year, 5),
            '\b(?<word>today|tonight|tomorrow)\b',
        ]).'/u';

        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) === false) {
            return [];
        }

        $said = [];
        $end = 0;

        foreach ($matches as $match) {
            $of = static function (string $part) use ($match): ?string {
                foreach (range(1, 5) as $n) {
                    if (($match[$part.$n][0] ?? null) !== null) {
                        return $match[$part.$n][0];
                    }
                }

                return null;
            };
            $month = $of('m');
            $word = $match['word'][0] ?? null;

            // A number with no month before it is a number, not a date.
            if ($word === null && $month === null && ($match['d5'][0] ?? null) !== null && ($said === [] || end($said)['month'] === null)) {
                continue;
            }

            $said[] = [
                'before' => substr($text, $end, $match[0][1] - $end),
                'year' => $of('y') === null ? null : (int) $of('y'),
                'month' => match (true) {
                    $month === null => $word === null && ($match['d5'][0] ?? null) !== null ? end($said)['month'] : null,
                    is_numeric($month) => (int) $month,
                    default => self::MONTHS[substr($month, 0, 3)],
                },
                'day' => $of('d') === null ? null : (int) $of('d'),
                'offset' => $word === null ? null : (int) ($word === 'tomorrow'),
            ];
            $end = $match[0][1] + strlen($match[0][0]);
        }

        return $said;
    }

    /**
     * The date meant: the year that was said, or the next time it comes round
     * on or after `$from`.
     *
     * @param  array{year: int|null, month: int|null, day: int|null, offset: int|null}  $one
     * @param  array{year: int|null, month: int|null, day: int|null, offset: int|null}|null  $next  Lends "12 to 15 March 2028" its month and year.
     */
    private static function resolve(array $one, ?array $next, CarbonImmutable $from): ?CarbonImmutable
    {
        if ($one['offset'] !== null) {
            return $from->addDays($one['offset']);
        }

        $month = $one['month'] ?? $next['month'] ?? null;
        $year = $one['year'];

        // "28 December to 5 January 2028" starts the year before.
        if ($year === null && ($next['year'] ?? null) !== null) {
            $year = $next['year'] - (int) ([$month, $one['day']] > [$next['month'], $next['day']]);
        }

        if ($month === null || $one['day'] === null) {
            return null;
        }

        if ($year !== null) {
            return checkdate($month, $one['day'], $year) ? CarbonImmutable::create($year, $month, $one['day'], 0, 0, 0, $from->getTimezone()) : null;
        }

        // 29 February comes round within eight years.
        foreach (range($from->year, $from->year + 8) as $try) {
            if (checkdate($month, $one['day'], $try) && ($date = CarbonImmutable::create($try, $month, $one['day'], 0, 0, 0, $from->getTimezone()))->greaterThanOrEqualTo($from)) {
                return $date;
            }
        }

        return null;
    }

    /** @return array{from: string, to: string} */
    private static function range(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return ['from' => $from->toDateString(), 'to' => $to->toDateString()];
    }
}
