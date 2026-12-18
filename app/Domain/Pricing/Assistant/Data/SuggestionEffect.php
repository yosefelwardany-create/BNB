<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant\Data;

/**
 * What a suggestion is expected to do, where the data supports a figure.
 *
 * A figure the data cannot support is null, never a guess; `basis` says in
 * plain words what the figures rest on, assumptions included.
 */
final class SuggestionEffect
{
    public const LOW = 'low';

    public const MEDIUM = 'medium';

    public const HIGH = 'high';

    public function __construct(
        /** 12.0 is 12% higher, -10.0 is 10% lower. */
        public readonly ?float $priceChangePct,
        /** Percentage points of the affected nights expected to sell. */
        public readonly ?float $occupancyChangePts,
        /** In the property's currency, major units, over the affected dates. */
        public readonly ?float $revenueChange,
        public readonly string $confidence,
        public readonly string $basis,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'price_change_pct' => $this->priceChangePct,
            'occupancy_change_pts' => $this->occupancyChangePts,
            'revenue_change' => $this->revenueChange,
            'confidence' => $this->confidence,
            'basis' => $this->basis,
        ];
    }
}
