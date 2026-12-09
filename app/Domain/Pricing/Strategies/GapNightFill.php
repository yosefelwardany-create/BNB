<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Strategies;

use App\Domain\Pricing\Models\PricingRule;

/**
 * Discount the short gaps between bookings.
 *
 * A gap is a stretch of sellable nights with a booked (or closed) night on
 * both sides, no longer than `max_gap_nights`. A gap of one night is an
 * orphan night, which is the hardest to sell and gets its own, usually
 * deeper, discount. These are the pricing-rule kinds `gap_night` and
 * `orphan_night`, which until now were names with no logic behind them: a
 * rule is matched night by night and cannot see the bookings either side.
 *
 * A stretch that starts tonight is not a gap (yesterday is not for sale);
 * last-minute decay is what covers it. A gap shorter than the listing's
 * minimum stay still cannot be booked at this price, and nothing here
 * changes stay rules: that stays a person's call.
 */
class GapNightFill implements PricingStrategy
{
    public const KEY = 'gap_fill';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Gap night fill';
    }

    public function group(): string
    {
        return self::GROUP_FILL;
    }

    public function adjust(StrategyInput $input, array $config): StrategyResult
    {
        $longest = max(1, (int) ($config['max_gap_nights'] ?? 3));
        $nights = $input->nights;
        $adjustments = [];
        $count = count($nights);
        $index = 0;

        while ($index < $count) {
            if (! $nights[$index]->available) {
                $index++;

                continue;
            }

            $start = $index;

            while ($index < $count && $nights[$index]->available) {
                $index++;
            }

            $length = $index - $start;
            $closedBefore = $start > 0;
            $closedAfter = $index < $count;

            if (! $closedBefore || ! $closedAfter || $length > $longest) {
                continue;
            }

            $orphan = $length === 1;
            $percent = (float) ($orphan ? ($config['orphan_percent'] ?? 0) : ($config['gap_percent'] ?? 0));

            if ($percent <= 0) {
                continue;
            }

            for ($i = $start; $i < $index; $i++) {
                $adjustments[$nights[$i]->date] = new StrategyAdjustment(
                    key: self::KEY,
                    kind: $orphan ? PricingRule::KIND_ORPHAN_NIGHT : PricingRule::KIND_GAP_NIGHT,
                    label: $orphan ? 'Orphan night' : 'Gap night',
                    basisPoints: -(int) round($percent * 100),
                    detail: $orphan
                        ? 'A single night between two bookings'
                        : sprintf('A gap of %d nights between two bookings', $length),
                );
            }
        }

        return new StrategyResult($adjustments);
    }
}
