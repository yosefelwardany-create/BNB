<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Automation\Services\ScheduledAutomationPlanner;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * When a scheduled message goes, said the way people say it.
 *
 * "Two days before check-in at 10:00", "tomorrow at 09:00", "on 31 December
 * at 10:00". The anchor picks the starting moment (now, the guest's arrival,
 * their departure, or a fixed date), the offset moves it by whole minutes, and
 * an optional time of day then replaces the clock time. Every step happens on
 * the property's own clock: ten in the morning in Toronto is not ten in the
 * morning on the server.
 *
 * The same arithmetic as the automation rules' time triggers
 * ({@see ScheduledAutomationPlanner}), which
 * call {@see self::shift()}, so "three days before check-in at 10am" cannot
 * mean two different moments in two parts of the product.
 */
final class ScheduleTiming
{
    public const ANCHOR_NOW = 'now';

    public const ANCHOR_CHECK_IN = 'check_in';

    public const ANCHOR_CHECK_OUT = 'check_out';

    public const ANCHOR_ABSOLUTE = 'absolute';

    public const ANCHORS = [self::ANCHOR_NOW, self::ANCHOR_CHECK_IN, self::ANCHOR_CHECK_OUT, self::ANCHOR_ABSOLUTE];

    private function __construct(
        public readonly string $anchor,
        public readonly int $offsetMinutes,
        public readonly ?string $time,
        public readonly ?string $at,
    ) {}

