<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant;

use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * How the pricing bot writes figures: plain words, plain ASCII.
 */
final class Wording
{
    private const DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /** 0.183 as "18%". */
    public static function percent(?float $share): string
    {
        return $share === null ? 'unknown' : round($share * 100).'%';
    }

    /** 12.5 as "12.5%", 10.0 as "10%". */
    public static function points(float $percent): string
    {
        $rounded = round($percent, 1);

        return (floor($rounded) === $rounded ? (string) (int) $rounded : (string) $rounded).'%';
    }

    /** Minor units as "145.00 EUR". */
    public static function money(int $minor, string $currency): string
    {
        return Money::of($minor, $currency)->toDecimal().' '.strtoupper($currency);
    }

    /** Minor units as a number in major units, for the API. */
    public static function major(int $minor, string $currency): float
    {
        return (float) Money::of($minor, $currency)->toDecimal();
    }

    /** "Fri 9 Jan". */
    public static function day(string $date): string
    {
        return CarbonImmutable::parse($date)->format('D j M');
    }

    /** "9 to 12 Jan", "28 Dec to 3 Jan", or one day. */
    public static function span(string $from, string $to): string
    {
        if ($from === $to) {
            return self::day($from);
        }

        $start = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);

        if ($start->format('Y-m') === $end->format('Y-m')) {
            return $start->format('j').' to '.$end->format('j M');
        }

        return $start->format('j M').' to '.$end->format('j M');
    }

    public static function nights(int $count): string
    {
        return $count === 1 ? '1 night' : $count.' nights';
    }

    public static function stays(int $count): string
    {
        return $count === 1 ? '1 booking' : $count.' bookings';
    }

    /**
     * The weekend as words: "Friday and Saturday nights".
     *
     * @param  list<int>  $days
     */
    public static function weekend(array $days): string
    {
        sort($days);
        $names = array_map(fn (int $day): string => self::DAY_NAMES[$day % 7], $days);

        if (count($names) <= 1) {
            return ($names[0] ?? 'Weekend').' nights';
        }

        $last = array_pop($names);

        return implode(', ', $names).' and '.$last.' nights';
    }

    /**
     * Replace typographic punctuation with plain ASCII, for text the bot
     * did not write itself (a model's wording).
     */
    public static function ascii(string $text): string
    {
        $text = strtr($text, [
            "\u{2014}" => ', ', "\u{2013}" => '-', "\u{2012}" => '-', "\u{2212}" => '-',
            "\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"',
            "\u{2026}" => '...', "\u{2022}" => '-', "\u{00A0}" => ' ', "\u{2009}" => ' ',
            "\u{202F}" => ' ', "\u{00D7}" => 'x', "\u{2192}" => '->', "\u{20AC}" => 'EUR ',
        ]);

        // Other symbols outside ASCII (emoji and the like) go; letters stay,
        // so a property's own name keeps its accents.
        $text = (string) preg_replace('/[^\x09\x0A\x0D\x20-\x7E\p{L}\p{M}\p{N}]/u', '', $text);

        return trim((string) preg_replace('/[ \t]+\n/', "\n", $text));
    }
}
