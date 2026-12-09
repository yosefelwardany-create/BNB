<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Strategies;

use App\Domain\Pricing\Models\PricingRule;

/**
 * A surcharge on nights far out.
 *
 * Somebody booking a night months ahead is planning, not hunting a deal, and
 * a night that far out has every chance to sell later at the full price. So
 * nights at least `days_ahead` away carry `percent` more; as the night comes
 * closer than that, the surcharge goes away at the next recompute.
 *
 * Built as the pricing rule's own `lead_time_min` condition, matched per
 * night. Automatic pricing looks 180 nights ahead, so a threshold beyond that
 * would never apply and is refused when saved.
 */
class EarlyBookingPremium extends RuleBackedStrategy
{
    public const KEY = 'early_booking';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Far-out surcharge';
    }

    public function group(): string
    {
        return self::GROUP_MARKET;
    }

    public function adjust(StrategyInput $input, array $config): StrategyResult
    {
        $points = self::basisPoints($config['percent'] ?? 0);
        $ahead = max(1, (int) ($config['days_ahead'] ?? 60));

        if ($points === 0) {
            return new StrategyResult;
        }

        $rule = $this->rule([
            'kind' => PricingRule::KIND_EARLY_BOOKING,
            'conditions' => ['lead_time_min' => $ahead],
        ]);

        $adjustments = [];

        foreach ($input->nights as $night) {
            if ($this->matches($rule, $input, $night)) {
                $adjustments[$night->date] = new StrategyAdjustment(
                    key: self::KEY,
                    kind: PricingRule::KIND_EARLY_BOOKING,
                    label: $this->label(),
                    basisPoints: $points,
                    detail: sprintf('%d or more days ahead', $ahead),
                );
            }
        }

        return new StrategyResult($adjustments);
    }
}
