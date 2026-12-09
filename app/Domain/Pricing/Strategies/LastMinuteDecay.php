<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Strategies;

use App\Domain\Pricing\Models\PricingRule;

/**
 * Lower the first empty nights coming up, a step deeper each night, until
 * one is booked.
 *
 * Yasser's example, as he put it: look at the next N days (14 by default),
 * take the first run of unbooked nights, drop the first three slightly (5%),
 * the next one more (10%), then deeper steps (15%, 20%, …) each night until a
 * booked night ends the run.
 *
 * Read literally, and so implemented:
 *
 *  - The window starts at the property's own today and is `window_days`
 *    nights long.
 *  - The run is the first unbroken stretch of sellable nights in the window.
 *    It may start after tonight when tonight is booked. A booked night, or
 *    one closed by hand, ends it; nights after that are left alone, however
 *    empty.
 *  - The n-th night of the run gets the n-th step. Past the last step, the
 *    last step repeats: the list is the whole schedule, and a person who
 *    wants it to go deeper adds a step.
 *  - A night with a manual price still counts as a night of the run (it is
 *    unbooked), but automation does not change it.
 *
 * "Restored automatically when the night is booked or the days change" falls
 * out of the recompute: it runs at the property's midnight and after every
 * booking or cancellation, and a night that is no longer in the run gets no
 * decay, so its price goes back. The floor still clamps every step.
 *
 * This cannot be a pricing rule: whether a night is in the run depends on
 * every booking between today and that night, not on the night itself.
 */
class LastMinuteDecay implements PricingStrategy
{
    public const KEY = 'last_minute_decay';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Last-minute decay';
    }

    public function group(): string
    {
        return self::GROUP_FILL;
    }

    public function adjust(StrategyInput $input, array $config): StrategyResult
    {
        $steps = array_values(array_map(fn ($step): float => (float) $step, (array) ($config['steps_percent'] ?? [])));
        $window = max(1, (int) ($config['window_days'] ?? 14));

        if ($steps === []) {
            return new StrategyResult;
        }

        $end = $input->today->addDays($window);
        $position = null;
        $adjustments = [];

        foreach ($input->nights as $night) {
            if ($night->day->greaterThanOrEqualTo($end)) {
                break;
            }

            if (! $night->available) {
                // The run ends at the first booked night after it began.
                if ($position !== null) {
                    break;
                }

                continue;
            }

            $position = $position === null ? 0 : $position + 1;
            $percent = $steps[min($position, count($steps) - 1)];

            $adjustments[$night->date] = new StrategyAdjustment(
                key: self::KEY,
                kind: PricingRule::KIND_LAST_MINUTE,
                label: $this->label(),
                basisPoints: -(int) round($percent * 100),
                detail: sprintf('Night %d of the first unbooked run in the next %d days', $position + 1, $window),
            );
        }

        return new StrategyResult($adjustments);
    }
}
