<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Contracts;

use App\Domain\Accounting\DataObjects\RateObservation;
use App\Domain\Integrations\Exceptions\ExchangeRateFeedException;

/**
 * A public source of daily exchange rates that the daily fetch reads from.
 *
 * Not an {@see ExchangeRateProviderInterface}: a provider answers conversions
 * from what is stored, by date; a feed is only ever asked "what is the latest
 * published rate", and its answer is stored with the date the source gave it.
 * Keeping the two apart is what keeps a conversion from ever waiting on, or
 * changing with, somebody else's server.
 */
interface ExchangeRateFeedInterface
{
    /** The key stored as an exchange rate's `source`. */
    public function key(): string;

    public function displayName(): string;

    /**
     * The latest published rate to multiply an amount in `$base` by to express
     * it in `$quote`, with the date the source published it for.
     *
     * @throws ExchangeRateFeedException when the source cannot be reached, or
     *                                   publishes no rate for the pair
     */
    public function latest(string $base, string $quote): RateObservation;
}
