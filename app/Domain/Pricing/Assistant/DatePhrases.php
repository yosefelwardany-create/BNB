<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant;

use Carbon\CarbonImmutable;

/**
 * Dates in a question to the pricing bot: "next weekend", "tomorrow",
 * "12 Jan", "Jan 12 to 15", "in August", "2027-01-12", "Christmas". The
 * first match wins; a date without a year is the next one to come.
 */
final class DatePhrases
{
    private const MONTH = 'jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?';

    /** At most this many nights are listed for one question. */
    public const MAX_NIGHTS = 62;

    /**
     * @return array{from: string, to: string}|null
     */
    public static function find(string $text, CarbonImmutable $today): ?array
    {
        $text = strtolower($text);
        $explicit = self::explicit($text, $today);

        if ($explicit !== []) {
            sort($explicit);

            return self::range($explicit[0], $explicit[count($explicit) - 1]);
        }

        return self::phrase($text, $today);
    }

    /**
     * @return list<CarbonImmutable>
     */
    private static function explicit(string $text, CarbonImmutable $today): array
    {
        $dates = [];

        if (preg_match_all('/\b(20\d{2})-(\d{2})-(\d{2})\b/', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
                    $dates[] = CarbonImmutable::create((int) $match[1], (int) $match[2], (int) $match[3])->startOfDay();
                }
            }
        }

        // "12 to 15 jan", "12-15 january"
        if (preg_match_all('/\b(\d{1,2})(?:st|nd|rd|th)?\s*(?:-|to|until|till|and)\s*(\d{1,2})(?:st|nd|rd|th)?\s+(?:of\s+)?('.self::MONTH.')\b/', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                array_push($dates, ...array_filter([
                    self::dayOf((int) $match[1], $match[3], $today),
                    self::dayOf((int) $match[2], $match[3], $today),
                ]));
            }
        }

        // "jan 12 to 15"
        if (preg_match_all('/\b('.self::MONTH.')\s+(\d{1,2})(?:st|nd|rd|th)?\s*(?:-|to|until|till|and)\s*(\d{1,2})(?:st|nd|rd|th)?\b/', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                array_push($dates, ...array_filter([
                    self::dayOf((int) $match[2], $match[1], $today),
                    self::dayOf((int) $match[3], $match[1], $today),
                ]));
            }
        }

        // "12 jan", "12th of january"
        if (preg_match_all('/\b(\d{1,2})(?:st|nd|rd|th)?\s+(?:of\s+)?('.self::MONTH.')\b/', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $date = self::dayOf((int) $match[1], $match[2], $today);

                if ($date !== null) {
                    $dates[] = $date;
                }
            }
        }

        // "jan 12", "january 12th"
        if (preg_match_all('/\b('.self::MONTH.')\s+(\d{1,2})(?:st|nd|rd|th)?\b/', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $date = self::dayOf((int) $match[2], $match[1], $today);

                if ($date !== null) {
                    $dates[] = $date;
                }
            }
        }

        return array_values(array_unique($dates, SORT_REGULAR));
    }

    /**
     * @return array{from: string, to: string}|null
     */
    private static function phrase(string $text, CarbonImmutable $today): ?array
    {
        $friday = $today->dayOfWeek === CarbonImmutable::SATURDAY
            ? $today->subDay()
            : $today->addDays((5 - $today->dayOfWeek + 7) % 7);

        return match (true) {
            (bool) preg_match('/\b(tonight|today)\b/', $text) => self::range($today, $today),
            (bool) preg_match('/\btomorrow\b/', $text) => self::range($today->addDay(), $today->addDay()),
            // From Monday to Thursday (and on a Sunday) "next weekend" is
            // usually the coming one; during a weekend, the one after it.
            (bool) preg_match('/\bnext weekend\b/', $text) => in_array($today->dayOfWeek, [CarbonImmutable::FRIDAY, CarbonImmutable::SATURDAY], true)
                ? self::range($friday->addWeek(), $friday->addWeek()->addDay())
                : self::range($friday, $friday->addDay()),
            (bool) preg_match('/\b(this|the) weekend\b/', $text) => self::range(max($friday, $today), $friday->addDay()),
            (bool) preg_match('/\bnext week\b/', $text) => self::range($today->next(CarbonImmutable::MONDAY), $today->next(CarbonImmutable::MONDAY)->addDays(6)),
            (bool) preg_match('/\bthis week\b/', $text) => self::range($today, $today->dayOfWeek === CarbonImmutable::SUNDAY ? $today : $today->next(CarbonImmutable::SUNDAY)),
            (bool) preg_match('/\bnext (\d{1,3}) (days|nights)\b/', $text, $match) => self::range($today, $today->addDays(max(1, (int) $match[1]) - 1)),
            (bool) preg_match('/\bthis month\b/', $text) => self::range($today, $today->endOfMonth()->startOfDay()),
            (bool) preg_match('/\bnext month\b/', $text) => self::range($today->addMonthNoOverflow()->startOfMonth(), $today->addMonthNoOverflow()->endOfMonth()->startOfDay()),
            (bool) preg_match('/\bchristmas\b/', $text) => self::range(...self::yearly(12, 24, 12, 26, $today)),
            (bool) preg_match('/\bnew year/', $text) => self::range(...self::yearly(12, 31, 1, 1, $today)),
            (bool) preg_match('/\b(?:in|for|during|of|over)\s+('.self::MONTH.')\b/', $text, $match) => self::month($match[1], $today),
            default => null,
        };
    }

    private static function dayOf(int $day, string $month, CarbonImmutable $today): ?CarbonImmutable
    {
        $number = self::monthNumber($month);

        if ($number === null || ! checkdate($number, $day, $today->year)) {
            return null;
        }

        $date = CarbonImmutable::create($today->year, $number, $day)->startOfDay();

        if ($date->lessThan($today->subDays(7))) {
            $next = $today->year + 1;

            return checkdate($number, $day, $next) ? CarbonImmutable::create($next, $number, $day)->startOfDay() : null;
        }

        return $date;
    }

    /**
     * @return array{from: string, to: string}|null
     */
    private static function month(string $month, CarbonImmutable $today): ?array
    {
        $number = self::monthNumber($month);

        if ($number === null) {
            return null;
        }

        $start = CarbonImmutable::create($today->year, $number, 1)->startOfDay();

        if ($start->endOfMonth()->lessThan($today)) {
            $start = $start->addYear();
        }

        return self::range(max($start, $today), $start->endOfMonth()->startOfDay());
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private static function yearly(int $fromMonth, int $fromDay, int $toMonth, int $toDay, CarbonImmutable $today): array
    {
        $from = CarbonImmutable::create($today->year, $fromMonth, $fromDay)->startOfDay();
        $to = CarbonImmutable::create($today->year + ($toMonth < $fromMonth ? 1 : 0), $toMonth, $toDay)->startOfDay();

        if ($to->lessThan($today)) {
            $from = $from->addYear();
            $to = $to->addYear();
        }

        return [$from, $to];
    }

    private static function monthNumber(string $month): ?int
    {
        $index = array_search(substr($month, 0, 3), ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'], true);

        return $index === false ? null : $index + 1;
    }

    /**
     * @return array{from: string, to: string}
     */
    private static function range(CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($to->lessThan($from)) {
            [$from, $to] = [$to, $from];
        }

        if ($from->diffInDays($to) >= self::MAX_NIGHTS) {
            $to = $from->addDays(self::MAX_NIGHTS - 1);
        }

        return ['from' => $from->toDateString(), 'to' => $to->toDateString()];
    }
}
