<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Strategies;

use App\Domain\Listings\Models\Listing;
use App\Domain\Properties\Models\Property;
use Carbon\CarbonImmutable;

/**
 * The calendar a strategy reads: consecutive nights from the property's own
 * "today", in order.
 */
final class StrategyInput
{
    /**
     * @param  list<NightState>  $nights
     */
    public function __construct(
        public readonly Property $property,
        public readonly Listing $listing,
        /** The property's local date, at midnight. */
        public readonly CarbonImmutable $today,
        public readonly array $nights,
    ) {}
}
