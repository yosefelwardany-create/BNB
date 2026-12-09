<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Strategies;

use App\Domain\Pricing\Models\PricingRule;

/**
 * A premium on weekend nights, and optionally a different one on weekdays.
 *
 * "Weekend nights" are Friday and Saturday by default: the nights a weekend
 * guest sleeps, which is also how the rule evaluator reads a weekend. Either
 * percentage may be negative, for a property that sells better midweek.
 */
class DayOfWeekPremiums extends RuleBackedStrategy
{
    public const KEY = 'weekday_premiums';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Weekend and weekday premiums';
    }

    public function group(): string
    {
        return self::GROUP_MARKET;
    }

    public function adjust(StrategyInput $input, array $config): StrategyResult
    {
        $weekend = array_values(array_map('intval', (array) ($config['weekend_days'] ?? [5, 6])));
        $weekday = array_values(array_diff(range(0, 6), $weekend));

        $rules = [];

        foreach ([['Weekend', $weekend, $config['weekend_percent'] ?? 0], ['Weekday', $weekday, $config['weekday_percent'] ?? 0]] as [$label, $days, $percent]) {
            $points = self::basisPoints($percent);

            if ($points === 0 || $days === []) {
                continue;
            }

            $rules[] = [$label, $points, $this->rule([
                'kind' => PricingRule::KIND_DAY_OF_WEEK,
                'days_of_week' => $days,
            ])];
        }

        $adjustments = [];

        foreach ($input->nights as $night) {
            foreach ($rules as [$label, $points, $rule]) {
                if ($this->matches($rule, $input, $night)) {
                    $adjustments[$night->date] = new StrategyAdjustment(
                        key: self::KEY,
                        kind: PricingRule::KIND_DAY_OF_WEEK,
                        label: $label,
                        basisPoints: $points,
                        detail: $label.' night',
                    );

                    break;
                }
            }
        }

        return new StrategyResult($adjustments);
    }
}
