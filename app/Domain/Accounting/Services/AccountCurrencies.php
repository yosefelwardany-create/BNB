<?php

declare(strict_types=1);

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Enums\RateSource;
use App\Domain\Accounting\Models\CurrencySettings;
use App\Domain\Accounting\Models\ExchangeRateOverride;
use App\Domain\Accounting\Models\OrganizationCurrency;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Owners\Models\Owner;
use App\Domain\Pricing\Models\RatePlan;
use App\Domain\Properties\Models\Property;
use App\Support\Money\IsoCurrencies;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The currencies an account works in (Settings > Currencies).
 *
 * The list is what the calendar offers under "Show prices in" and what the
 * daily fetch keeps rates for. It is never what anything is priced in: a
 * property and a listing each keep their own currency, which is the one they
 * are sold and pushed to channels in. So:
 *
 *  - **CAD and USD are there from the start**, for accounts that existed
 *    before this list did (the migration) and for every new one (the first
 *    time the list is read, which is also when its settings row is made).
 *    The account's base currency and every currency one of its properties or
 *    listings uses are added at the same moment, so nothing it already uses
 *    is missing. That happens once: a preset somebody removed stays removed.
 *  - **Removing one that is in use is refused, saying what uses it**: the base
 *    currency, a listing or property priced in it, a rate plan, an owner paid
 *    in it, or a manual rate for it. Removing an unused one just removes it.
 */
class AccountCurrencies
{
    /** Every account starts with these. */
    public const PRESETS = ['CAD', 'USD'];

