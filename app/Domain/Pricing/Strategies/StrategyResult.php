<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Strategies;

/**
 * A strategy's proposals, by night, and anything the person should be told
 * (a strategy that had nothing to go on says so rather than doing nothing
 * silently).
 */
final class StrategyResult
{
    /**
     * @param  array<string, StrategyAdjustment>  $adjustments  date => adjustment
     * @param  list<string>  $notes
     */
    public function __construct(
        public readonly array $adjustments = [],
        public readonly array $notes = [],
    ) {}
}
