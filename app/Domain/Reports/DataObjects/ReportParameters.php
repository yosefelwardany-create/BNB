<?php

declare(strict_types=1);

namespace App\Domain\Reports\DataObjects;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What a report was asked for.
 *
 * A value object rather than a loose array so that a saved report, a scheduled
 * run and an ad-hoc request all hand the report the same shape — and so a
 * report stored in January and run in June is unambiguous about which period
 * it means.
 */
final class ReportParameters
{
    /** The same number of days immediately before; whole months against the months before them. */
    public const COMPARE_PREVIOUS_PERIOD = 'previous_period';

    /** The same dates a year earlier. */
    public const COMPARE_LAST_YEAR = 'same_period_last_year';

    /** @var array<string, string> */
    public const COMPARISONS = [
        self::COMPARE_PREVIOUS_PERIOD => 'Previous period',
        self::COMPARE_LAST_YEAR => 'Same period last year',
    ];

    /**
     * @param  array<string, mixed>  $filters
     */
    public function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly array $filters = [],
    ) {}

    /**
     * Build from request or stored input.
     *
     * Relative periods are resolved at run time, not at save time. A report
     * saved as "last month" must mean last month whenever it runs, and
     * freezing the dates at save time is how a scheduled monthly report ends
     * up sending the same January figures every month for a year.
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromArray(array $input): self
    {
        $today = CarbonImmutable::today();

        [$from, $to] = match ($input['period'] ?? null) {
            'today' => [$today, $today],
            'yesterday' => [$today->subDay(), $today->subDay()],
            'last_7_days' => [$today->subDays(6), $today],
            'last_30_days' => [$today->subDays(29), $today],
            'this_month' => [$today->startOfMonth(), $today->endOfMonth()],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'this_year' => [$today->startOfYear(), $today->endOfYear()],
            'last_year' => [$today->subYear()->startOfYear(), $today->subYear()->endOfYear()],
            'next_30_days' => [$today, $today->addDays(29)],
            'next_90_days' => [$today, $today->addDays(89)],
            default => [
                isset($input['from']) ? CarbonImmutable::parse($input['from'])->startOfDay() : $today->startOfMonth(),
                isset($input['to']) ? CarbonImmutable::parse($input['to'])->startOfDay() : $today,
            ],
        };

        return new self(
            from: $from->startOfDay(),
            to: $to->startOfDay(),
            filters: array_diff_key($input, array_flip(['period', 'from', 'to'])),
        );
    }

    /**
     * The period this one is compared with, holding the same filters.
     *
     * Only the dates move. The comparison is then the same report run a
     * second time, so a change between the two periods is a change in the
     * business rather than a difference between two ways of doing the sums.
     *
     * "Previous period" means what a person means by it. Thirty days are
     * compared with the thirty before them; a whole month with the whole
     * month before it, so March is set against February rather than against
     * the 31 days that would start on the 29th of January in a leap year.
     *
     * "Same period last year" keeps the shape of the dates: the 29th of
     * February, which has no twin, becomes the 28th, and a period that ends on
     * the last day of a month ends on the last day of that month a year
     * earlier, however many days it has.
     */
    public function comparedWith(string $mode): self
    {
        [$from, $to] = match ($mode) {
            self::COMPARE_PREVIOUS_PERIOD => $this->previousPeriod(),
            self::COMPARE_LAST_YEAR => $this->samePeriodLastYear(),
            default => throw new InvalidArgumentException(sprintf('There is no comparison called "%s".', $mode)),
        };

        return new self(from: $from, to: $to, filters: $this->filters);
    }

    /** Whether the period starts on the first of a month and ends on the last day of one. */
    public function coversWholeMonths(): bool
    {
        return $this->from->day === 1 && $this->to->isLastOfMonth();
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function previousPeriod(): array
    {
        if ($this->coversWholeMonths()) {
            $months = ($this->to->year * 12 + $this->to->month) - ($this->from->year * 12 + $this->from->month) + 1;

            return [$this->from->subMonthsNoOverflow($months), $this->from->subDay()];
        }

        return [$this->from->subDays($this->days()), $this->from->subDay()];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function samePeriodLastYear(): array
    {
        $from = $this->from->subYearNoOverflow();
        $to = $this->to->subYearNoOverflow();

        if ($this->to->isLastOfMonth()) {
            $to = $to->endOfMonth()->startOfDay();
        }

        return [$from, $to];
    }

    public function filter(string $key, mixed $default = null): mixed
    {
        return $this->filters[$key] ?? $default;
    }

    /**
     * @return list<string>
     */
    public function propertyIds(): array
    {
        return array_values((array) ($this->filters['property_ids'] ?? []));
    }

    /**
     * The same period with these filters in place of its own.
     *
     * @param  array<string, mixed>  $filters
     */
    public function withFilters(array $filters): self
    {
        return new self(from: $this->from, to: $this->to, filters: $filters + $this->filters);
    }

    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from->toDateString(),
            'to' => $this->to->toDateString(),
            'filters' => $this->filters,
        ];
    }
}
