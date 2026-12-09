<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Strategies;

use App\Domain\Pricing\DataObjects\PricingContext;
use App\Domain\Pricing\Models\PricingRule;
use App\Domain\Pricing\Services\PricingRuleEvaluator;

/**
 * A strategy that a pricing rule can express, decided by the rule evaluator.
 *
 * Weekend premiums, booking-window premiums and seasonal windows are exactly
 * what `PricingRule` and its evaluator already describe: a day of the week, a
 * lead time, a stay window. So they are built as rules, in memory and never
 * saved, and matched by the same evaluator the engine uses. Saving them as
 * real rules would apply them in every mode at once, which is the one thing
 * Off and Suggest only must not do.
 *
 * Each night is matched as a one-night stay booked today, so "days ahead" is
 * the distance to that night. (The rate calendar matches its rules against
 * the first night of the window instead, which is why lead-time rules are not
 * the place for this.)
 */
abstract class RuleBackedStrategy implements PricingStrategy
{
    public function __construct(protected readonly PricingRuleEvaluator $evaluator) {}

    protected function matches(PricingRule $rule, StrategyInput $input, NightState $night): bool
    {
        $context = new PricingContext(
            listing: $input->listing,
            checkIn: $night->day,
            checkOut: $night->day->addDay(),
            adults: min(2, $input->listing->maxOccupancy()),
            bookingDate: $input->today,
        );

        return $this->evaluator->matches($rule, $context, $night->day);
    }

    /**
     * A rule in memory only, for the evaluator.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function rule(array $attributes): PricingRule
    {
        return new PricingRule($attributes + [
            'name' => $this->label(),
            'is_active' => true,
        ]);
    }

    protected static function basisPoints(float|int|string $percent): int
    {
        return (int) round((float) $percent * 100);
    }
}
