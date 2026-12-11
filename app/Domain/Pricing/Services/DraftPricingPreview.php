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
use App\Support\Money\Money;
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
 *
 * Each strategy card also gets its own short calendar ({@see strips()}): the
 * coming nights with that strategy alone, worked out in the same request so
 * editing a card costs one request for the whole page, not one per card.
 */
final class DraftPricingPreview
{
    /** Nights on each strategy card's calendar strip. */
    public const STRIP_NIGHTS = 14;

    public function __construct(
        private readonly AutomaticPricing $pricing,
        private readonly Container $container,
    ) {}

    /**
     * @return array{nights: list<array<string, mixed>>, notes: list<string>, floor: ?array<string, mixed>, examples: array<string, array{night: ?array<string, mixed>, notes: list<string>}>, strategies: array<string, array{enabled: bool, nights: list<array<string, mixed>>}>}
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
            'strategies' => $this->strips($property, $draft, $listing, $today),
        ];
    }

    /**
     * Each strategy card's calendar strip: the next {@see STRIP_NIGHTS}
     * nights as that strategy alone would price them, ticked or not.
     *
     * Every strip is a plan of its own ({@see AutomaticPricing::plan()}) on a
     * copy of the draft with every other strategy switched off and this one
     * on, so its numbers are exactly what saving that strategy on its own
     * would charge: the typed floor clamps, a manual price wins, a booked or
     * reverted night is left alone. Nothing is worked out here twice.
     *
     * Planned over the table's 30 nights and cut to the strip, because gap
     * fill needs to see the booking after a gap to call it one: a gap that
     * starts on night 12 ends after night 14.
     *
     * `change` is against the night's price without the strategy (the rules
     * price, lifted to the floor where it is below it), so a night the floor
     * raises anyway does not read as the strategy raising it. It is nothing
     * on a night automation leaves alone.
     *
     * @return array<string, array{enabled: bool, nights: list<array<string, mixed>>}>
     */
    private function strips(Property $property, PropertyPricing $draft, Listing $listing, CarbonImmutable $today): array
    {
        $config = $draft->strategyConfig();
        $strips = [];

        foreach (StrategyCatalogue::ORDER as $key) {
            $only = [];

            foreach ($config as $other => $parameters) {
                $only[$other] = ['enabled' => $other === $key] + $parameters;
            }

            $alone = $draft->replicate();
            $alone->strategies = $only;

            $nights = $this->pricing->plan($property, $alone, $listing, $today, AutomaticPricing::TABLE_NIGHTS)['nights'];

            $strips[$key] = [
                'enabled' => (bool) ($config[$key]['enabled'] ?? false),
                'nights' => array_map(
                    fn (PlannedNight $night): array => $this->stripNight($night),
                    array_slice($nights, 0, self::STRIP_NIGHTS),
                ),
            ];
        }

        return $strips;
    }

    /**
     * One night of a strip.
     *
     * @return array<string, mixed>
     */
    private function stripNight(PlannedNight $night): array
    {
        $adjustable = $night->isAdjustable();
        $without = AutomaticPricing::price($night->base, 0, $night->floor, $night->override);
        $change = $adjustable ? $night->proposed->subtract($without) : Money::zero($night->base->currency);
        $adjustment = $adjustable && $night->basisPoints !== 0 ? ($night->adjustments[0] ?? null) : null;

        return [
            'date' => $night->date,
            'available' => $night->available,
            'manual' => $night->override !== null,
            'held' => $night->held,
            'base' => $night->base->jsonSerialize(),
            'price' => $night->proposed->jsonSerialize(),
            'change' => $change->jsonSerialize(),
            // The change as a share of the price without the strategy, for a
            // cell too small for money.
            'change_basis_points' => $without->minorUnits > 0
                ? (int) round($change->minorUnits * 10000 / $without->minorUnits)
                : 0,
            'basis_points' => $night->targetBasisPoints(),
            'floor_applied' => $night->floorApplies(),
            'label' => $adjustment?->label,
            'detail' => $adjustment?->detail,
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
