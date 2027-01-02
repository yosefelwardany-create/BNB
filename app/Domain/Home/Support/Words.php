<?php

declare(strict_types=1);

namespace App\Domain\Home\Support;

use App\Domain\Properties\Models\Property;
use Carbon\CarbonImmutable;

/** Small pieces of wording Home uses everywhere. */
final class Words
{
    private const NUMBERS = ['No', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten'];

    /**
     * "EUR 1,816.64": an amount is never said without its currency.
     *
     * @param  array{currency: string, formatted: string}  $money
     */
    public static function money(array $money): string
    {
        [$whole, $fraction] = [...explode('.', $money['formatted'], 2), null];

        return $money['currency'].' '.preg_replace('/\B(?=(?:\d{3})+$)/', ',', $whole).($fraction === null ? '' : '.'.$fraction);
    }

    /** @param  list<string>  $items */
    public static function list(array $items, int $most = 3): string
    {
        $items = array_values($items);
        $count = count($items);

        if ($count <= 1) {
            return $items[0] ?? '';
        }

        if ($count > $most) {
            $more = $count - ($most - 1);

            return implode(', ', array_slice($items, 0, $most - 1)).' and '.$more.' more';
        }

        return implode(', ', array_slice($items, 0, -1)).' and '.$items[$count - 1];
    }

    public static function count(int $count, string $one, ?string $many = null): string
    {
        return $count.' '.($count === 1 ? $one : ($many ?? $one.'s'));
    }

    /** "Three guests", for the start of a sentence. */
    public static function spelled(int $count, string $one, ?string $many = null): string
    {
        return (self::NUMBERS[$count] ?? (string) $count).' '.($count === 1 ? $one : ($many ?? $one.'s'));
    }

    /** "in 42 minutes", "3 hours ago", "now". */
    public static function until(CarbonImmutable $moment, ?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now();
        $minutes = (int) round(($moment->getTimestamp() - $now->getTimestamp()) / 60);
        $size = abs($minutes);

        $words = match (true) {
            $size < 1 => null,
            $size < 60 => self::count($size, 'minute'),
            $size < 48 * 60 => self::count((int) round($size / 60), 'hour'),
            default => self::count((int) round($size / 1440), 'day'),
        };

        return $words === null ? 'now' : ($minutes > 0 ? 'in '.$words : $words.' ago');
    }

    /** "15:00", "tomorrow 15:00", "4 Jan 15:00", in the property's own time. */
    public static function localTime(CarbonImmutable $moment, Property $property): string
    {
        $local = $moment->setTimezone($property->timezone ?: 'UTC');
        $today = $property->localNow()->toDateString();

        return match (true) {
            $local->toDateString() === $today => $local->format('H:i'),
            $local->toDateString() === CarbonImmutable::parse($today)->addDay()->toDateString() => 'tomorrow '.$local->format('H:i'),
            default => $local->format('j M H:i'),
        };
    }

    public static function date(CarbonImmutable $date): string
    {
        return $date->format('j M Y');
    }

    /** "1 – 31 Dec 2026". */
    public static function period(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return match (true) {
            $from->isSameDay($to) => $from->format('j M Y'),
            $from->format('Y-m') === $to->format('Y-m') => $from->format('j').'–'.$to->format('j M Y'),
            $from->year === $to->year => $from->format('j M').' – '.$to->format('j M Y'),
            default => $from->format('j M Y').' – '.$to->format('j M Y'),
        };
    }
}
