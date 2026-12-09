<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Domain\Accounting\Enums\RateSource;
use App\Domain\Accounting\Models\CurrencySettings;
use App\Domain\Accounting\Models\ExchangeRateOverride;
use App\Domain\Accounting\Models\OrganizationCurrency;
use App\Domain\Accounting\Services\AccountCurrencies;
use App\Domain\Accounting\Services\DisplayRates;
use App\Domain\Accounting\Services\ExchangeRateFetcher;
use App\Http\Controllers\Controller;
use App\Support\Money\IsoCurrencies;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Settings > Currencies, and the rates the calendar converts with.
 *
 * Reading is open to anybody who may see the calendar or the account's
 * settings: the calendar needs the list and the rates to offer "Show prices
 * in". Changing anything takes `organization.update`, the permission every
 * other account-wide setting is gated on.
 *
 * Nothing here changes a price or what a channel is sent. The list is what
 * the calendar may display in; the rates are what it displays at.
 */
class CurrencyController extends Controller
{
    public function __construct(
        private readonly AccountCurrencies $currencies,
        private readonly DisplayRates $rates,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => $this->list(),
            'meta' => $this->meta(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'size:3', $this->isoCode()],
            'name' => ['required', 'string', 'max:64'],
            'symbol' => ['required', 'string', 'max:8'],
        ]);

        $currency = $this->currencies->add($this->organization(), $data['code'], $data['name'], $data['symbol']);

        return response()->json([
            'message' => sprintf('%s has been added.', $currency->code),
            'data' => $this->list(),
            'meta' => $this->meta(),
        ], 201);
    }

    /**
     * Remove a currency from the list, or refuse saying what uses it (409).
     */
    public function destroy(OrganizationCurrency $currency): JsonResponse
    {
        $this->currencies->remove($this->organization(), $currency);

        return response()->json([
            'message' => sprintf('%s has been removed from your currencies.', $currency->code),
            'data' => $this->list(),
            'meta' => $this->meta(),
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rate_source' => ['required', Rule::enum(RateSource::class)],
        ]);

        $settings = $this->currencies->settings($this->organization());
        $settings->rate_source = RateSource::from($data['rate_source']);
        $settings->save();

        return response()->json([
            'message' => sprintf('Rates now come from: %s.', $settings->rate_source->label()),
            'data' => $this->list(),
            'meta' => $this->meta(),
        ]);
    }

    /**
     * "Fetch now": the daily fetch, for this account, at once.
     *
     * Answers 200 even when the source failed: the outcome and the account's
     * last error say what happened, and the rates already stored are kept.
     */
    public function fetch(ExchangeRateFetcher $fetcher): JsonResponse
    {
        $settings = $this->currencies->settings($this->organization());

        if (! $settings->rate_source->isLive()) {
            throw new HttpException(422, 'This account’s rates are typed by hand, so there is nothing to fetch. '
                .'Choose the Bank of Canada or the European Central Bank to fetch them.');
        }

        $outcome = $fetcher->fetch($this->organization());

        return response()->json([
            'message' => $outcome->summary(),
            'outcome' => $outcome->toArray(),
            'data' => $this->list(),
            'meta' => $this->meta(),
        ]);
    }

    /**
     * Set a manual rate for a pair. It wins over a fetched one, for this
     * account's display, until it is cleared.
     */
    public function setOverride(Request $request): JsonResponse
    {
        $data = $request->validate([
            'base_currency' => ['required', 'string', 'size:3', $this->isoCode()],
            'quote_currency' => ['required', 'string', 'size:3', 'different:base_currency', $this->isoCode()],
            'rate' => ['required', 'numeric', 'gt:0', 'max:10000000000'],
        ]);

        $organization = $this->organization();
        $base = strtoupper($data['base_currency']);
        $quote = strtoupper($data['quote_currency']);
        $known = $this->currencies->relevantCodes($organization);

        foreach ([$base, $quote] as $code) {
            if (! in_array($code, $known, true)) {
                throw new HttpException(422, sprintf('Add %s to your currencies before setting a rate for it.', $code));
            }
        }

        DB::transaction(function () use ($organization, $base, $quote, $data): void {
            // One typed rate per pair: the reverse one goes, so two numbers
            // can never disagree about the same pair.
            ExchangeRateOverride::query()
                ->where('base_currency', $quote)
                ->where('quote_currency', $base)
                ->get()
                ->each(fn (ExchangeRateOverride $reverse) => $reverse->delete());

            ExchangeRateOverride::query()->updateOrCreate(
                ['organization_id' => $organization->getKey(), 'base_currency' => $base, 'quote_currency' => $quote],
                ['rate' => (string) $data['rate'], 'set_by_id' => $this->currentUser()->getKey()],
            );
        });

        return response()->json([
            'message' => sprintf('%s→%s is now %s, set by hand, until you clear it.', $base, $quote, $data['rate']),
            'data' => $this->list(),
            'meta' => $this->meta(),
        ]);
    }

    public function clearOverride(ExchangeRateOverride $override): JsonResponse
    {
        $override->delete();

        return response()->json([
            'message' => sprintf('The manual rate for %s→%s has been cleared; the stored rate applies again.', $override->base_currency, $override->quote_currency),
            'data' => $this->list(),
            'meta' => $this->meta(),
        ]);
    }

    // ------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    private function list(): array
    {
        $organization = $this->organization();
        $usage = $this->currencies->usage($organization);
        $base = strtoupper((string) $organization->base_currency);

        return $this->currencies->list($organization)->map(fn (OrganizationCurrency $currency): array => [
            'id' => $currency->getKey(),
            'code' => $currency->code,
            'name' => $currency->name,
            'symbol' => $currency->symbol,
            'is_base' => $currency->code === $base,
            'listings' => $usage[$currency->code]['listings'] ?? 0,
            'properties' => $usage[$currency->code]['properties'] ?? 0,
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(): array
    {
        $organization = $this->organization();
        $settings = $this->currencies->settings($organization);

        return [
            'base_currency' => strtoupper((string) $organization->base_currency),
            'settings' => $this->presentSettings($settings),
            'rate_sources' => array_map(fn (RateSource $source): array => [
                'value' => $source->value,
                'label' => $source->label(),
                'is_live' => $source->isLive(),
            ], RateSource::cases()),
            'rates' => $this->rates->matrix($organization),
            'overrides' => $this->rates->overrides($organization)
                ->sortKeys()
                ->map(fn (ExchangeRateOverride $override): array => [
                    'id' => $override->getKey(),
                    'base_currency' => $override->base_currency,
                    'quote_currency' => $override->quote_currency,
                    'rate' => rtrim(rtrim((string) $override->rate, '0'), '.'),
                    'set_at' => $override->updated_at->toIso8601String(),
                    'set_by' => $override->setBy?->name,
                ])
                ->values()
                ->all(),
            'catalogue' => IsoCurrencies::catalogue(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentSettings(CurrencySettings $settings): array
    {
        return [
            'rate_source' => $settings->rate_source->value,
            'rate_source_label' => $settings->rate_source->label(),
            'is_live' => $settings->rate_source->isLive(),
            'last_attempted_at' => $settings->last_attempted_at?->toIso8601String(),
            'last_fetched_at' => $settings->last_fetched_at?->toIso8601String(),
            'last_error' => $settings->last_error,
            'last_error_at' => $settings->last_error_at?->toIso8601String(),
        ];
    }

    private function isoCode(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! IsoCurrencies::isValid($value)) {
                $fail(sprintf('%s is not an ISO 4217 currency code.', is_string($value) ? strtoupper($value) : 'That'));
            }
        };
    }
}
