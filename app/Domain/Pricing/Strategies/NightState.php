<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Strategies;

use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What a strategy may know about one night: its date, whether it can still
 * be sold, any manual price on it, and what the pricing rules make it.
 */
final class NightState
{
    public function __construct(
        public readonly string $date,
        public readonly CarbonImmutable $day,
        /** Unbooked and not closed by hand: a night somebody could still buy. */
        public readonly bool $available,
        public readonly Money $base,
        /** A manual calendar price in minor units; automation never touches the night. */
        public readonly ?int $override = null,
    ) {}
}
