<?php

declare(strict_types=1);

namespace App\Domain\Pricing\DataObjects;

use App\Domain\Pricing\Models\AutomaticNightRate;
use App\Domain\Pricing\Services\AutomaticPricing;
use App\Domain\Pricing\Strategies\StrategyAdjustment;
use App\Support\Money\Money;

/**
 * One night as automatic pricing sees it: what the rules make it, what the
 * strategies would do, the floor, and the price before and after.
 *
 * `current` is what the pricing engine charges for the night now, which is
 * what the channels are sent. `proposed` is what it would charge with the
 * strategies applied. They are equal for a night with a manual price, a
 * booked night and a night a person reverted, because automation leaves
 * those alone.
 */
final class PlannedNight
{
    /** What the engine charges for the night now. */
    public readonly Money $current;

    /** What it would charge with the strategies applied. */
    public readonly Money $proposed;

    /**
     * @param  list<StrategyAdjustment>  $adjustments
     */
    public function __construct(
        public readonly string $listingId,
        public readonly string $date,
        public readonly bool $available,
        public readonly Money $base,
        public readonly array $adjustments,
        /** The strategies combined; what would be stored for the night. */
        public readonly int $basisPoints,
        /** What is stored for the night now (0 when nothing, or not Automatic). */
        public readonly int $currentBasisPoints,
        public readonly ?Money $floor,
        public readonly ?Money $override,
        public readonly bool $held,
        /** The night's minimum stay, for the Pricing page's table; null where none is set. */
        public readonly ?int $minimumNights = null,
    ) {
        $this->current = AutomaticPricing::price($base, $currentBasisPoints, $floor, $override);
        $this->proposed = AutomaticPricing::price($base, $this->targetBasisPoints(), $floor, $override);
    }

    /** Whether automation may set this night at all. */
    public function isAdjustable(): bool
    {
        return $this->override === null && $this->available && ! $this->held;
    }

    /** The adjustment automation would store: none where it may not touch the night. */
    public function targetBasisPoints(): int
    {
        return $this->isAdjustable() ? $this->basisPoints : ($this->held ? $this->currentBasisPoints : 0);
    }

    public function changes(): bool
    {
        return ! $this->current->equals($this->proposed);
    }

    /** The night's price with the strategies, before the floor. */
    public function adjusted(): Money
    {
        return AutomaticNightRate::applyTo($this->base, $this->targetBasisPoints());
    }

    public function floorApplies(): bool
    {
        return $this->override === null && $this->floor !== null && $this->adjusted()->lessThan($this->floor);
    }

    public function reason(): string
    {
        return AutomaticNightRate::describeStrategies(
            array_map(fn (StrategyAdjustment $a): array => $a->toArray(), $this->adjustments),
            $this->basisPoints,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $adjusted = $this->adjusted();

        return [
            'listing_id' => $this->listingId,
            'date' => $this->date,
            'available' => $this->available,
            'base' => $this->base->jsonSerialize(),
            'adjustment_basis_points' => $this->targetBasisPoints(),
            'adjustment' => $adjusted->subtract($this->base)->jsonSerialize(),
            // Only what applies: a manual, booked or reverted night lists none.
            'strategies' => $this->isAdjustable()
                ? array_map(fn (StrategyAdjustment $a): array => $a->toArray(), $this->adjustments)
                : [],
            'floor' => $this->floor?->jsonSerialize(),
            'floor_applied' => $this->floorApplies(),
            'override' => $this->override?->jsonSerialize(),
            'held' => $this->held,
            'minimum_nights' => $this->minimumNights,
            'current' => $this->current->jsonSerialize(),
            'final' => $this->proposed->jsonSerialize(),
            'changes' => $this->changes(),
        ];
    }
}
