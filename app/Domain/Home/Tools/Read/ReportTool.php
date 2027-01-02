<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Reports\DataObjects\ReportParameters;
use App\Domain\Reports\Services\ReportRegistry;
use App\Domain\Reports\Services\ReportRunner;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Any report from the Reports page, run by the same engine for the exact
 * dates asked about. Each report's own permission decides who may read it.
 */
class ReportTool extends Looks
{
    private const TYPES = ['integer' => 'number', 'percentage' => 'percent', 'money' => 'money', 'date' => 'date', 'datetime' => 'datetime'];

    private const SHOWN = 30;

    public function __construct(
        private readonly ReportRunner $runner,
        private readonly ReportRegistry $registry,
        private readonly AccessControl $access,
    ) {}

    public static function key(): string
    {
        return 'run_report';
    }

    public function describe(): string
    {
        return 'Run a report: channels, payments, taxes, owners, housekeeping, arrivals and departures';
    }

    public function permissions(): array
    {
        return ['reports.view'];
    }

    public function arguments(): array
    {
        return [
            'report' => ['required', Rule::in($this->registry->keys())],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /** A report is one table over the properties asked about, not one per agent. */
    public function perAgent(): bool
    {
        return false;
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $report = $this->registry->make($arguments['report']);
        $name = $report->name();

        if (! $context->can($report->permission())) {
            return new HomeAnswer("You do not have access to the report “{$name}”.");
        }

        $all = $context->scope->isHabitat() && $this->access->restrictedPropertyIds($context->user, $context->organization) === null;

        if (! $report->byProperty() && ! $all) {
            return new HomeAnswer("“{$name}” covers the whole account, so it cannot be read for some properties only. Ask Habitat for it.");
        }

        if ($context->properties->isEmpty()) {
            return new HomeAnswer('There are no properties to report on.');
        }

        $filters = $report->byProperty() ? ['property_ids' => $context->ids()] : [];
        $parameters = ReportParameters::fromArray(['from' => $arguments['from'], 'to' => $arguments['to']] + $filters);

        try {
            $result = $this->runner->run($arguments['report'], $parameters, $context->user);
        } catch (ValidationException $e) {
            return new HomeAnswer("“{$name}” could not be worked out: ".$e->getMessage());
        }

        $columns = array_map(static fn (array $column): array => [$column['key'], $column['label'], self::TYPES[$column['type']] ?? 'text'], $report->columns());
        $keep = array_flip(array_column($columns, 0));
        $plain = static fn (array $row): array => array_map(
            static fn (mixed $value): mixed => is_bool($value) ? ($value ? 'Yes' : 'No') : $value,
            array_intersect_key($row, $keep),
        );
        $period = Words::period($parameters->from, $parameters->to);

        return new HomeAnswer(
            $result->isEmpty() ? "{$name}, {$period}: nothing to show." : "{$name}, {$period}.",
            array_values(array_filter([
                $result->isEmpty() ? null : Blocks::table(
                    $result->count() > self::SHOWN ? 'The first '.self::SHOWN.' of '.$result->count().' rows' : null,
                    $columns,
                    array_map($plain, array_slice($result->rows, 0, self::SHOWN)),
                    $result->totals === [] ? null : $plain($result->totals),
                    '/reports',
                    $context->can('reports.export') ? [[
                        'label' => 'Download all of it',
                        'path' => 'reports/'.$arguments['report'].'/export?'.http_build_query(['from' => $arguments['from'], 'to' => $arguments['to']] + $filters),
                        'filename' => sprintf('%s-%s-to-%s.csv', $arguments['report'], $arguments['from'], $arguments['to']),
                    ]] : [],
                ),
                ...array_map(static fn (string $note): array => Blocks::notice($note), $result->notes),
                Blocks::coverage($context),
            ])),
        );
    }
}
