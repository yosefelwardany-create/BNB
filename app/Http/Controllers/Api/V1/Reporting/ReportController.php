<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Reporting;

use App\Domain\Reports\Contracts\ChartableReport;
use App\Domain\Reports\Contracts\ReportInterface;
use App\Domain\Reports\DataObjects\ReportParameters;
use App\Domain\Reports\Services\ReportExporter;
use App\Domain\Reports\Services\ReportRegistry;
use App\Domain\Reports\Services\ReportRunner;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Running reports.
 *
 * The catalogue is filtered to what the caller may actually run, rather than
 * listing everything and refusing later. A list of reports somebody cannot
 * open is an invitation to ask why, and the answer — "you are not allowed to
 * see owner payouts" — is a conversation better had by the person who set the
 * roles.
 *
 * Each report declares its own permission. An occupancy report and an owner
 * profit-and-loss are not the same disclosure, and a single `reports.view`
 * would make them so.
 */
class ReportController extends Controller
{
    public function __construct(
        private readonly ReportRegistry $registry,
        private readonly ReportRunner $runner,
        private readonly ReportExporter $exporter,
        private readonly AccessControl $access,
    ) {}

    /**
     * The reports this caller can run.
     */
    public function index(): JsonResponse
    {
        $this->authorize('reports.view');

        $user = $this->currentUser();

        $reports = array_values(array_filter(
            $this->registry->all(),
            fn (ReportInterface $report): bool => $user->isPlatformAdmin()
                || $this->access->allows($user, $report->permission()),
        ));

        return response()->json([
            'data' => array_map(fn (ReportInterface $report): array => [
                'key' => $report->key(),
                'name' => $report->name(),
                'description' => $report->description(),
                'category' => $report->category(),
                'columns' => $report->columns(),
            ] + $this->presentation($report), $reports),
        ]);
    }

    /**
     * How a report can be compared and drilled into, for the screen. Kept out
     * of the exporter's payload, which scheduled deliveries send as it is.
     *
     * @return array<string, mixed>
     */
    private function presentation(ReportInterface $report): array
    {
        if (! $report instanceof ChartableReport) {
            return [];
        }

        return [
            'row_key' => $report->rowKey(),
            'directions' => (object) $report->directions(),
            'drill' => $report->drill(),
            'by_property' => $report->byProperty(),
        ];
    }

    /**
     * Run a report and return its rows.
     *
     * Two optional extras, for the screen and nothing else. `compare` runs the
     * same report a second time over another period — the same code and the
     * same rules, so the difference between the two is the business and not
     * the arithmetic — and `series=1` adds the period drawn over time. Neither
     * becomes one of the report's filters, so neither can end up in a saved
     * report or a scheduled file.
     */
    public function run(Request $request, string $key): JsonResponse
    {
        $this->authorize('reports.view');

        abort_unless($this->registry->has($key), 404, sprintf('There is no report named "%s".', $key));

        $report = $this->registry->make($key);

        $view = $request->validate([
            'compare' => ['sometimes', 'nullable', 'string', Rule::in(['none', ...array_keys(ReportParameters::COMPARISONS)])],
            'series' => ['sometimes', 'boolean'],
        ]);

        $parameters = $this->parameters($request, $report);

        $result = $this->runner->run($key, $parameters, $this->currentUser());

        $payload = $this->exporter->toArray($report, $result)
            + ['parameters' => $parameters->toArray()];

        if (! $report instanceof ChartableReport) {
            return response()->json($payload);
        }

        $payload['report'] += $this->presentation($report);

        $withSeries = (bool) ($view['series'] ?? false);

        if ($withSeries) {
            $payload['series'] = $report->series($parameters, $result)->toArray();
        }

        $mode = $view['compare'] ?? 'none';

        if ($mode !== 'none') {
            $payload['comparison'] = $this->comparison($key, $report, $parameters->comparedWith($mode), $mode, $withSeries);
        }

        return response()->json($payload);
    }

