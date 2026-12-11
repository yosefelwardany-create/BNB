<?php

declare(strict_types=1);

namespace App\Domain\Reports\Reports;

use App\Domain\Pricing\Services\RevenueAnalytics;
use App\Domain\Reports\DataObjects\ReportParameters;
use App\Domain\Reports\DataObjects\ReportResult;
use App\Domain\Reports\DataObjects\ReportSeries;
use App\Domain\Reports\Support\ReportBuckets;
use App\Support\Tenancy\TenantContext;

/**
 * Occupancy, ADR and RevPAR per property.
 *
 * Delegates to the same analytics service the dashboard uses rather than
 * running its own query. Two implementations of "what is occupancy" is two
 * numbers, and the one on the report is the one somebody takes to a meeting.
 */
class OccupancyReport extends AbstractReport
{
    public function __construct(
        TenantContext $tenancy,
        private readonly RevenueAnalytics $analytics,
    ) {
        parent::__construct($tenancy);
    }

    public function key(): string
    {
        return 'occupancy';
    }

    public function name(): string
    {
        return 'Occupancy and rate performance';
    }

    public function description(): string
    {
        return 'Nights sold against nights available, with average daily rate and revenue per available night, per property.';
    }

    public function category(): string
    {
        return 'Revenue';
    }

    public function permission(): string
    {
        return 'revenue.view';
    }

    public function columns(): array
    {
        return [
            $this->column('property_name', 'Property'),
            $this->column('nights_sold', 'Nights sold', 'integer'),
            $this->column('nights_available', 'Nights available', 'integer'),
            $this->column('occupancy_rate', 'Occupancy', 'percentage'),
            $this->column('reservations', 'Bookings', 'integer'),
            $this->column('accommodation_revenue', 'Room revenue', 'money'),
            $this->column('adr', 'ADR', 'money'),
            $this->column('revpar', 'RevPAR', 'money'),
        ];
    }

    public function run(ReportParameters $parameters): ReportResult
    {
        $rows = $this->analytics->byProperty(
            $parameters->from,
            $parameters->to,
            $parameters->propertyIds(),
        );

        $summary = $this->analytics->summary(
            $parameters->from,
            $parameters->to,
            $parameters->propertyIds(),
        );

        return new ReportResult(
            rows: $rows,
            totals: [
                'property_name' => 'All properties',
                'nights_sold' => $summary['nights_sold'],
                'nights_available' => $summary['nights_available'],
                'occupancy_rate' => $summary['occupancy_rate'],
                'reservations' => $summary['reservations'],
                'accommodation_revenue' => $summary['accommodation_revenue'],
                'adr' => $summary['adr'],
                'revpar' => $summary['revpar'],
            ],
            notes: [
                'Room revenue excludes cleaning fees, other fees and tax.',
                'Only confirmed, checked-in and checked-out bookings count. Cancellations earn nothing.',
                'Nights available counts every night a property was on the market, so blocking one does not improve its occupancy.',
                'A property counts only from the day it was activated to the day it was archived, so a mid-period change does not distort the comparison.',
            ],
            meta: ['currency' => $summary['currency']],
        );
    }

    public function rowKey(): array
    {
        return ['property_id'];
    }

    public function directions(): array
    {
        return [
            'nights_sold' => 'up',
            'occupancy_rate' => 'up',
            'reservations' => 'up',
            'accommodation_revenue' => 'up',
            'adr' => 'up',
            'revpar' => 'up',
        ];
    }

    public function drill(): ?array
    {
        return $this->propertyDrill();
    }

    /**
     * Occupancy, rate and revenue per day, week or month.
     *
     * Built from the same daily figures the dashboard's pace chart is drawn
     * from, so each day's nights available is the estate as it stood that
     * day. A longer bucket adds up nights and revenue and then divides once,
     * exactly as the totals row does over the whole period: averaging seven
     * daily occupancy rates would weight a day with one property on the market
     * the same as a day with ten.
     */
    public function series(ReportParameters $parameters, ReportResult $result): ReportSeries
    {
        $buckets = ReportBuckets::for($parameters);
        $currency = (string) ($result->meta['currency'] ?? $this->currency());

        $sums = [];

        foreach ($this->analytics->daily($parameters->from, $parameters->to, $parameters->propertyIds()) as $day) {
            $start = $buckets->startOf($day['date']);

            $sums[$start] ??= ['nights_sold' => 0, 'nights_available' => 0, 'revenue' => 0];
            $sums[$start]['nights_sold'] += $day['nights_sold'];
            $sums[$start]['nights_available'] += $day['nights_available'];
            $sums[$start]['revenue'] += $day['accommodation_revenue']['amount'];
        }

        return new ReportSeries(
            bucket: $buckets->size,
            columns: [
                $this->column('occupancy_rate', 'Occupancy', 'percentage'),
                $this->column('nights_sold', 'Nights sold', 'integer'),
                $this->column('nights_available', 'Nights available', 'integer'),
                $this->column('accommodation_revenue', 'Room revenue', 'money'),
                $this->column('adr', 'ADR', 'money'),
                $this->column('revpar', 'RevPAR', 'money'),
            ],
            points: $buckets->points($sums, function (array $sum) use ($currency): array {
                $sold = (int) ($sum['nights_sold'] ?? 0);
                $available = (int) ($sum['nights_available'] ?? 0);
                $revenue = (int) ($sum['revenue'] ?? 0);

                // The same three divisions as RevenueAnalytics::summary().
                return [
                    'occupancy_rate' => $this->percentage($sold, $available),
                    'nights_sold' => $sold,
                    'nights_available' => $available,
                    'accommodation_revenue' => $this->money($revenue, $currency),
                    'adr' => $this->money($sold > 0 ? intdiv($revenue, $sold) : 0, $currency),
                    'revpar' => $this->money($available > 0 ? intdiv($revenue, $available) : 0, $currency),
                ];
            }),
        );
    }
}