    /**
     * The account's currency settings, made (with its preset list) the first
     * time anything asks.
     */
    public function settings(Organization $organization): CurrencySettings
    {
        $existing = CurrencySettings::query()->forOrganization($organization)->first();

        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($organization): CurrencySettings {
            $settings = CurrencySettings::query()->forOrganization($organization)->createOrFirst(
                ['organization_id' => $organization->getKey()],
                ['rate_source' => RateSource::BankOfCanada->value],
            );

            if ($settings->wasRecentlyCreated) {
                $this->seed($organization);
            }

            return $settings;
        });
    }

    /**
     * @return Collection<int, OrganizationCurrency>
     */
    public function list(Organization $organization): Collection
    {
        $this->settings($organization);

        return OrganizationCurrency::query()->forOrganization($organization)->orderBy('code')->get();
    }

    /**
     * The codes of the account's list.
     *
     * @return list<string>
     */
    public function codes(Organization $organization): array
    {
        return $this->list($organization)->pluck('code')->map(fn ($code): string => strtoupper((string) $code))->values()->all();
    }

    /**
     * Every currency something of the account's is priced in, plus its base.
     *
     * @return list<string>
     */
    public function usedCodes(Organization $organization): array
    {
        return collect([$organization->base_currency])
            ->merge(Listing::query()->forOrganization($organization)->distinct()->pluck('currency'))
            ->merge(Property::query()->forOrganization($organization)->distinct()->pluck('currency'))
            ->filter(fn ($code): bool => is_string($code) && strlen(trim($code)) === 3)
            ->map(fn (string $code): string => strtoupper(trim($code)))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * The list and everything in use, together: the currencies a price on the
     * calendar can be in, and so the ones the daily fetch needs rates between.
     *
     * @return list<string>
     */
    public function relevantCodes(Organization $organization): array
    {
        return collect($this->codes($organization))
            ->merge($this->usedCodes($organization))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public function add(Organization $organization, string $code, string $name, string $symbol): OrganizationCurrency
    {
        $code = strtoupper(trim($code));

        if (! IsoCurrencies::isValid($code)) {
            throw new HttpException(422, sprintf('%s is not an ISO 4217 currency code.', $code));
        }

        $this->settings($organization);

        if (OrganizationCurrency::query()->forOrganization($organization)->where('code', $code)->exists()) {
            throw new HttpException(422, sprintf('%s is already in your currencies.', $code));
        }

        return OrganizationCurrency::query()->create([
            'organization_id' => $organization->getKey(),
            'code' => $code,
            'name' => trim($name),
            'symbol' => trim($symbol),
        ]);
    }

    /**
     * Remove a currency from the list, or refuse with what uses it.
     */
    public function remove(Organization $organization, OrganizationCurrency $currency): void
    {
        $refusal = $this->removalRefusal($organization, $currency->code);

        if ($refusal !== null) {
            throw new HttpException(409, $refusal);
        }

        $currency->delete();
    }

    /**
     * Why a currency cannot be removed, in a sentence a person can act on, or
     * null when nothing uses it.
     */
    public function removalRefusal(Organization $organization, string $code): ?string
    {
        $code = strtoupper($code);
        $reasons = [];

        if (strtoupper((string) $organization->base_currency) === $code) {
            $reasons[] = 'it is the account’s base currency, which its books are kept in';
        }

        $listings = Listing::query()->forOrganization($organization)->where('currency', $code)->orderBy('name')->pluck('name');

        if ($listings->isNotEmpty()) {
            $reasons[] = sprintf(
                '%s priced in it (%s)',
                $this->count($listings->count(), 'listing is', 'listings are'),
                $this->names($listings),
            );
        }

        $properties = Property::query()->forOrganization($organization)->where('currency', $code)->orderBy('name')->get();

        if ($properties->isNotEmpty()) {
            $reasons[] = sprintf(
                '%s priced in it (%s)',
                $this->count($properties->count(), 'property is', 'properties are'),
                $this->names($properties->map(fn (Property $property): string => $property->displayName())),
            );
        }

        $plans = RatePlan::query()->forOrganization($organization)->where('currency', $code)->orderBy('name')->pluck('name');

        if ($plans->isNotEmpty()) {
            $reasons[] = sprintf(
                '%s priced in it (%s)',
                $this->count($plans->count(), 'rate plan is', 'rate plans are'),
                $this->names($plans),
            );
        }

        $owners = Owner::query()->forOrganization($organization)->where('payout_currency', $code)->count();

        if ($owners > 0) {
            $reasons[] = sprintf('%s paid out in it', $this->count($owners, 'owner is', 'owners are'));
        }

        $overrides = ExchangeRateOverride::query()->forOrganization($organization)
            ->where(fn ($query) => $query->where('base_currency', $code)->orWhere('quote_currency', $code))
            ->orderBy('base_currency')
            ->get();

        if ($overrides->isNotEmpty()) {
            $reasons[] = sprintf(
                'a manual rate is set for %s (clear it first)',
                $overrides->map(fn (ExchangeRateOverride $o): string => $o->base_currency.'→'.$o->quote_currency)->implode(', '),
            );
        }

        if ($reasons === []) {
            return null;
        }

        return sprintf('%s is in use, so it was not removed: %s.', $code, implode('; ', $reasons));
    }

    /**
     * How many things of each kind use each currency, for the list.
     *
     * Counts only: the names are in the refusal, which needs the permission to
     * change settings, so the list never shows a listing to somebody who may
     * only see the calendar.
     *
     * @return array<string, array{listings: int, properties: int}>
     */
    public function usage(Organization $organization): array
    {
        $listings = Listing::query()->forOrganization($organization)
            ->selectRaw('upper(currency) as code, count(*) as total')->groupByRaw('upper(currency)')
            ->pluck('total', 'code');
        $properties = Property::query()->forOrganization($organization)
            ->selectRaw('upper(currency) as code, count(*) as total')->groupByRaw('upper(currency)')
            ->pluck('total', 'code');

        $usage = [];

        foreach ($listings->keys()->merge($properties->keys())->unique() as $code) {
            $usage[(string) $code] = [
                'listings' => (int) ($listings[$code] ?? 0),
                'properties' => (int) ($properties[$code] ?? 0),
            ];
        }

        return $usage;
    }

    /**
     * The first list: CAD, USD, the base currency and whatever is in use.
     *
     * Inserted without events, ignoring any already there, so two first reads
     * at once cannot fail or duplicate, and no audit row claims a person did it.
     */
    private function seed(Organization $organization): void
    {
        $now = now();

        $rows = collect(self::PRESETS)
            ->merge($this->usedCodes($organization))
            ->filter(fn (string $code): bool => IsoCurrencies::isValid($code))
            ->unique()
            ->map(fn (string $code): array => [
                'id' => (string) Str::ulid(),
                'organization_id' => $organization->getKey(),
                'code' => $code,
                'name' => IsoCurrencies::name($code),
                'symbol' => IsoCurrencies::symbol($code),
                'created_at' => $now,
                'updated_at' => $now,
            ])
            ->values()
            ->all();

        DB::table('organization_currencies')->insertOrIgnore($rows);
    }

    private function count(int $count, string $one, string $many): string
    {
        return $count.' '.($count === 1 ? $one : $many);
    }

    /**
     * @param  Collection<int, mixed>  $names
     */
    private function names(Collection $names): string
    {
        $shown = $names->filter()->take(5)->implode(', ');
        $more = $names->count() - min(5, $names->filter()->count());

        return $more > 0 ? sprintf('%s and %d more', $shown, $more) : $shown;
    }
}