    /**
     * Run a report and stream it as a file.
     *
     * Streamed rather than built in memory: a year of arrivals across a large
     * portfolio is tens of thousands of rows, and holding the whole CSV in a
     * string before sending it is how a report takes the process down.
     */
    public function export(Request $request, string $key): StreamedResponse
    {
        $this->authorize('reports.export');

        abort_unless($this->registry->has($key), 404, sprintf('There is no report named "%s".', $key));

        $report = $this->registry->make($key);
        $parameters = $this->parameters($request, $report);
        $result = $this->runner->run($key, $parameters, $this->currentUser());

        $csv = $this->exporter->toCsv($report, $result);

        $filename = sprintf(
            '%s-%s-to-%s.csv',
            $report->key(),
            $parameters->from->toDateString(),
            $parameters->to->toDateString(),
        );

        return response()->streamDownload(
            function () use ($csv): void {
                // A BOM, so Excel opens a UTF-8 file as UTF-8 rather than as
                // whatever the machine's locale happens to be. Without it,
                // every accented property name arrives mangled.
                echo "\xEF\xBB\xBF".$csv;
            },
            $filename,
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }

    /**
     * The period and filters, validated against what the report declares.
     */
    private function parameters(Request $request, ReportInterface $report): ReportParameters
    {
        $data = $request->validate(array_merge([
            // A named period or explicit dates. Named periods are resolved
            // now rather than stored, so "last month" always means last month.
            'period' => ['sometimes', 'string', 'in:today,yesterday,last_7_days,last_30_days,this_month,last_month,this_year,last_year,next_30_days,next_90_days'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'property_ids' => ['sometimes', 'array'],
            'property_ids.*' => ['string', 'size:26'],
        ], $report->parameterRules()));

        $parameters = ReportParameters::fromArray($data);

        abort_if(
            $parameters->days() > 1100,
            422,
            'A report may cover at most three years. Narrow the period or export in parts.',
        );

        return $this->withinReach($parameters, $report);
    }

    /**
     * The same report over the comparison period.
     *
     * Run through the runner exactly as the main period was. A comparison
     * period that cannot be added up — a booking last year in another
     * currency, say — is reported as such beside a main period that can,
     * rather than failing the whole screen or quietly showing nothing.
     *
     * @return array<string, mixed>
     */
    private function comparison(
        string $key,
        ChartableReport&ReportInterface $report,
        ReportParameters $parameters,
        string $mode,
        bool $withSeries,
    ): array {
        $comparison = [
            'mode' => $mode,
            'label' => ReportParameters::COMPARISONS[$mode],
            'from' => $parameters->from->toDateString(),
            'to' => $parameters->to->toDateString(),
        ];

        try {
            $result = $this->runner->run($key, $parameters, $this->currentUser());
        } catch (ValidationException $exception) {
            return $comparison + [
                'rows' => null,
                'totals' => null,
                'error' => collect($exception->errors())->flatten()->first() ?? $exception->getMessage(),
            ];
        }

        $comparison += $result->toArray();

        if ($withSeries) {
            $comparison['series'] = $report->series($parameters, $result)->toArray();
        }

        return $comparison;
    }

    /**
     * Keep a member who is restricted to some properties to those properties.
     *
     * Asking for a property outside their list is refused rather than
     * answered with zeros, which would read as "that property earned
     * nothing". Asking for none is narrowed to their list, so a portfolio
     * total never adds up properties they cannot open — and an empty list is
     * refused outright, because to a report "no properties" means "all of
     * them".
     *
     * Owner statements are not filtered by property (one can cover several),
     * so they are governed by their own permission alone, as before.
     */
    private function withinReach(ReportParameters $parameters, ReportInterface $report): ReportParameters
    {
        if ($report instanceof ChartableReport && ! $report->byProperty()) {
            return $parameters;
        }

        $allowed = $this->access->restrictedPropertyIds($this->currentUser());

        if ($allowed === null) {
            return $parameters;
        }

        abort_if($allowed === [], 403, 'You are not assigned to any properties, so there is nothing to report on.');

        $asked = $parameters->propertyIds();

        abort_if(
            array_diff($asked, $allowed) !== [],
            403,
            'You can only report on the properties you are assigned to.',
        );

        return $asked === []
            ? $parameters->withFilters(['property_ids' => array_values($allowed)])
            : $parameters;
    }
}
