<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Services\HomeBrief;
use App\Domain\Home\Support\AgentNames;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Pricing\Services\RevenueAnalytics;
use App\Domain\Properties\Models\Property;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * "Compare last month's revenue and occupancy with the month before."
 *
 * The Revenue screen's own figures, with the exact dates of both periods.
 * Amounts in different currencies are kept apart: nothing is converted or
 * added up that the reporting engine would not add up itself.
 */
class PerformanceTool extends Looks
{
    public function __construct(private readonly RevenueAnalytics $revenue) {}

    public static function key(): string
    {
        return 'performance';
    }

    public function describe(): string
    {
        return 'Revenue and occupancy for a period, compared with another, by property';
    }

    public function permissions(): array
    {
        return ['revenue.view'];
    }

    public function arguments(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'against_from' => ['required', 'date_format:Y-m-d'],
            'against_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:against_from'],
        ];
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $from = CarbonImmutable::parse($arguments['from']);
        $to = CarbonImmutable::parse($arguments['to']);
        $againstFrom = CarbonImmutable::parse($arguments['against_from']);
        $againstTo = CarbonImmutable::parse($arguments['against_to']);

        if ($context->properties->isEmpty()) {
            return new HomeAnswer('There are no properties to report on.');
        }

        $ids = $context->ids();
        $now = $this->revenue->occupancy($from, $to, $ids);
        $before = $this->revenue->occupancy($againstFrom, $againstTo, $ids);
        $period = Words::period($from, $to);
        $against = Words::period($againstFrom, $againstTo);

        $figures = [Blocks::figure(
            'Occupancy',
            HomeBrief::number($now['occupancy_rate']).'%',
            sprintf('%s%% before (%s)', HomeBrief::number($before['occupancy_rate']), $this->points($now['occupancy_rate'] - $before['occupancy_rate'])),
            $this->tone($now['occupancy_rate'] <=> $before['occupancy_rate']),
            '/revenue',
        )];

        $sentences = [];
        $blocks = [];
        $missing = [];
        $rows = [];

        // One currency at a time.
        foreach ($context->properties->groupBy(fn (Property $property): string => (string) $property->currency)->sortKeys() as $currency => $properties) {
            try {
                $these = $this->revenue->summary($from, $to, $properties->pluck('id')->values()->all());
                $those = $this->revenue->summary($againstFrom, $againstTo, $properties->pluck('id')->values()->all());

                if ($these['currency'] !== $those['currency']) {
                    throw ValidationException::withMessages(['revenue' => 'The two periods are in different currencies.']);
                }

                $byNow = collect($this->revenue->byProperty($from, $to, $properties->pluck('id')->values()->all()))->keyBy('property_id');
                $byBefore = collect($this->revenue->byProperty($againstFrom, $againstTo, $properties->pluck('id')->values()->all()))->keyBy('property_id');
            } catch (ValidationException $e) {
                $missing[] = ['name' => 'Revenue for '.AgentNames::some($properties), 'why' => $e->getMessage()];

                continue;
            }

            $earned = (int) $these['accommodation_revenue']['amount'];
            $earnedBefore = (int) $those['accommodation_revenue']['amount'];
            $figures[] = Blocks::figure(
                'Room revenue'.($context->properties->pluck('currency')->unique()->count() > 1 ? ' ('.$these['currency'].')' : ''),
                Words::money($these['accommodation_revenue']),
                sprintf('%s before (%s)', Words::money($those['accommodation_revenue']), $this->change($earned, $earnedBefore)),
                $this->tone($earned <=> $earnedBefore),
                '/revenue',
            );
            $figures[] = Blocks::figure('Average night', Words::money($these['adr']), Words::money($those['adr']).' before', href: '/revenue');
            $sentences[] = sprintf('room revenue was %s, %s', Words::money($these['accommodation_revenue']), $this->against($earned, $earnedBefore, Words::money($those['accommodation_revenue'])));

            foreach ($properties as $property) {
                $a = $byNow->get($property->getKey());
                $b = $byBefore->get($property->getKey());
                $zero = Money::zero($these['currency'])->jsonSerialize();
                $rows[] = [
                    'property' => $property->displayName(),
                    'revenue' => $a['accommodation_revenue'] ?? $zero,
                    'revenue_before' => $b['accommodation_revenue'] ?? $zero,
                    'occupancy' => $a['occupancy_rate'] ?? 0.0,
                    'occupancy_before' => $b['occupancy_rate'] ?? 0.0,
                    'nights' => $a['nights_sold'] ?? 0,
                    'nights_before' => $b['nights_sold'] ?? 0,
                    '_href' => '/revenue?property='.$property->getKey(),
                ];
            }
        }

        usort($rows, static fn (array $a, array $b): int => $b['revenue']['amount'] <=> $a['revenue']['amount']);
        $occupancy = sprintf(
            'occupancy was %s%%, against %s%% (%s)',
            HomeBrief::number($now['occupancy_rate']),
            HomeBrief::number($before['occupancy_rate']),
            $this->points($now['occupancy_rate'] - $before['occupancy_rate']),
        );

        $blocks[] = Blocks::figures($figures);

        if ($rows !== []) {
            $blocks[] = Blocks::chart('Occupancy by property', 'percent', [$period, $against], array_map(static fn (array $row): array => [
                'label' => $row['property'],
                'values' => [round((float) $row['occupancy'], 1), round((float) $row['occupancy_before'], 1)],
            ], array_slice($rows, 0, 12)));
            $blocks[] = Blocks::table(
                $period.' against '.$against,
                [
                    ['property', 'Property', 'text'],
                    ['revenue', 'Room revenue', 'money'],
                    ['revenue_before', 'Before', 'money'],
                    ['occupancy', 'Occupancy', 'percent'],
                    ['occupancy_before', 'Before', 'percent'],
                    ['nights', 'Nights sold', 'number'],
                    ['nights_before', 'Before', 'number'],
                ],
                $rows,
                href: '/reports',
                exports: $context->can('reports.export') ? [
                    $this->export($period, $from, $to, $ids),
                    $this->export($against, $againstFrom, $againstTo, $ids),
                ] : [],
            );
        }

        if ($to->toDateString() >= $context->today->toDateString()) {
            $blocks[] = Blocks::notice('This period is not over yet, so its figures will still move.');
        }

        $blocks[] = Blocks::coverage($context, $missing);

        return new HomeAnswer(
            sprintf('%s against %s: %s.', $period, $against, Words::list([...$sentences, $occupancy], 4)),
            $blocks,
        );
    }

    /**
     * @param  list<string>  $ids
     * @return array{label: string, path: string, filename: string}
     */
    private function export(string $period, CarbonImmutable $from, CarbonImmutable $to, array $ids): array
    {
        return [
            'label' => 'Download '.$period,
            'path' => 'reports/occupancy/export?'.http_build_query(['from' => $from->toDateString(), 'to' => $to->toDateString(), 'property_ids' => $ids]),
            'filename' => sprintf('occupancy-%s-to-%s.csv', $from->toDateString(), $to->toDateString()),
        ];
    }

    private function points(float $difference): string
    {
        $size = HomeBrief::number(abs(round($difference, 1)));

        return $size === '0' ? 'no change' : ($difference > 0 ? 'up ' : 'down ').$size.($size === '1' ? ' point' : ' points');
    }

    private function change(int $now, int $before): string
    {
        return match (true) {
            $now === $before => 'no change',
            $before === 0 => 'nothing to compare with',
            default => ($now > $before ? 'up ' : 'down ').HomeBrief::number(round(abs($now - $before) / $before * 100, 1)).'%',
        };
    }

    private function against(int $now, int $before, string $was): string
    {
        return match (true) {
            $now === $before => 'the same as before',
            $before === 0 => 'against nothing before',
            default => $this->change($now, $before).' from '.$was,
        };
    }

    private function tone(int $direction): string
    {
        return $direction > 0 ? 'good' : ($direction < 0 ? 'warning' : 'neutral');
    }
}
