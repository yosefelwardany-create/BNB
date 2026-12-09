<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Providers\ExchangeRates;

use App\Console\Commands\FetchExchangeRates;
use App\Domain\Accounting\DataObjects\RateObservation;
use App\Domain\Accounting\Models\ExchangeRate;
use App\Domain\Integrations\Contracts\ExchangeRateProviderInterface;
use Carbon\CarbonImmutable;

/**
 * Rates read from this platform's own table.
 *
 * A working implementation rather than a stub: it answers from real stored data,
 * handles the inverse pair, and refuses what it does not know. What it does not
 * do is *fetch* anything at the moment of conversion. The rates get there from
 * the daily fetch ({@see FetchExchangeRates}, each account's source in
 * Settings > Currencies), by import, or by hand.
 *
 * So `isLive()` stays false — a conversion never waits on a market feed, and
 * converts at the stored rate for its date — and the reason says so.
 *
 * Three behaviours worth naming:
 *
 *  - **An identical pair is 1.0** without consulting anything. EUR to EUR is not
 *    a rate lookup and must not be able to fail.
 *  - **The inverse is derived** when only one direction is stored, because
 *    storing both halves of every pair doubles the import and invites the two
 *    from drifting.
 *  - **The most recent rate on or before the date** is used, because markets
 *    close. A Sunday converts at Friday's rate.
 */
class StoredRateProvider implements ExchangeRateProviderInterface
{
    public function key(): string
    {
        return 'stored';
    }

    public function displayName(): string
    {
        return 'Stored rates';
    }

    public function isLive(): bool
    {
        return false;
    }

    public function simulationReason(): ?string
    {
        return 'Rates are read from this platform\'s own table, not asked of a market feed '
            .'at the moment of conversion. The table is filled once a day from each account\'s '
            .'chosen source (Settings > Currencies) and by rates recorded by hand.';
    }

    public function rate(string $from, string $to, ?CarbonImmutable $on = null): ?float
    {
        // Not a lookup, and must not be able to fail.
        if (strtoupper($from) === strtoupper($to)) {
            return 1.0;
        }

        return $this->observation($from, $to, $on)?->rate;
    }

    /**
     * The same answer as `rate()`, with the row it came from: its date and
     * its source, so a screen can say which rate it converted at.
     *
     * `rate()` is this and nothing else, so the calendar's "≈" figures and
     * the accounting can never be read off two different rules.
     */
    public function observation(string $from, string $to, ?CarbonImmutable $on = null): ?RateObservation
    {
        $from = strtoupper($from);
        $to = strtoupper($to);

        if ($from === $to) {
            return new RateObservation($from, $to, 1.0, null, 'parity');
        }

        $on ??= CarbonImmutable::today();

        $direct = ExchangeRate::query()
            ->forPair($from, $to)
            ->asOf($on)
            ->first();

        if ($direct !== null) {
            return new RateObservation($from, $to, (float) $direct->rate, $direct->rate_date, (string) $direct->source);
        }

        // Derived rather than requiring both halves of every pair to be stored:
        // two rows that are supposed to be reciprocals eventually are not.
        $inverse = ExchangeRate::query()
            ->forPair($to, $from)
            ->asOf($on)
            ->first();

        if ($inverse !== null && (float) $inverse->rate > 0.0) {
            return new RateObservation($from, $to, 1.0 / (float) $inverse->rate, $inverse->rate_date, (string) $inverse->source, inverted: true);
        }

        // Unknown. Returning 1.0 here would be the worst available answer:
        // plausible, silently wrong, and wrong by exactly the amount nobody
        // notices until an audit.
        return null;
    }

    public function supportedCurrencies(): array
    {
        return ExchangeRate::query()
            ->selectRaw('base_currency as code')
            ->union(ExchangeRate::query()->selectRaw('quote_currency as code'))
            ->pluck('code')
            ->unique()
            ->sort()
            ->values()
            ->all();
    }
}
