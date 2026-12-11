<?php

declare(strict_types=1);

namespace App\Domain\Reports\Support;

use App\Domain\Reports\DataObjects\ReportParameters;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * How a report's period is cut up to be drawn over time.
 *
 * By the day for a month or so, by the week for a quarter, by the month for
 * anything longer: past about sixty bars a chart is a texture rather than a
 * set of figures somebody can point at.
 *
 * Weeks are counted from the first day of the period rather than from a
 * Monday. That way the first bucket is never a stub of two days, and a
 * comparison period of the same length lines up with this one bucket for
 * bucket — the third week of this period against the third week of the last.
 * Months are calendar months, clipped to the period at either end.
 *
 * The same buckets are available as SQL, for reports that group in the
 * database, and as PHP, for reports whose rows already carry a date. Both
 * produce the bucket's first day, so the two can never disagree about which
 * bucket a day belongs to.
 */
final class ReportBuckets
{
    public const DAY = 'day';

    public const WEEK = 'week';

    public const MONTH = 'month';

    private function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly string $size,
    ) {
        if (! in_array($size, [self::DAY, self::WEEK, self::MONTH], true)) {
            throw new InvalidArgumentException(sprintf('There is no bucket called "%s".', $size));
        }
    }

    /**
     * The buckets that suit the period's length.
     */
    public static function for(ReportParameters $parameters): self
    {
        $days = $parameters->days();

        return new self(
            $parameters->from,
            $parameters->to,
            match (true) {
                $days <= 45 => self::DAY,
                $days <= 120 => self::WEEK,
                default => self::MONTH,
            },
        );
    }

    /**
     * Calendar months, whatever the period's length.
     *
     * For figures that only exist by the month, such as owner statements:
     * cutting them by the day would draw a whole month's earnings on its
     * first day and nothing on the other thirty.
     */
    public static function monthly(ReportParameters $parameters): self
    {
        return new self($parameters->from, $parameters->to, self::MONTH);
    }

    /**
     * Every bucket in the period, in order, empty ones included.
     *
     * @return list<array{start: string, end: string}>
     */
    public function all(): array
    {
        $buckets = [];

        for ($start = $this->from; $start->lessThanOrEqualTo($this->to); $start = $next) {
            $next = match ($this->size) {
                self::DAY => $start->addDay(),
                self::WEEK => $start->addDays(7),
                self::MONTH => $start->startOfMonth()->addMonthNoOverflow(),
            };

            $end = $next->subDay();

            $buckets[] = [
                'start' => $start->toDateString(),
                'end' => ($end->greaterThan($this->to) ? $this->to : $end)->toDateString(),
            ];
        }

        return $buckets;
    }

    /**
     * The first day of the bucket a date falls in.
     */
    public function startOf(string|CarbonInterface $date): string
    {
        $day = CarbonImmutable::parse($date)->startOfDay();

        // A date outside the period belongs to the bucket at that end: an
        // owner statement that began before the period still counts in it.
        $day = $day->lessThan($this->from) ? $this->from : ($day->greaterThan($this->to) ? $this->to : $day);

        return match ($this->size) {
            self::DAY => $day->toDateString(),
            self::WEEK => $this->from->addDays(intdiv((int) $this->from->diffInDays($day), 7) * 7)->toDateString(),
            self::MONTH => ($day->startOfMonth()->lessThan($this->from) ? $this->from : $day->startOfMonth())->toDateString(),
        };
    }

    /**
     * The same as startOf(), as a Postgres expression over a date column.
     *
     * The period's first day is written into the expression rather than bound,
     * because Postgres only recognises a GROUP BY expression as the selected
     * one when the two are written identically, and two placeholders are not.
     * It comes from a CarbonImmutable, so it is always a bare Y-m-d.
     */
    public function sql(string $column): string
    {
        $from = $this->from->toDateString();

        return match ($this->size) {
            self::DAY => "(({$column})::date)",
            self::WEEK => "(DATE '{$from}' + ((({$column})::date - DATE '{$from}') / 7) * 7)",
            self::MONTH => "greatest(date_trunc('month', ({$column})::date)::date, DATE '{$from}')",
        };
    }

    /**
     * One point per bucket, from values summed under each bucket's first day.
     *
     * @param  array<string, array<string, mixed>>  $sums  keyed by bucket start
     * @param  callable(array<string, mixed>): array<string, mixed>  $values  given a bucket's sums (empty when nothing fell in it)
     * @return list<array{start: string, end: string, values: array<string, mixed>}>
     */
    public function points(array $sums, callable $values): array
    {
        return array_map(
            fn (array $bucket): array => $bucket + ['values' => $values($sums[$bucket['start']] ?? [])],
            $this->all(),
        );
    }
}
