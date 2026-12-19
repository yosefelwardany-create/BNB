<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant\Data;

/**
 * One night that has passed, as the pricing bot learns from it: how many
 * units could be sold, how many were, and what they earned.
 *
 * Counted in units, so a building selling twelve studios reads as twelve
 * chances a night; a whole flat has one. A blocked or closed unit was not
 * for sale, so it says nothing about demand and is left out of `sellable()`.
 */
final class PastNight
{
    public function __construct(
        public readonly string $date,
        public readonly int $sold = 0,
        /** Units nobody had bought that could still have been. */
        public readonly int $open = 0,
        /** Room revenue earned on the night, in minor units of the property's currency. */
        public readonly int $revenue = 0,
    ) {}

    public function sellable(): int
    {
        return $this->sold + $this->open;
    }
}
