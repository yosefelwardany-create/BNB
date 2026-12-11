<?php

declare(strict_types=1);

namespace App\Domain\Reports\Reports;

use App\Domain\Reports\DataObjects\ReportParameters;
use App\Domain\Reports\DataObjects\ReportResult;
use App\Domain\Reports\DataObjects\ReportSeries;
use App\Domain\Reports\Support\ReportBuckets;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Whether the work got done, and on time.
 *
 * "Completed" alone flatters: a clean finished at four when the guest arrived
 * at three was completed and was also a failure. So lateness is measured
 * against the due time rather than counted as a binary, and the two are
 * reported side by side.
 */
class HousekeepingReport extends AbstractReport
{
    /**
     * The four counts the report is made of. Late means finished after it was
     * due — not merely finished. Shared by the report and its series, so the
     * chart counts exactly what the table does.
     */
    private const COUNTS = 'count(*) as total, '
        ."count(*) filter (where t.status = 'completed') as completed, "
        ."count(*) filter (where t.status = 'cancelled') as cancelled, "
        ."count(*) filter (where t.status = 'completed' and t.completed_at > t.due_at) as completed_late";

    public function key(): string
    {
        return 'housekeeping';
    }

    public function name(): string
    {
        return 'Housekeeping and maintenance performance';
    }

    public function description(): string
    {
        return 'Tasks by kind and assignee, with completion rates and how often work finished after it was due.';
    }

    public function category(): string
    {
        return 'Operations';
    }

    public function permission(): string
    {
        return 'tasks.view';
    }

    public function columns(): array
    {
        return [
            $this->column('assignee', 'Assigned to'),
            $this->column('kind', 'Kind'),
            $this->column('total', 'Tasks', 'integer'),
            $this->column('completed', 'Completed', 'integer'),
            $this->column('cancelled', 'Cancelled', 'integer'),
            $this->column('outstanding', 'Outstanding', 'integer'),
            $this->column('completed_late', 'Finished late', 'integer'),
            $this->column('on_time_rate', 'On time', 'percentage'),
        ];
    }

    public function run(ReportParameters $parameters): ReportResult
    {
        $rows = $this->tasks($parameters)
            ->leftJoin('users as u', 'u.id', '=', 't.assigned_to_id')
            ->groupBy('t.assigned_to_id', 'u.first_name', 'u.last_name', 't.kind')
            ->selectRaw(
                "t.assigned_to_id, coalesce(u.first_name || ' ' || u.last_name, 'Unassigned') as assignee, t.kind, "
                .self::COUNTS
            )
            ->orderByDesc('total')
            ->get();

        $totals = ['total' => 0, 'completed' => 0, 'cancelled' => 0, 'completed_late' => 0];

        $mapped = $rows->map(function (object $row) use (&$totals): array {
            $total = (int) $row->total;
            $completed = (int) $row->completed;
            $cancelled = (int) $row->cancelled;
            $late = (int) $row->completed_late;

            $totals['total'] += $total;
            $totals['completed'] += $completed;
            $totals['cancelled'] += $cancelled;
            $totals['completed_late'] += $late;

            return [
                // Not a column, so not in the export: what matches the row to
                // the same person's work in another period.
                'assignee_id' => $row->assigned_to_id,
                'assignee' => $row->assignee,
                'kind' => $row->kind,
                'total' => $total,
                'completed' => $completed,
                'cancelled' => $cancelled,
                // Neither done nor abandoned: the ones somebody has to chase.
                'outstanding' => $total - $completed - $cancelled,
                'completed_late' => $late,
                // Measured against work that was actually completed, so a
                // cleaner with outstanding work is not credited with being
                // punctual about it.
                'on_time_rate' => $this->percentage($completed - $late, $completed),
            ];
        })->all();

        return new ReportResult(
            rows: $mapped,
            totals: [
                'assignee' => 'Everyone',
                'kind' => null,
                'total' => $totals['total'],
                'completed' => $totals['completed'],
                'cancelled' => $totals['cancelled'],
                'outstanding' => $totals['total'] - $totals['completed'] - $totals['cancelled'],
                'completed_late' => $totals['completed_late'],
                'on_time_rate' => $this->percentage(
                    $totals['completed'] - $totals['completed_late'],
                    $totals['completed'],
                ),
            ],
            notes: [
                'Counted by due date, so a task created late still appears against the day it was needed.',
                'Late means finished after its due time. A clean finished at four for a three o\'clock arrival was completed and was also a failure.',
                'On-time rate is measured against completed work only; outstanding tasks are reported separately rather than counted as punctual.',
            ],
        );
    }

    public function rowKey(): array
    {
        return ['assignee_id', 'kind'];
    }

    public function directions(): array
    {
        return [
            'completed' => 'up',
            'cancelled' => 'down',
            'outstanding' => 'down',
            'completed_late' => 'down',
            'on_time_rate' => 'up',
        ];
    }

    /**
     * Work due per day, week or month: done on time, done late, still
     * outstanding, or cancelled. The four add up to every task due.
     */
    public function series(ReportParameters $parameters, ReportResult $result): ReportSeries
    {
        $buckets = ReportBuckets::for($parameters);
        $bucket = $buckets->sql('t.due_at');

        $sums = $this->tasks($parameters)
            ->selectRaw("{$bucket} as bucket_start, ".self::COUNTS)
            ->groupByRaw($bucket)
            ->get()
            ->keyBy(fn (object $row): string => (string) $row->bucket_start)
            ->map(fn (object $row): array => (array) $row)
            ->all();

        return new ReportSeries(
            bucket: $buckets->size,
            columns: [
                $this->column('on_time', 'On time', 'integer'),
                $this->column('completed_late', 'Finished late', 'integer'),
                $this->column('outstanding', 'Outstanding', 'integer'),
                $this->column('cancelled', 'Cancelled', 'integer'),
                $this->column('total', 'Tasks', 'integer'),
                $this->column('on_time_rate', 'On time', 'percentage'),
            ],
            points: $buckets->points($sums, function (array $sum): array {
                $total = (int) ($sum['total'] ?? 0);
                $completed = (int) ($sum['completed'] ?? 0);
                $cancelled = (int) ($sum['cancelled'] ?? 0);
                $late = (int) ($sum['completed_late'] ?? 0);

                return [
                    'on_time' => $completed - $late,
                    'completed_late' => $late,
                    'outstanding' => $total - $completed - $cancelled,
                    'cancelled' => $cancelled,
                    'total' => $total,
                    'on_time_rate' => $this->percentage($completed - $late, $completed),
                ];
            }),
        );
    }

    /**
     * The tasks the report covers, before they are grouped.
     *
     * Counted by due date, so a task created late still appears against the
     * day it was needed.
     */
    private function tasks(ReportParameters $parameters): Builder
    {
        return DB::table('tasks as t')
            ->where('t.organization_id', $this->organizationId())
            ->whereNull('t.deleted_at')
            ->whereBetween(DB::raw('t.due_at::date'), [
                $parameters->from->toDateString(),
                $parameters->to->toDateString(),
            ])
            ->when(
                $parameters->propertyIds() !== [],
                fn ($q) => $q->whereIn('t.property_id', $parameters->propertyIds()),
            );
    }
}
