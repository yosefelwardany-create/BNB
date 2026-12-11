<?php

declare(strict_types=1);

namespace App\Domain\Reports\DataObjects;

/**
 * A report's period drawn over time.
 *
 * One point per bucket — day, week or month — with every bucket present,
 * empty ones included, so a quiet week is drawn as a quiet week rather than
 * closed up as if it had not happened. The values sit under their own key
 * rather than beside `start` and `end`, so a column named after a booking
 * source can never collide with them.
 *
 * Columns are described the way a report's are, so the screen can format a
 * series it has never seen.
 */
final class ReportSeries
{
    /**
     * @param  list<array{key: string, label: string, type: string}>  $columns
     * @param  list<array{start: string, end: string, values: array<string, mixed>}>  $points
     */
    public function __construct(
        public readonly string $bucket,
        public readonly array $columns,
        public readonly array $points,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'bucket' => $this->bucket,
            'columns' => $this->columns,
            'points' => $this->points,
        ];
    }
}
