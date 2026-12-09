<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Strategies;

/**
 * One way of moving nightly prices that a pricing rule cannot express.
 *
 * Pricing rules are fixed data matched night by night. A strategy is allowed
 * to look across the calendar: which nights are booked, where the first run
 * of empty nights starts, how full the next month is. That is what "lower the
 * price the longer it stays unbooked" needs and a rule cannot do.
 *
 * Strategies only propose adjustments, in basis points on the rule-priced
 * rate. They never write anything and never see the floor: the recompute
 * combines them, and the pricing engine clamps the result at the property's
 * minimum nightly price as its last step, whatever the strategies said.
 *
 * Two groups, because they combine differently:
 *
 *  - market strategies (season, day of week, booking window, pacing) each
 *    say what a night is worth and stack, one on the result of the other;
 *  - fill strategies (gap nights, last-minute decay) are discounts to get an
 *    empty night sold, and a night gets the deepest one only. Stacking a gap
 *    discount on a last-minute discount would discount the same reason twice.
 */
interface PricingStrategy
{
    public const GROUP_MARKET = 'market';

    public const GROUP_FILL = 'fill';

    public function key(): string;

    public function label(): string;

    public function group(): string;

    /**
     * @param  array<string, mixed>  $config  This strategy's parameters, normalised.
     */
    public function adjust(StrategyInput $input, array $config): StrategyResult;
}
