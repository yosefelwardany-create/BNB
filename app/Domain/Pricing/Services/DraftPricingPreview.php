<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\Listings\Models\Listing;
use App\Domain\Pricing\DataObjects\PlannedNight;
use App\Domain\Pricing\Models\AutomaticNightRate;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Strategies\NightState;
use App\Domain\Pricing\Strategies\PricingStrategy;
use App\Domain\Pricing\Strategies\StrategyCatalogue;
use App\Domain\Pricing\Strategies\StrategyInput;
use App\Domain\Properties\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;

/**
 * The Pricing page's live preview: what settings nobody has saved yet would
 * do to the coming nights, so a person sees a strategy's effect while they
 * edit it rather than after saving.
 *
 * **It reads only.** The draft is a settings model that is never saved, the
 * nights are priced by {@see AutomaticPricing::plan()} (the same path as the
 * page's 30-night table, the activation preview and the recompute), and
 * nothing is stored, logged or marked for a channel. So the nights it shows
 * are the nights the table shows once the same settings are saved.
 *
 * The strategies are applied whatever the mode: while a property is Off this
 * is how a person sees what a strategy would do before choosing Suggest only
 * or Automatic, and the page says that nothing is applied.
 */
final class DraftPricingPreview
{
    public function __construct(
        private readonly AutomaticPricing $pricing,
        private readonly Container $container,
    ) {}

    /**
     * @return array{nights: list<array<string, mixed>>, notes: list<string>, floor: ?array<string, mixed>, examples: array<string, array{night: ?array<string, mixed>, notes: list<string>}>}
     */
    public function preview(Property $property, PropertyPricing $draft, Listing $listing): array
    {
        $today = $this->pricing->localToday($property);
        $plan = $this->pricing->plan($property, $draft, $listing, $today, AutomaticPricing::TABLE_NIGHTS);

        return [
            'nights' => array_map(fn (PlannedNight $night): array => $night->toArray(), $plan['nights']),
            'notes' => array_values(array_unique($plan['notes'])),
            'floor' => $draft->floorIn($listing->currency)?->jsonSerialize(),
            'examples' => $this->examples($property, $draft, $listing, $today),
        ];
    }

    /**
     * One worked example per strategy, ticked or not: the first coming night
     * that strategy would move on its own, from this listing's real rates
     * and calendar.
     *
     * Looked for over the whole horizon, so a far-out surcharge or a season
     * months away still finds its night. A night automation leaves alone (a
     * manual price, booked, reverted) is never the example. Null when the
     * strategy would move no night, with whatever the strategy said about
     * why (pacing that could not read the figures says so); the page then
     * shows a generic example and labels it as one.
     *
     * @return array<string, array{night: ?array<string, mixed>, notes: list<string>}>
     */
    private function examples(Property $property, PropertyPricing $draft, Listing $listing, CarbonImmutable $today): array
    {
        $nights = $this->pricing->plan($property, $draft, $listing, $today, StrategyCatalogue::HORIZON_DAYS, withStrategies: false)['nights'];

        $input = new StrategyInput($property, $listing, $today, array_map(
            fn (PlannedNight $night): NightState => new NightState(
                date: $night->date,
                day: CarbonImmutable::parse($night->date),
                available: $night->available,
                base: $night->base,
                override: $night->override?->minorUnits,
            ),
            $nights,
        ));

        $config = $draft->strategyConfig();
        $examples = [];

        foreach (StrategyCatalogue::ORDER as $key) {
            /** @var PricingStrategy $strategy */
            $strategy = $this->container->make(StrategyCatalogue::classes()[$key]);
            $result = $strategy->adjust($input, $config[$key]);
            $example = null;

            foreach ($nights as $night) {
                $adjustment = $result->adjustments[$night->date] ?? null;

                if ($adjustment === null || $adjustment->basisPoints === 0 || ! $night->isAdjustable()) {
                    continue;
                }

                $adjusted = AutomaticNightRate::applyTo($night->base, $adjustment->basisPoints);

                $example = [
                    'date' => $night->date,
                    'base' => $night->base->jsonSerialize(),
                    'price' => AutomaticPricing::price($night->base, $adjustment->basisPoints, $night->floor, null)->jsonSerialize(),
                    'basis_points' => $adjustment->basisPoints,
                    'label' => $adjustment->label,
                    'detail' => $adjustment->detail,
                    'at_floor' => $night->floor !== null && $adjusted->lessThan($night->floor),
                ];

                break;
            }

            $examples[$key] = ['night' => $example, 'notes' => array_values($result->notes)];
        }

        return $examples;
    }
}
