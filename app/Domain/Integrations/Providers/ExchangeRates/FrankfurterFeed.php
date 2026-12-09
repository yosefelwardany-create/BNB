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
 * The European Central Bank's reference rates, through Frankfurter.
 *
 * Frankfurter (api.frankfurter.dev) is a free, keyless, read-only service that
 * republishes the ECB's daily reference rates and converts them to any base:
 *
 *     GET https://api.frankfurter.dev/v1/latest?base=CAD&symbols=USD
 *     {"amount": 1.0, "base": "CAD", "date": "2026-12-08", "rates": {"USD": 0.70114}}
 *
 * The date is the ECB's publication day (the latest business day), and that is
 * the date stored. The ECB publishes about thirty currencies; one it does not
 * is a refusal naming the pair. The source recorded is `ecb`, because the rate
 * is the Bank's — Frankfurter only carries it.
 */
class FrankfurterFeed implements ExchangeRateFeedInterface
{
    public const BASE_URL = 'https://api.frankfurter.dev/v1/latest';

    private const TIMEOUT_SECONDS = 15;

    /** @var array<string, RateObservation|ExchangeRateFeedException> */
    private array $answers = [];

    public function key(): string
    {
        return RateSource::Ecb->value;
    }

    public function displayName(): string
    {
        return RateSource::Ecb->label();
    }

    public function latest(string $base, string $quote): RateObservation
    {
        $base = strtoupper($base);
        $quote = strtoupper($quote);

        if ($base === $quote) {
            throw new ExchangeRateFeedException(sprintf('%s has no rate against itself.', $base));
        }

        $answer = $this->answers[$base.'>'.$quote] ??= $this->ask($base, $quote);

        if ($answer instanceof ExchangeRateFeedException) {
            throw $answer;
        }

        return $answer;
    }

    private function ask(string $base, string $quote): RateObservation|ExchangeRateFeedException
    {
        try {
            $response = Http::acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->get(self::BASE_URL, ['base' => $base, 'symbols' => $quote]);
        } catch (ConnectionException $e) {
            return new ExchangeRateFeedException(sprintf(
                'Frankfurter (ECB rates) could not be reached for %s→%s: %s',
                $base,
                $quote,
                Str::limit($e->getMessage(), 160),
            ));
        }

        if ($response->status() === 404 || $response->status() === 422) {
            return new ExchangeRateFeedException(sprintf(
                'The European Central Bank publishes no reference rate for %s→%s.',
                $base,
                $quote,
            ));
        }

        if ($response->failed()) {
            return new ExchangeRateFeedException(sprintf('Frankfurter (ECB rates) answered %d for %s→%s.', $response->status(), $base, $quote));
        }

        $value = $response->json('rates.'.$quote);
        $date = $response->json('date');

        if (! is_numeric($value) || (float) $value <= 0.0 || ! is_string($date)) {
            return new ExchangeRateFeedException(sprintf('Frankfurter (ECB rates) answered without a rate for %s→%s.', $base, $quote));
        }

        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        } catch (Throwable) {
            $day = false;
        }

        if (! $day instanceof CarbonImmutable) {
            return new ExchangeRateFeedException(sprintf('Frankfurter (ECB rates) answered with an unreadable date for %s→%s.', $base, $quote));
        }

        return new RateObservation($base, $quote, (float) $value, $day, $this->key());
    }
}