    /**
     * The choices offered first, in the order people reach for them.
     *
     * @return array<string, array{label: string, timing: array<string, mixed>}>
     */
    public static function quickPicks(): array
    {
        return [
            'in_1_hour' => ['label' => 'In 1 hour', 'timing' => ['anchor' => self::ANCHOR_NOW, 'offset_minutes' => 60]],
            'tomorrow_morning' => ['label' => 'Tomorrow morning', 'timing' => ['anchor' => self::ANCHOR_NOW, 'offset_minutes' => 1440, 'time' => '09:00']],
            'tomorrow_evening' => ['label' => 'Tomorrow evening', 'timing' => ['anchor' => self::ANCHOR_NOW, 'offset_minutes' => 1440, 'time' => '18:00']],
            'day_before_check_in' => ['label' => 'Day before check-in', 'timing' => ['anchor' => self::ANCHOR_CHECK_IN, 'offset_minutes' => -1440, 'time' => '10:00']],
            'check_in_morning' => ['label' => 'Check-in morning', 'timing' => ['anchor' => self::ANCHOR_CHECK_IN, 'offset_minutes' => 0, 'time' => '09:00']],
            'day_after_check_in' => ['label' => 'Day after check-in', 'timing' => ['anchor' => self::ANCHOR_CHECK_IN, 'offset_minutes' => 1440, 'time' => '10:00']],
            'day_before_check_out' => ['label' => 'Day before check-out', 'timing' => ['anchor' => self::ANCHOR_CHECK_OUT, 'offset_minutes' => -1440, 'time' => '18:00']],
            'check_out_day' => ['label' => 'Check-out day', 'timing' => ['anchor' => self::ANCHOR_CHECK_OUT, 'offset_minutes' => 0, 'time' => '09:00']],
            'after_check_out' => ['label' => 'After check-out', 'timing' => ['anchor' => self::ANCHOR_CHECK_OUT, 'offset_minutes' => 120]],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidArgumentException when the rule cannot be read
     */
    public static function fromArray(array $data): self
    {
        $anchor = $data['anchor'] ?? null;

        if (! is_string($anchor) || ! in_array($anchor, self::ANCHORS, true)) {
            throw new InvalidArgumentException('Choose when it is sent: from now, from check-in, from check-out or on a date.');
        }

        $offset = $data['offset_minutes'] ?? 0;

        if (! is_numeric($offset) || abs((int) $offset) > 366 * 1440) {
            throw new InvalidArgumentException('The offset must be within a year.');
        }

        $time = $data['time'] ?? null;

        if ($time === '') {
            $time = null;
        }

        if ($time !== null && (! is_string($time) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1)) {
            throw new InvalidArgumentException('The time of day must be written as HH:MM, for example 09:30.');
        }

        $at = $data['at'] ?? null;

        if ($anchor === self::ANCHOR_ABSOLUTE) {
            if (! is_string($at) || preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}$/', $at) !== 1) {
                throw new InvalidArgumentException('Choose the date and time it is sent.');
            }

            return new self($anchor, 0, null, str_replace('T', ' ', $at));
        }

        return new self($anchor, (int) $offset, $time, null);
    }

    /**
     * @return array{anchor: string, offset_minutes: int, time: string|null, at: string|null}
     */
    public function toArray(): array
    {
        return [
            'anchor' => $this->anchor,
            'offset_minutes' => $this->offsetMinutes,
            'time' => $this->time,
            'at' => $this->at,
        ];
    }

    /** Whether the rule is about a stay, so it means nothing without one. */
    public function needsStay(): bool
    {
        return $this->anchor === self::ANCHOR_CHECK_IN || $this->anchor === self::ANCHOR_CHECK_OUT;
    }

    /**
     * The moment, in UTC, or null when the rule needs a stay and there is none.
     *
     * The timezone is the reservation's property's when there is one, then
     * the one given, then the application's.
     */
    public function momentFor(?Reservation $reservation, ?string $timezone = null, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        $zone = $reservation?->property?->timezone ?: ($timezone ?: (string) config('app.timezone'));

        if ($this->anchor === self::ANCHOR_ABSOLUTE) {
            try {
                return CarbonImmutable::parse((string) $this->at, $zone)->utc();
            } catch (Throwable) {
                return null;
            }
        }

        if ($this->needsStay() && ($reservation === null || $reservation->property === null)) {
            return null;
        }

        $anchor = match ($this->anchor) {
            self::ANCHOR_CHECK_IN => $reservation?->arrivalMoment(),
            self::ANCHOR_CHECK_OUT => $reservation?->departureMoment(),
            default => ($now ?? CarbonImmutable::now())->second(0),
        };

        return $anchor === null ? null : self::shift($anchor, $zone, $this->offsetMinutes, $this->time);
    }

    /**
     * Move a moment by whole minutes, then set the clock time, both in a
     * timezone, and give it back in UTC.
     *
     * "Three days before check-in at 10am": the offset picks the day, the
     * time of day replaces the hour, on the property's clock.
     */
    public static function shift(
        CarbonImmutable|\DateTimeInterface|string $anchor,
        string $timezone,
        int $offsetMinutes,
        ?string $timeOfDay,
    ): CarbonImmutable {
        $moment = CarbonImmutable::parse($anchor)->setTimezone($timezone)->addMinutes($offsetMinutes);

        if ($timeOfDay !== null) {
            [$hour, $minute] = array_pad(array_map('intval', explode(':', $timeOfDay)), 2, 0);
            $moment = $moment->setTime($hour, $minute);
        }

        return $moment->utc();
    }

    /** The rule in words, for a list or a confirmation. */
    public function describe(): string
    {
        if ($this->anchor === self::ANCHOR_ABSOLUTE) {
            [$date, $clock] = explode(' ', (string) $this->at) + [1 => ''];

            return sprintf('On %s at %s', $date, $clock);
        }

        $at = $this->time === null ? '' : ' at '.$this->time;

        if ($this->anchor === self::ANCHOR_NOW) {
            if ($this->time === null) {
                return $this->offsetMinutes === 0 ? 'Now' : 'In '.$this->span(abs($this->offsetMinutes));
            }

            $days = intdiv($this->offsetMinutes, 1440);

            return match ($days) {
                0 => 'Today'.$at,
                1 => 'Tomorrow'.$at,
                default => sprintf('In %d days%s', $days, $at),
            };
        }

        $event = $this->anchor === self::ANCHOR_CHECK_IN ? 'check-in' : 'check-out';

        if ($this->offsetMinutes === 0) {
            return $this->time === null ? 'At '.$event : ucfirst($event).' day'.$at;
        }

        // With a time of day, only whole days matter: the clock is replaced.
        $minutes = $this->time === null
            ? abs($this->offsetMinutes)
            : abs(intdiv($this->offsetMinutes, 1440)) * 1440;

        if ($minutes === 0) {
            return ucfirst($event).' day'.$at;
        }

        return sprintf(
            '%s %s %s%s',
            $this->span($minutes),
            $this->offsetMinutes < 0 ? 'before' : 'after',
            $event,
            $at,
        );
    }

    /** "2 days", "1 hour", "1 day 3 hours", "45 minutes". */
    private function span(int $minutes): string
    {
        $days = intdiv($minutes, 1440);
        $hours = intdiv($minutes % 1440, 60);
        $rest = $minutes % 60;

        $parts = array_filter([
            $days > 0 ? $days.' '.($days === 1 ? 'day' : 'days') : null,
            $hours > 0 ? $hours.' '.($hours === 1 ? 'hour' : 'hours') : null,
            $rest > 0 ? $rest.' '.($rest === 1 ? 'minute' : 'minutes') : null,
        ]);

        return $parts === [] ? '0 minutes' : implode(' ', $parts);
    }
}
