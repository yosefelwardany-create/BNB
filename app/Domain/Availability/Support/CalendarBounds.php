<?php

declare(strict_types=1);

namespace App\Domain\Availability\Support;

use Carbon\CarbonImmutable;

/**
 * How far the calendar reaches: twelve months back and twelve months ahead
 * of today, in the organization's own timezone.
 *
 * Back, so a person can see who stayed last spring and what a night went
 * for; ahead, because that is as far as anybody sells. Further than either
 * way, a request is refused with the dates it may ask for rather than
 * quietly cut short: a calendar that clamped would draw the missing nights
 * as empty, and an empty night reads as free.
 *
 * One day of slack on both sides, because the browser works out "today" on
 * its own clock and the two can sit either side of midnight for a moment.
 *
 * A request's `to` is exclusive (the engine's nights run from `from` up to,
 * not including, `to`), so the last night anybody may see is `latest()` and
 * the furthest `to` is the day after it.
 */
final class CalendarBounds
{
    public const MONTHS = 12;

    private function __construct(private readonly CarbonImmutable $today) {}

    public static function for(?string $timezone, ?CarbonImmutable $now = null): self
    {
        $zone = $timezone !== null && $timezone !== '' ? $timezone : 'UTC';

        try {
            $today = ($now ?? CarbonImmutable::now())->setTimezone($zone);
        } catch (\Throwable) {
            $today = ($now ?? CarbonImmutable::now())->setTimezone('UTC');
        }

        return new self(CarbonImmutable::parse($today->toDateString())->startOfDay());
    }

    public function today(): CarbonImmutable
    {
        return $this->today;
    }

    /** The first night the calendar shows. */
    public function earliest(): CarbonImmutable
    {
        return $this->today->subMonthsNoOverflow(self::MONTHS);
    }

    /** The last night the calendar shows. */
    public function latest(): CarbonImmutable
    {
        return $this->today->addMonthsNoOverflow(self::MONTHS);
    }

    /**
     * Why a window of nights cannot be shown, or null when it can.
     *
     * @return array<string, string>|null field => message
     */
    public function refusal(CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        $message = sprintf(
            'The calendar reaches %d months back and %d months ahead: from %s to %s.',
            self::MONTHS,
            self::MONTHS,
            $this->earliest()->format('j M Y'),
            $this->latest()->format('j M Y'),
        );

        if ($from->lt($this->earliest()->subDay())) {
            return ['from' => $message];
        }

        // `to` is exclusive: the night before it is the last one shown.
        if ($to->gt($this->latest()->addDays(2))) {
            return ['to' => $message];
        }

        return null;
    }

    /**
     * @return array{earliest: string, latest: string, today: string}
     */
    public function toArray(): array
    {
        return [
            'earliest' => $this->earliest()->toDateString(),
            'latest' => $this->latest()->toDateString(),
            'today' => $this->today->toDateString(),
        ];
    }
}
