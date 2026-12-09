<?php

declare(strict_types=1);

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\DataObjects\RateObservation;
use App\Domain\Accounting\Enums\RateSource;
use App\Domain\Accounting\Models\ExchangeRateOverride;
use App\Domain\Integrations\Providers\ExchangeRates\StoredRateProvider;
use App\Domain\Integrations\Registries\ExchangeRateProviderRegistry;
use App\Domain\Organization\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The rate each of an account's prices converts at, for display.
 *
 * Display only. The calendar shows "≈ US$91 at 0.7312 (8 Dec 2026)" next to a
 * price that stays in its listing's own currency; nothing converted here is
 * ever written, priced or pushed. Channex and every other channel keep being
 * sent the listing's own amount in the listing's own currency.
 *
 * Which rate:
 *
 *  1. **The account's manual rate for the pair**, either direction, while one
 *     is set. Labelled manual, dated the day it was set.
 *  2. **The stored rate**, read exactly as the accounting reads it
 *     ({@see StoredRateProvider::observation()}): the latest on or before
 *     today, direct or derived from the other direction. That is the rate the
 *     daily fetch keeps fresh, labelled with its source and its own date.
 *  3. **Nothing.** An unknown pair is reported as unknown and the calendar
 *     keeps showing the listing's own price. It never converts at a guess.
 */
class DisplayRates
{
    public function __construct(
        private readonly AccountCurrencies $currencies,
        private readonly ExchangeRateProviderRegistry $providers,
    ) {}

    /**
     * A rate from every currency the account prices in to every currency in
     * its list, known or not.
     *
     * @return list<array<string, mixed>>
     */
    public function matrix(Organization $organization): array
    {
        $targets = $this->currencies->codes($organization);
        $sources = $this->currencies->relevantCodes($organization);
        $overrides = $this->overrides($organization);
        $rows = [];

        foreach ($sources as $from) {
            foreach ($targets as $to) {
                if ($from === $to) {
                    continue;
                }

                $rows[] = $this->present($from, $to, $this->resolve($from, $to, $overrides, $organization), $overrides);
            }
        }

        return $rows;
    }

    /**
     * @param  Collection<string, ExchangeRateOverride>  $overrides  keyed "FROM>TO"
     */
    public function resolve(string $from, string $to, Collection $overrides, Organization $organization): ?RateObservation
    {
        $from = strtoupper($from);
        $to = strtoupper($to);

        $direct = $overrides->get($from.'>'.$to);

        if ($direct !== null) {
            return new RateObservation($from, $to, (float) $direct->rate, $this->setOn($direct, $organization), 'manual', manual: true);
        }

        $reverse = $overrides->get($to.'>'.$from);

        if ($reverse !== null && (float) $reverse->rate > 0.0) {
            return new RateObservation($from, $to, 1.0 / (float) $reverse->rate, $this->setOn($reverse, $organization), 'manual', inverted: true, manual: true);
        }

        $provider = $this->providers->default();

        if ($provider instanceof StoredRateProvider) {
            return $provider->observation($from, $to, CarbonImmutable::today());
        }

        // Another provider answers a number without a row behind it: still
        // shown, but with no date it could be labelled with.
        $rate = $provider->rate($from, $to, CarbonImmutable::today());

        return $rate === null ? null : new RateObservation($from, $to, $rate, null, $provider->key());
    }

    /**
     * The account's manual rates, keyed "FROM>TO".
     *
     * @return Collection<string, ExchangeRateOverride>
     */
    public function overrides(Organization $organization): Collection
    {
        return ExchangeRateOverride::query()->forOrganization($organization)->get()
            ->keyBy(fn (ExchangeRateOverride $o): string => $o->base_currency.'>'.$o->quote_currency);
    }

    /**
     * @param  Collection<string, ExchangeRateOverride>  $overrides
     * @return array<string, mixed>
     */
    private function present(string $from, string $to, ?RateObservation $rate, Collection $overrides): array
    {
        $override = $rate?->manual
            ? ($overrides->get($from.'>'.$to) ?? $overrides->get($to.'>'.$from))
            : null;

        return [
            'from' => $from,
            'to' => $to,
            'known' => $rate !== null,
            // A string, so the precision the column keeps reaches the screen.
            'rate' => $rate?->rateString(),
            'rate_date' => $rate?->date?->toDateString(),
            'source' => $rate?->source,
            'source_label' => $rate === null ? null : RateSource::describe($rate->source),
            'manual' => $rate?->manual ?? false,
            'override_id' => $override?->getKey(),
        ];
    }

    /** The day a manual rate was set, on the account's own calendar. */
    private function setOn(ExchangeRateOverride $override, Organization $organization): CarbonImmutable
    {
        return $override->updated_at->setTimezone($organization->timezone ?: 'UTC')->startOfDay();
    }
}
