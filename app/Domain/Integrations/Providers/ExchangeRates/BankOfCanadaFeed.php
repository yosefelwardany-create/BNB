<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Providers\ExchangeRates;

use App\Domain\Accounting\DataObjects\RateObservation;
use App\Domain\Accounting\Enums\RateSource;
use App\Domain\Integrations\Contracts\ExchangeRateFeedInterface;
use App\Domain\Integrations\Exceptions\ExchangeRateFeedException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * The Bank of Canada's daily exchange rates, from its Valet API.
 *
 * Free, no key, read-only. One series per currency, each the Bank's daily
 * average of that currency in Canadian dollars:
 *
 *     GET https://www.bankofcanada.ca/valet/observations/FXUSDCAD/json?recent=1
 *     {"seriesDetail": {...},
 *      "observations": [{"d": "2026-12-08", "FXUSDCAD": {"v": "1.4256"}}]}
 *
 * `recent=1` is the latest business day the Bank has published, so a weekend
 * fetch gets Friday's rate with Friday's date — which is the date stored.
 *
 * A pair is answered three ways, all from those series:
 *
 *  - X→CAD is the series as published.
 *  - CAD→X is its reciprocal.
 *  - X→Y, neither Canadian, is crossed through CAD (X→CAD ÷ Y→CAD), dated by
 *    the older of the two observations. The Bank publishes only CAD pairs and
 *    suggests exactly this for others.
 *
 * Each series is asked for once per instance, so a run over several accounts
 * or pairs makes one request per currency. A currency the Bank does not
 * publish (it answers 404) is a refusal naming that currency, not a guess.
 */
class BankOfCanadaFeed implements ExchangeRateFeedInterface
{
    public const BASE_URL = 'https://www.bankofcanada.ca/valet/observations';

    private const TIMEOUT_SECONDS = 15;

    /** @var array<string, array{rate: float, date: CarbonImmutable}|ExchangeRateFeedException> */
    private array $series = [];

    public function key(): string
    {
        return RateSource::BankOfCanada->value;
    }

    public function displayName(): string
    {
        return RateSource::BankOfCanada->label();
    }

    public function latest(string $base, string $quote): RateObservation
    {
        $base = strtoupper($base);
        $quote = strtoupper($quote);

        if ($base === $quote) {
            throw new ExchangeRateFeedException(sprintf('%s has no rate against itself.', $base));
        }

        if ($quote === 'CAD') {
            $in = $this->inCanadianDollars($base);

            return new RateObservation($base, 'CAD', $in['rate'], $in['date'], $this->key());
        }

        if ($base === 'CAD') {
            $in = $this->inCanadianDollars($quote);

            return new RateObservation('CAD', $quote, 1.0 / $in['rate'], $in['date'], $this->key(), inverted: true);
        }

        $from = $this->inCanadianDollars($base);
        $to = $this->inCanadianDollars($quote);

        return new RateObservation(
            $base,
            $quote,
            $from['rate'] / $to['rate'],
            $from['date']->lessThan($to['date']) ? $from['date'] : $to['date'],
            $this->key(),
        );
    }

    /**
     * @return array{rate: float, date: CarbonImmutable}
     */
    private function inCanadianDollars(string $code): array
    {
        $known = $this->series[$code] ??= $this->ask($code);

        if ($known instanceof ExchangeRateFeedException) {
            throw $known;
        }

        return $known;
    }

    /**
     * @return array{rate: float, date: CarbonImmutable}|ExchangeRateFeedException
     */
    private function ask(string $code): array|ExchangeRateFeedException
    {
        $series = 'FX'.$code.'CAD';

        try {
            $response = Http::acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->get(self::BASE_URL.'/'.$series.'/json', ['recent' => 1]);
        } catch (ConnectionException $e) {
            return new ExchangeRateFeedException(sprintf(
                'The Bank of Canada could not be reached for %s: %s',
                $code,
                Str::limit($e->getMessage(), 160),
            ));
        }

        if ($response->status() === 404) {
            return new ExchangeRateFeedException(sprintf('The Bank of Canada publishes no daily rate for %s.', $code));
        }

        if ($response->failed()) {
            return new ExchangeRateFeedException(sprintf('The Bank of Canada answered %d for %s.', $response->status(), $code));
        }

        $observation = $response->json('observations.0');
        $value = data_get($observation, $series.'.v');
        $date = data_get($observation, 'd');

        if (! is_numeric($value) || (float) $value <= 0.0 || ! is_string($date)) {
            return new ExchangeRateFeedException(sprintf('The Bank of Canada answered without a rate for %s.', $code));
        }

        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        } catch (Throwable) {
            $day = false;
        }

        if (! $day instanceof CarbonImmutable) {
            return new ExchangeRateFeedException(sprintf('The Bank of Canada answered with an unreadable date for %s.', $code));
        }

        return ['rate' => (float) $value, 'date' => $day];
    }
}
