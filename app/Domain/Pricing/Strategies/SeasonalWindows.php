<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Strategies;

use App\Domain\Pricing\Models\PricingRule;

/**
 * Named date windows with their own percentage: a season, a festival, a
 * conference week.
 *
 * Each window is a pricing rule's own stay window (`stay_from`..`stay_to`,
 * both nights included). Windows that overlap all apply, one on the result of
 * the other, as overlapping seasonal rules do.
 */
class SeasonalWindows extends RuleBackedStrategy
{
    public const KEY = 'seasonal';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Seasons and events';
    }

    public function group(): string
    {
        return self::GROUP_MARKET;
    }

    public function adjust(StrategyInput $input, array $config): StrategyResult
    {
        $windows = [];

        foreach ((array) ($config['windows'] ?? []) as $window) {
            $points = self::basisPoints($window['percent'] ?? 0);

            if ($points === 0 || empty($window['from']) || empty($window['to'])) {
                continue;
            }

            $windows[] = [(string) ($window['name'] ?? 'Season'), $points, $this->rule([
                'kind' => PricingRule::KIND_SEASONAL,
                'stay_from' => $window['from'],
                'stay_to' => $window['to'],
            ])];
        }

        $adjustments = [];

        foreach ($input->nights as $night) {
            $total = 1.0;
            $names = [];

            foreach ($windows as [$name, $points, $rule]) {
                if ($this->matches($rule, $input, $night)) {
                    $total *= 1 + $points / 10000;
                    $names[] = $name;
                }
            }

            if ($names === []) {
                continue;
            }

            $adjustments[$night->date] = new StrategyAdjustment(
                key: self::KEY,
                kind: PricingRule::KIND_SEASONAL,
                label: implode(' + ', $names),
                basisPoints: (int) round(($total - 1) * 10000),
                detail: 'Inside '.implode(', ', $names),
            );
        }

        return new StrategyResult($adjustments);
    }
}
