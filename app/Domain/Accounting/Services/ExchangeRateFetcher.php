<?php

declare(strict_types=1);

namespace App\Domain\Accounting\Services;

use App\Console\Commands\FetchExchangeRates;
use App\Domain\Accounting\DataObjects\RateFetchOutcome;
use App\Domain\Accounting\DataObjects\RateObservation;
use App\Domain\Accounting\Enums\RateSource;
use App\Domain\Accounting\Models\ExchangeRate;
use App\Domain\Integrations\Contracts\ExchangeRateFeedInterface;
use App\Domain\Integrations\Exceptions\ExchangeRateFeedException;
use App\Domain\Integrations\Providers\ExchangeRates\BankOfCanadaFeed;
use App\Domain\Integrations\Providers\ExchangeRates\FrankfurterFeed;
use App\Domain\Integrations\Providers\ExchangeRates\StoredRateProvider;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Fetches an account's daily rates from its chosen source into
 * `exchange_rates`.
 *
 * Run once a day for every account by {@see FetchExchangeRates}, and on demand
 * from Settings > Currencies ("Fetch now"). What it promises:
 *
 *  - **It only ever adds or refreshes.** A rate is stored with its source and
 *    the date the source published it for, one row per pair per day. A fetch
 *    that fails, wholly or for one pair, keeps every rate already stored and
 *    records what went wrong on the account (last error), visible in Settings.
 *  - **Running it twice on a day changes nothing.** The second run finds the
 *    same publication date and updates the same row with the same number.
 *  - **It never replaces a rate from another source.** A rate somebody
 *    recorded by hand for that day (`manual`), or one another account's source
 *    recorded first, is left as it is and said so. `exchange_rates` is one
 *    platform-wide table with one rate per pair per day, so when two accounts
 *    choose different sources for the same pair, the day's first rate is kept
 *    and every screen shows whose it is.
 *  - **It keeps the direction already stored.** The accounting reads a pair's
 *    stored direction first and derives the other ({@see
 *    StoredRateProvider}), so a fresh rate is written the way the pair is
 *    already kept — both ways when an old import kept both — and conversions
 *    for existing data change only by using the fresher rate. A new pair is
 *    stored as the Bank of Canada publishes it (USD→CAD), and otherwise in
 *    alphabetical order.
 *
 * Which pairs: every pair among the account's currencies, its base currency
 * and the currencies its properties and listings are priced in.
 */
class ExchangeRateFetcher
{
    /** @var array<string, ExchangeRateFeedInterface> One per source, shared across accounts in a run. */
    private array $feeds = [];

    public function __construct(
        private readonly TenantContext $tenancy,
        private readonly AccountCurrencies $currencies,
        private readonly Container $container,
    ) {}

    public function fetch(Organization $organization): RateFetchOutcome
    {
        return $this->tenancy->runAs($organization, fn (): RateFetchOutcome => $this->fetchFor($organization));
    }

    private function fetchFor(Organization $organization): RateFetchOutcome
    {
        $settings = $this->currencies->settings($organization);
        $source = $settings->rate_source;

        if (! $source->isLive()) {
            return RateFetchOutcome::skipped($source->value, 'This account’s rates are typed by hand, so nothing is fetched for it.');
        }

        $codes = $this->currencies->relevantCodes($organization);

        if (count($codes) < 2) {
            return RateFetchOutcome::skipped($source->value, 'Only one currency is in use, so there is no rate to fetch.');
        }

        $feed = $this->feed($source);
        $recorded = [];
        $kept = [];
        $errors = [];
        $answered = false;

        foreach ($this->pairs($codes) as [$first, $second]) {
            $directions = $this->directions($first, $second);
            [$base, $quote] = $directions[0];

            try {
                $observation = $feed->latest($base, $quote);
            } catch (ExchangeRateFeedException $e) {
                $errors[] = $e->getMessage();

                continue;
            }

            $answered = true;

            foreach ($directions as $index => [$from, $to]) {
                $rate = $index === 0
                    ? $observation
                    : new RateObservation($from, $to, 1.0 / $observation->rate, $observation->date, $observation->source, inverted: true);

                $left = $this->store($rate, $feed->key());

                if ($left === null) {
                    $recorded[] = [
                        'from' => $from,
                        'to' => $to,
                        'rate' => $rate->rateString(),
                        'rate_date' => ($rate->date ?? CarbonImmutable::today())->toDateString(),
                    ];
                } else {
                    $kept[] = $left;
                }
            }
        }

        // A currency the source does not publish fails every pair it is in;
        // saying so once is enough.
        $errors = array_values(array_unique($errors));
        $now = CarbonImmutable::now();

        $settings->forceFill([
            'last_attempted_at' => $now,
            'last_fetched_at' => $answered ? $now : $settings->last_fetched_at,
            'last_error' => $errors === [] ? null : Str::limit(implode(' ', $errors), 990),
            'last_error_at' => $errors === [] ? null : $now,
        ])->save();

        if ($errors !== []) {
            Log::warning('Some exchange rates could not be fetched; the stored ones were kept.', [
                'organization_id' => $organization->getKey(),
                'source' => $source->value,
                'errors' => $errors,
            ]);
        }

        return new RateFetchOutcome($source->value, $recorded, $kept, $errors);
    }

