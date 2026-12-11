<?php

declare(strict_types=1);

namespace App\Domain\Reports\Contracts;

use App\Domain\Reports\DataObjects\ReportParameters;
use App\Domain\Reports\DataObjects\ReportResult;
use App\Domain\Reports\DataObjects\ReportSeries;

/**
 * What a report says about itself so it can be drawn, compared and drilled
 * into.
 *
 * Kept apart from ReportInterface, and from columns(), on purpose: the CSV
 * export and every scheduled delivery are built from columns() and must not
 * change because the screen learned to draw a chart.
 *
 * Declared by the report rather than kept in the interface, for the reason the
 * column types are: a screen that kept its own list of which way is good for
 * "processor fees" would drift from the report that defines them.
 */
interface ChartableReport
{
    /**
     * The fields that identify a row in another period, so a comparison can
     * be matched row to row.
     *
     * Empty when rows are dated or are single stays: the third of March has
     * no counterpart in February, so only the totals are compared.
     *
     * @return list<string>
     */
    public function rowKey(): array;

    /**
     * Which way is good, per column: "up" or "down". A column left out is
     * neither — tax charged is owed whatever it comes to.
     *
     * @return array<string, 'up'|'down'>
     */
    public function directions(): array;

    /**
     * What clicking a row drills into, or null when a row is not something to
     * drill into.
     *
     * `param` is the request filter, `field` the row value it takes, `label`
     * the row field that names it, and `noun` and `plural` what it is called.
     *
     * @return array{param: string, field: string, label: string, noun: string, plural: string}|null
     */
    public function drill(): ?array;

    /**
     * Whether the report can be filtered to one property.
     *
     * Owner statements cannot: one statement can cover several properties,
     * and filtering by property would quietly drop it.
     */
    public function byProperty(): bool;

    /**
     * The period over time, from the same rules as the report.
     *
     * Handed the result already computed, so a report whose rows carry a date
     * can draw its series without asking the database again.
     */
    public function series(ReportParameters $parameters, ReportResult $result): ReportSeries;
}
