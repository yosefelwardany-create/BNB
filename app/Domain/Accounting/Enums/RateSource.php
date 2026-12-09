<?php

declare(strict_types=1);

namespace App\Domain\Accounting\Enums;

/**
 * Where an account's daily exchange rates come from.
 *
 * Both live sources are free, need no key and are read-only: nothing is sent
 * to them but the pair asked about.
 *
 *  - Bank of Canada (Valet API): the Bank's daily average, published every
 *    business day around 16:30 Toronto time. Every series it publishes is a
 *    currency against the Canadian dollar, so a pair without CAD is crossed
 *    through it (USD→EUR = USD→CAD ÷ EUR→CAD), as the Bank itself suggests.
 *  - European Central Bank, through Frankfurter (api.frankfurter.dev), which
 *    republishes the ECB's reference rates (about 30 currencies, published
 *    around 16:00 Frankfurt time) and converts to any base.
 *  - Manual: nothing is fetched for this account. Its rates are the ones
 *    staff type, and whatever is already stored.
 *
 * The value is also what an `exchange_rates` row records as its `source`, so a
 * stored rate says where it came from.
 */
enum RateSource: string
{
    case BankOfCanada = 'bank_of_canada';
    case Ecb = 'ecb';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::BankOfCanada => 'Bank of Canada',
            self::Ecb => 'European Central Bank (via Frankfurter)',
            self::Manual => 'Manual: rates typed by staff',
        };
    }

    public function isLive(): bool
    {
        return $this !== self::Manual;
    }

    /**
     * A source key as a person reads it, including ones this enum does not
     * name: a rate imported by hand says `manual`, a test or an old import
     * something else.
     */
    public static function describe(?string $source): string
    {
        $known = $source === null ? null : self::tryFrom($source);

        return $known?->label() ?? match ($source) {
            null, '' => 'Unknown',
            default => ucfirst(str_replace('_', ' ', $source)),
        };
    }
}