    /**
     * Store one rate, or say why the one already there was kept.
     */
    private function store(RateObservation $rate, string $source): ?string
    {
        $date = ($rate->date ?? CarbonImmutable::today())->toDateString();

        $existing = ExchangeRate::query()
            ->forPair($rate->from, $rate->to)
            ->where('rate_date', $date)
            ->first();

        if ($existing !== null && $existing->source !== $source) {
            return sprintf(
                '%s→%s on %s: the %s rate already recorded for that day was kept.',
                $rate->from,
                $rate->to,
                $date,
                RateSource::describe($existing->source),
            );
        }

        try {
            ExchangeRate::query()->updateOrCreate(
                ['base_currency' => $rate->from, 'quote_currency' => $rate->to, 'rate_date' => $date],
                ['rate' => $rate->rateString(), 'source' => $source],
            );
        } catch (UniqueConstraintViolationException) {
            // Another run recorded the same day a moment ago.
            return sprintf('%s→%s on %s: recorded by another fetch at the same moment.', $rate->from, $rate->to, $date);
        }

        return null;
    }

    /**
     * Each pair of currencies once, in alphabetical order.
     *
     * @param  list<string>  $codes
     * @return list<array{0: string, 1: string}>
     */
    private function pairs(array $codes): array
    {
        sort($codes);
        $pairs = [];

        foreach ($codes as $i => $first) {
            foreach (array_slice($codes, $i + 1) as $second) {
                $pairs[] = [$first, $second];
            }
        }

        return $pairs;
    }

    /**
     * The directions to write a pair in, the one to ask the source for first.
     *
     * @return non-empty-list<array{0: string, 1: string}>
     */
    private function directions(string $first, string $second): array
    {
        $natural = match (true) {
            $second === 'CAD' => [$first, 'CAD'],
            $first === 'CAD' => [$second, 'CAD'],
            default => [$first, $second],
        };

        $stored = ExchangeRate::query()
            ->where(fn ($query) => $query->where('base_currency', $first)->where('quote_currency', $second))
            ->orWhere(fn ($query) => $query->where('base_currency', $second)->where('quote_currency', $first))
            ->select(['base_currency', 'quote_currency'])
            ->distinct()
            ->get()
            ->map(fn (ExchangeRate $row): array => [(string) $row->base_currency, (string) $row->quote_currency])
            ->all();

        if ($stored === []) {
            return [$natural];
        }

        $primary = in_array($natural, $stored, true) ? $natural : $stored[0];
        $directions = [$primary];

        foreach ($stored as $direction) {
            if ($direction !== $primary) {
                $directions[] = $direction;
            }
        }

        return $directions;
    }

    private function feed(RateSource $source): ExchangeRateFeedInterface
    {
        return $this->feeds[$source->value] ??= match ($source) {
            RateSource::BankOfCanada => $this->container->make(BankOfCanadaFeed::class),
            RateSource::Ecb => $this->container->make(FrankfurterFeed::class),
            RateSource::Manual => throw new InvalidArgumentException('Manual rates are not fetched.'),
        };
    }
}
