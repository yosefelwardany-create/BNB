<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Strategies;

/**
 * What one strategy proposes for one night.
 *
 * `kind` is the pricing-rule kind the adjustment corresponds to
 * (`last_minute`, `gap_night`, `orphan_night`, …), so the change log names it
 * in the same vocabulary as the pricing rules.
 */
final class StrategyAdjustment
{
    public function __construct(
        public readonly string $key,
        public readonly string $kind,
        public readonly string $label,
        /** Signed: -500 is 5% lower, 1000 is 10% higher. */
        public readonly int $basisPoints,
        public readonly string $detail = '',
    ) {}

    /**
     * @return array{key: string, kind: string, label: string, basis_points: int, detail: string}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'kind' => $this->kind,
            'label' => $this->label,
            'basis_points' => $this->basisPoints,
            'detail' => $this->detail,
        ];
    }
}
