<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\Availability\Services\AvailabilityEngine;
use App\Domain\Channels\Jobs\PushChannelChanges;
use App\Domain\Channels\Services\ChannelSynchroniser;
use App\Domain\Listings\Models\Listing;
use App\Domain\Pricing\DataObjects\PlannedNight;
use App\Domain\Pricing\Models\AutomaticNightRate;
use App\Domain\Pricing\Models\AutomaticPricingChange;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Strategies\NightState;
use App\Domain\Pricing\Strategies\PricingStrategy;
use App\Domain\Pricing\Strategies\StrategyAdjustment;
use App\Domain\Pricing\Strategies\StrategyCatalogue;
use App\Domain\Pricing\Strategies\StrategyInput;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Automatic pricing: what the strategies would do, and doing it.
 *
 * Everything about Manage > Pricing that is more than a setting lives here:
 * the 30-night table, the preview before Automatic, the recompute, the
 * revert, and switching Automatic off. One rule runs through all of it:
 *
 * **Nothing is written unless the property is Automatic.** {@see apply()}
 * re-reads the mode under a row lock and does nothing for Off or Suggest
 * only; the table and the preview only read. Every write is a row in
 * `automatic_night_rates` (what the engine adds for the night), a row in
 * `automatic_pricing_changes` (night, old, new, why, which run) and the
 * channel mappings marked dirty for exactly the nights whose price moved, so
 * the existing push ({@see PushChannelChanges})
 * sends them. Nothing here calls a channel.
 *
 * **What automation never touches:** a night with a manual calendar price, a
 * booked or closed night (its adjustment is removed, which is how "restored
 * when the night is booked" happens), a night a person reverted, and a
 * listing sold in a currency other than the property's (nothing converts).
 *
 * Prices are worked out with the engine's own arithmetic
 * ({@see AutomaticNightRate::applyTo()}, then the floor, then the manual
 * price), so the preview, the log and what a guest is charged agree.
 */
class AutomaticPricing
{
    public const TRIGGER_MIDNIGHT = 'midnight';

    public const TRIGGER_BOOKING = 'booking';

    public const TRIGGER_ACTIVATION = 'activation';

    public const TRIGGER_REVERT = 'revert';

    public const TRIGGER_SWITCHED_OFF = 'switched_off';

    /** Nights on the Pricing page's table. */
    public const TABLE_NIGHTS = 30;

    public function __construct(
        private readonly PricingEngine $engine,
        private readonly AvailabilityEngine $availability,
        private readonly ChannelSynchroniser $channels,
        private readonly Container $container,
    ) {}

    /**
     * The property's own date, at midnight. "Today" for a property is its
     * local today, never the server's.
     */
    public function localToday(Property $property): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($property->timezone ?: 'UTC')->toDateString());
    }

    /**
     * The listings automatic pricing prices: every one not archived, in the
     * property's currency, the primary first.
     *
     * @return Collection<int, Listing>
     */
    public function listings(Property $property): Collection
    {
        return $property->listings()
            ->where('status', '!=', 'archived')
            ->where('currency', $property->currency)
            ->with(['property', 'unitType', 'unit'])
            ->orderByDesc('is_primary')
            ->orderBy('created_at')
            ->get();
    }

    /**
     * Each night of a listing from `$from`, as the strategies see it and with
     * what they propose.
     *
     * `$withStrategies` false prices the nights with no strategy at all,
     * which is what the table shows while a property is Off.
     *
     * @return array{nights: list<PlannedNight>, notes: list<string>}
     */
    public function plan(
        Property $property,
        PropertyPricing $settings,
        Listing $listing,
        CarbonImmutable $from,
        int $days,
        bool $withStrategies = true,
    ): array {
        $to = $from->addDays($days);
        $currency = $listing->currency;
        $floor = $settings->floorIn($currency);

        $base = $this->engine->ruleRates($listing, $from, $to);
        $calendar = $this->availability->calendar($listing, $from, $to);

        $stored = $settings->isAutomatic()
            ? AutomaticNightRate::query()
                ->where('listing_id', $listing->getKey())
                ->where('night', '>=', $from->toDateString())
                ->where('night', '<', $to->toDateString())
                ->get()
                ->keyBy(fn (AutomaticNightRate $night): string => $night->night->toDateString())
            : collect();

        $states = [];
        $minimums = [];

        foreach ($calendar as $day) {
            $minimums[$day->date] = $day->minimumNights;
            $states[] = new NightState(
                date: $day->date,
                day: CarbonImmutable::parse($day->date),
                available: $day->isAvailable,
                base: $base[$day->date] ?? Money::zero($currency),
                override: $day->rateOverride,
            );
        }

        [$adjustments, $notes] = $withStrategies
            ? $this->propose(new StrategyInput($property, $listing, $from, $states), $settings)
            : [[], []];

        $nights = [];

        foreach ($states as $state) {
            $proposals = $adjustments[$state->date] ?? [];
            $row = $stored->get($state->date);
            $override = $state->override === null ? null : Money::of($state->override, $currency);

            $nights[] = new PlannedNight(
                listingId: (string) $listing->getKey(),
                date: $state->date,
                available: $state->available,
                base: $state->base,
                adjustments: $proposals,
                basisPoints: self::combine($proposals),
                currentBasisPoints: $row?->adjustment_basis_points ?? 0,
                floor: $floor,
                override: $override,
                held: (bool) ($row?->is_held ?? false),
                minimumNights: $minimums[$state->date] ?? null,
            );
        }

        return ['nights' => $nights, 'notes' => $notes];
    }

    /**
     * Thirty nights of a listing for the Pricing page: the next 30, or 30
     * from a later night the page has moved to.
     *
     * Off computes nothing automatic: the table shows the price as the rules
     * and the floor make it, with no adjustment column filled in. Suggest
     * only and Automatic show what the strategies set.
     *
     * The strategies read the calendar from the property's own today (how
     * far ahead a night is, how full the coming weeks are), so a later
     * window is planned from today and cut out, never planned as if its
     * first night were today. Nights past the strategies' horizon are ones
     * automation never sets, so they are shown at the rules' price, as
     * Automatic would leave them.
     *
     * @return array{nights: list<array<string, mixed>>, notes: list<string>, from: string}
     */
    public function table(Property $property, PropertyPricing $settings, Listing $listing, ?CarbonImmutable $from = null): array
    {
        $today = $this->localToday($property);
        $from = $from === null || $from->lessThan($today) ? $today : $from->startOfDay();
        $offset = (int) $today->diffInDays($from);
        $end = $offset + self::TABLE_NIGHTS;
        $horizon = StrategyCatalogue::HORIZON_DAYS;
        $withStrategies = ! $settings->isOff();

        $nights = [];
        $notes = [];

        if ($offset < $horizon) {
            $plan = $this->plan($property, $settings, $listing, $today, min($end, $horizon), withStrategies: $withStrategies);
            $nights = array_slice($plan['nights'], $offset);
            $notes = $plan['notes'];
        }

        if ($end > $horizon) {
            $start = max($offset, $horizon);
            $plan = $this->plan($property, $settings, $listing, $today->addDays($start), $end - $start, withStrategies: false);
            $nights = array_merge($nights, $plan['nights']);

            if ($withStrategies) {
                $notes[] = sprintf(
                    'Automatic pricing looks %d days ahead. Nights from %s keep the price the rules give them.',
                    $horizon,
                    $today->addDays($horizon)->format('j M Y'),
                );
            }
        }

        return [
            'nights' => array_map(fn (PlannedNight $night): array => $night->toArray(), $nights),
            'notes' => $notes,
            'from' => $from->toDateString(),
        ];
    }

    /**
     * What turning Automatic on (or running it now) would change: how many
     * nights, by how much in total, across every listing and the whole
     * horizon. Writes nothing.
     *
     * @return array<string, mixed>
     */
    public function preview(Property $property, PropertyPricing $settings): array
    {
        $today = $this->localToday($property);
        $changes = [];
        $notes = [];

        foreach ($this->listings($property) as $listing) {
            $plan = $this->plan($property, $settings, $listing, $today, StrategyCatalogue::HORIZON_DAYS);
            $notes = array_merge($notes, $plan['notes']);

            foreach ($plan['nights'] as $night) {
                if ($night->changes()) {
                    $changes[] = [$listing, $night];
                }
            }
        }

        $total = 0;
        $higher = 0;
        $lower = 0;

        foreach ($changes as [, $night]) {
            $delta = $night->proposed->minorUnits - $night->current->minorUnits;
            $total += $delta;
            $delta > 0 ? $higher++ : $lower++;
        }

        return [
            'currency' => $property->currency,
            'nights' => count($changes),
            'total_change' => Money::of($total, $property->currency)->jsonSerialize(),
            'higher' => $higher,
            'lower' => $lower,
            'from' => $today->toDateString(),
            'to' => $today->addDays(StrategyCatalogue::HORIZON_DAYS - 1)->toDateString(),
            'notes' => array_values(array_unique($notes)),
            'changes' => array_map(fn (array $pair): array => [
                'listing_id' => $pair[0]->getKey(),
                'listing_name' => $pair[0]->name,
                'date' => $pair[1]->date,
                'old' => $pair[1]->current->jsonSerialize(),
                'new' => $pair[1]->proposed->jsonSerialize(),
                'reason' => $pair[1]->reason(),
            ], array_slice($changes, 0, 60)),
        ];
    }

    /**
     * Turn Automatic on, after a person has seen the preview and confirmed.
     *
     * The confirmation names the numbers the person saw. If the calendar
     * moved since (a booking came in), the numbers no longer match and the
     * activation is refused with the new ones, rather than changing prices
     * somebody did not agree to.
     *
     * Running it again while already Automatic is "apply now": the same
     * preview and confirm, then a recompute.
     *
     * @return array{nights: int, total_change: int, run_id: ?string}
     */
    public function activate(Property $property, User $by, int $expectedNights, int $expectedTotal): array
    {
        $settings = PropertyPricing::for($property);
        $preview = $this->preview($property, $settings);

        if ($preview['nights'] !== $expectedNights || $preview['total_change']['amount'] !== $expectedTotal) {
            throw ValidationException::withMessages([
                'confirm' => sprintf(
                    'The calendar changed since the preview: it is now %d night(s), %s %s in total. Check the new numbers and confirm again.',
                    $preview['nights'],
                    $preview['total_change']['formatted'],
                    $preview['currency'],
                ),
            ])->status(409);
        }

        DB::transaction(function () use ($property, $settings, $by): void {
            $settings->currency ??= $property->currency;

            if (! $settings->isAutomatic()) {
                $settings->forceFill([
                    'mode' => PropertyPricing::MODE_AUTOMATIC,
                    'activated_at' => CarbonImmutable::now(),
                    'activated_by_id' => $by->getKey(),
                ]);
            }

            // It has just run, so tonight's midnight is the next one due.
            $settings->forceFill([
                'last_midnight_run_on' => $this->localToday($property)->toDateString(),
                'updated_by_id' => $by->getKey(),
            ])->save();
        });

        return $this->apply($property, self::TRIGGER_ACTIVATION, $by);
    }

    /**
     * Recompute the property and write what changed. Automatic only.
     *
     * Idempotent: it compares what the strategies want with what is stored
     * and writes the difference, so running it twice in a row changes nothing
     * the second time. The settings row is locked for the run, so the
     * midnight run and a booking arriving at the same moment take turns
     * instead of logging the same change twice.
     *
     * @return array{nights: int, total_change: int, run_id: ?string}
     */
    public function apply(Property $property, string $trigger, ?User $by = null): array
    {
        $today = $this->localToday($property);
        $changedDates = [];

        $result = DB::transaction(function () use ($property, $trigger, $by, $today, &$changedDates): array {
            $settings = PropertyPricing::query()
                ->where('property_id', $property->getKey())
                ->lockForUpdate()
                ->first();

            // The one guard everything else relies on. Off and Suggest only
            // never write, whoever asks.
            if ($settings === null || ! $settings->isAutomatic()) {
                return ['nights' => 0, 'total_change' => 0, 'run_id' => null];
            }

            $runId = (string) Str::ulid();
            $nights = 0;
            $total = 0;

            // Nights that have passed say nothing any more.
            AutomaticNightRate::query()
                ->where('property_id', $property->getKey())
                ->where('night', '<', $today->toDateString())
                ->delete();

            $listings = $this->listings($property);

            // A listing that left the property's currency (or was archived)
            // keeps nothing automation set.
            $stray = AutomaticNightRate::query()
                ->where('property_id', $property->getKey())
                ->whereNotIn('listing_id', $listings->modelKeys())
                ->get();

            foreach ($stray as $row) {
                $row->delete();
                $changedDates[$row->listing_id][] = $row->night->toDateString();
            }

            foreach ($listings as $listing) {
                $plan = $this->plan($property, $settings, $listing, $today, StrategyCatalogue::HORIZON_DAYS);

                foreach ($plan['nights'] as $night) {
                    $target = $night->targetBasisPoints();

                    if ($night->held || $target === $night->currentBasisPoints) {
                        continue;
                    }

                    $this->store($property, $listing, $night, $target, $runId);

                    if (! $night->changes()) {
                        continue;
                    }

                    AutomaticPricingChange::query()->create([
                        'property_id' => $property->getKey(),
                        'listing_id' => $listing->getKey(),
                        'night' => $night->date,
                        'kind' => AutomaticPricingChange::KIND_AUTOMATIC,
                        'trigger' => $trigger,
                        'currency' => $listing->currency,
                        'old_rate' => $night->current->minorUnits,
                        'new_rate' => $night->proposed->minorUnits,
                        'old_basis_points' => $night->currentBasisPoints,
                        'new_basis_points' => $target,
                        'reason' => Str::limit($this->reasonFor($night, $target), 250),
                        'strategies' => array_map(fn (StrategyAdjustment $a): array => $a->toArray(), $target === 0 ? [] : $night->adjustments),
                        'run_id' => $runId,
                        'user_id' => $by?->getKey(),
                    ]);

                    $changedDates[$listing->getKey()][] = $night->date;
                    $nights++;
                    $total += $night->proposed->minorUnits - $night->current->minorUnits;
                }
            }

            $settings->forceFill(['last_run_at' => CarbonImmutable::now()])->save();

            return ['nights' => $nights, 'total_change' => $total, 'run_id' => $runId];
        });

        $this->markDirty($changedDates);

        return $result;
    }

    /**
     * Leave Automatic: every night goes back to its price without
     * automation, each one that moves is logged and sent to the channels, and
     * nothing automation stored is left to price anything.
     */
    public function deactivate(Property $property, PropertyPricing $settings, string $mode, User $by): int
    {
        $today = $this->localToday($property);
        $changedDates = [];

        $count = DB::transaction(function () use ($property, $settings, $mode, $by, $today, &$changedDates): int {
            $locked = PropertyPricing::query()->whereKey($settings->getKey())->lockForUpdate()->firstOrFail();
            $wasAutomatic = $locked->isAutomatic();
            $count = 0;

            if ($wasAutomatic) {
                foreach ($this->listings($property) as $listing) {
                    $plan = $this->plan($property, $locked, $listing, $today, StrategyCatalogue::HORIZON_DAYS, withStrategies: false);

                    foreach ($plan['nights'] as $night) {
                        if ($night->currentBasisPoints === 0) {
                            continue;
                        }

                        $restored = self::price($night->base, 0, $night->floor, $night->override);

                        if ($restored->equals($night->current)) {
                            continue;
                        }

                        AutomaticPricingChange::query()->create([
                            'property_id' => $property->getKey(),
                            'listing_id' => $listing->getKey(),
                            'night' => $night->date,
                            'kind' => AutomaticPricingChange::KIND_SWITCHED_OFF,
                            'trigger' => self::TRIGGER_SWITCHED_OFF,
                            'currency' => $listing->currency,
                            'old_rate' => $night->current->minorUnits,
                            'new_rate' => $restored->minorUnits,
                            'old_basis_points' => $night->currentBasisPoints,
                            'new_basis_points' => 0,
                            'reason' => 'Automatic pricing was turned off',
                            'user_id' => $by->getKey(),
                        ]);

                        $changedDates[$listing->getKey()][] = $night->date;
                        $count++;
                    }
                }
            }

            AutomaticNightRate::query()->where('property_id', $property->getKey())->delete();

            $locked->forceFill(['mode' => $mode, 'updated_by_id' => $by->getKey()])->save();
            $settings->setRawAttributes($locked->getAttributes(), true);

            return $count;
        });

        $this->markDirty($changedDates);

        return $count;
    }

    /**
     * Put one automatic change back.
     *
     * Restores the night to the adjustment it had before the change, holds
     * it so the next recompute leaves it alone, logs the revert as a change
     * of its own, and marks the night for the channels.
     *
     * Only the latest automatic change on a night can be reverted, and only
     * while the property is Automatic and the night is still ahead: once
     * Automatic is off, nothing automation set is in use any more.
     */
    public function revert(AutomaticPricingChange $change, User $by): AutomaticPricingChange
    {
        $change->loadMissing('listing.property');
        $property = $change->listing?->property;

        if ($property === null || $change->listing === null) {
            throw ValidationException::withMessages(['change' => 'That listing no longer exists.']);
        }

        $listing = $change->listing;
        $listing->setRelation('property', $property);

        $refusal = $this->revertRefusal($change, $property);

        if ($refusal !== null) {
            throw ValidationException::withMessages(['change' => $refusal]);
        }

        $changed = false;

        $revert = DB::transaction(function () use ($change, $by, $property, $listing, &$changed): AutomaticPricingChange {
            $settings = PropertyPricing::query()->where('property_id', $property->getKey())->lockForUpdate()->firstOrFail();
            $night = CarbonImmutable::parse($change->night->toDateString());

            $plan = $this->plan($property, $settings, $listing, $night, 1, withStrategies: false)['nights'][0];
            $restoredPoints = (int) $change->old_basis_points;
            $restored = self::price($plan->base, $restoredPoints, $plan->floor, $plan->override);

            AutomaticNightRate::query()->updateOrCreate(
                ['listing_id' => $listing->getKey(), 'night' => $night->toDateString()],
                [
                    'property_id' => $property->getKey(),
                    'adjustment_basis_points' => $restoredPoints,
                    'strategies' => [['key' => 'revert', 'label' => 'Reverted by a person', 'basis_points' => $restoredPoints]],
                    'is_held' => true,
                    'run_id' => null,
                ],
            );

            $change->forceFill(['reverted_at' => CarbonImmutable::now(), 'reverted_by_id' => $by->getKey()])->save();
            $changed = ! $restored->equals($plan->current);

            return AutomaticPricingChange::query()->create([
                'property_id' => $property->getKey(),
                'listing_id' => $listing->getKey(),
                'night' => $night->toDateString(),
                'kind' => AutomaticPricingChange::KIND_REVERT,
                'trigger' => self::TRIGGER_REVERT,
                'currency' => $listing->currency,
                'old_rate' => $plan->current->minorUnits,
                'new_rate' => $restored->minorUnits,
                'old_basis_points' => $plan->currentBasisPoints,
                'new_basis_points' => $restoredPoints,
                'reason' => 'Reverted by a person; automation leaves this night alone',
                'user_id' => $by->getKey(),
                'reverts_change_id' => $change->getKey(),
            ]);
        });

        if ($changed) {
            $this->markDirty([$listing->getKey() => [$change->night->toDateString()]]);
        }

        return $revert;
    }

    /**
     * Why a change cannot be reverted, or null when it can.
     */
    public function revertRefusal(AutomaticPricingChange $change, Property $property): ?string
    {
        if ($change->kind !== AutomaticPricingChange::KIND_AUTOMATIC) {
            return 'Only a change automatic pricing made can be reverted.';
        }

        if ($change->reverted_at !== null) {
            return 'That change has already been reverted.';
        }

        if ($change->night->toDateString() < $this->localToday($property)->toDateString()) {
            return 'That night has passed.';
        }

        if (! PropertyPricing::for($property)->isAutomatic()) {
            return 'Automatic pricing is off for this property, so nothing it set is in use.';
        }

        $later = AutomaticPricingChange::query()
            ->where('listing_id', $change->listing_id)
            ->where('night', $change->night->toDateString())
            ->where('id', '>', $change->getKey())
            ->exists();

        return $later ? 'A later change on this night replaced it. Revert the latest one.' : null;
    }

    /**
     * Send the nights a new floor moves.
     *
     * The floor applies in every mode, so changing it changes prices whether
     * or not automation is on: a person's decision, made on the Pricing page.
     * Only the nights whose price actually moves are marked, so a channel
     * sent only changes (Channex) is not sent 180 unchanged nights.
     */
    public function markFloorChange(Property $property, PropertyPricing $before, PropertyPricing $after): int
    {
        $today = $this->localToday($property);
        $changedDates = [];

        foreach ($this->listings($property) as $listing) {
            $plan = $this->plan($property, $after, $listing, $today, StrategyCatalogue::HORIZON_DAYS, withStrategies: false);
            $oldFloor = $before->floorIn($listing->currency);

            foreach ($plan['nights'] as $night) {
                $old = self::price($night->base, $night->currentBasisPoints, $oldFloor, $night->override);

                if (! $old->equals($night->current)) {
                    $changedDates[$listing->getKey()][] = $night->date;
                }
            }
        }

        $this->markDirty($changedDates);

        return array_sum(array_map('count', $changedDates));
    }

    /**
     * A night's price the way the pricing engine works it out: the rule
     * price, the automatic adjustment, the floor, then a manual price.
     */
    public static function price(Money $base, int $basisPoints, ?Money $floor, ?Money $override): Money
    {
        $rate = AutomaticNightRate::applyTo($base, $basisPoints);

        if ($floor !== null && $rate->lessThan($floor)) {
            $rate = $floor;
        }

        if ($override !== null) {
            $rate = $override;
        }

        return $rate->isNegative() ? Money::zero($rate->currency) : $rate;
    }

    /**
     * The strategies' proposals combined into one adjustment.
     *
     * Market strategies multiply; of the fill strategies only the deepest
     * discount counts (see {@see PricingStrategy}).
     *
     * @param  list<StrategyAdjustment>  $adjustments
     */
    public static function combine(array $adjustments): int
    {
        $factor = 1.0;
        $fill = 0;

        foreach ($adjustments as $adjustment) {
            if (in_array($adjustment->key, self::fillKeys(), true)) {
                $fill = min($fill, $adjustment->basisPoints);

                continue;
            }

            $factor *= 1 + $adjustment->basisPoints / 10000;
        }

        $factor *= 1 + $fill / 10000;

        return (int) round(($factor - 1) * 10000);
    }

    /**
     * Run every ticked strategy over a listing's nights.
     *
     * @return array{0: array<string, list<StrategyAdjustment>>, 1: list<string>}
     */
    private function propose(StrategyInput $input, PropertyPricing $settings): array
    {
        $config = $settings->strategyConfig();
        $byNight = [];
        $notes = [];
        $fill = [];

        foreach (StrategyCatalogue::ORDER as $key) {
            if (! ($config[$key]['enabled'] ?? false)) {
                continue;
            }

            /** @var PricingStrategy $strategy */
            $strategy = $this->container->make(StrategyCatalogue::classes()[$key]);
            $result = $strategy->adjust($input, $config[$key]);
            $notes = array_merge($notes, $result->notes);

            foreach ($result->adjustments as $date => $adjustment) {
                if ($adjustment->basisPoints === 0) {
                    continue;
                }

                // Fill strategies do not stack: the deepest discount stands.
                if ($strategy->group() === PricingStrategy::GROUP_FILL) {
                    if (isset($fill[$date]) && $fill[$date]->basisPoints <= $adjustment->basisPoints) {
                        continue;
                    }

                    $fill[$date] = $adjustment;

                    continue;
                }

                $byNight[$date][] = $adjustment;
            }
        }

        foreach ($fill as $date => $adjustment) {
            $byNight[$date][] = $adjustment;
        }

        return [$byNight, $notes];
    }

    /**
     * @return list<string>
     */
    private static function fillKeys(): array
    {
        return array_values(array_filter(
            StrategyCatalogue::ORDER,
            fn (string $key): bool => in_array($key, ['gap_fill', 'last_minute_decay'], true),
        ));
    }

    private function store(Property $property, Listing $listing, PlannedNight $night, int $target, string $runId): void
    {
        if ($target === 0) {
            AutomaticNightRate::query()
                ->where('listing_id', $listing->getKey())
                ->where('night', $night->date)
                ->delete();

            return;
        }

        AutomaticNightRate::query()->updateOrCreate(
            ['listing_id' => $listing->getKey(), 'night' => $night->date],
            [
                'property_id' => $property->getKey(),
                'adjustment_basis_points' => $target,
                'strategies' => array_map(fn (StrategyAdjustment $a): array => $a->toArray(), $night->adjustments),
                'is_held' => false,
                'run_id' => $runId,
            ],
        );
    }

    private function reasonFor(PlannedNight $night, int $target): string
    {
        if ($target !== 0) {
            return $night->reason();
        }

        return match (true) {
            $night->override !== null => 'A manual price is set on this night',
            ! $night->available => 'Booked or closed: back to the price without automation',
            default => 'No strategy applies any more: back to the price without automation',
        };
    }

    /**
     * Mark the channels for the nights that moved, a run of consecutive
     * nights at a time, as a price change. The push itself is the existing
     * one, a few seconds later.
     *
     * @param  array<string, list<string>>  $datesByListing
     */
    private function markDirty(array $datesByListing): void
    {
        foreach ($datesByListing as $listingId => $dates) {
            $dates = array_values(array_unique($dates));
            sort($dates);

            $runStart = null;
            $previous = null;

            foreach ($dates as $date) {
                if ($previous !== null && CarbonImmutable::parse($previous)->addDay()->toDateString() === $date) {
                    $previous = $date;

                    continue;
                }

                if ($runStart !== null) {
                    $this->markRun((string) $listingId, $runStart, (string) $previous);
                }

                $runStart = $date;
                $previous = $date;
            }

            if ($runStart !== null) {
                $this->markRun((string) $listingId, $runStart, (string) $previous);
            }
        }
    }

    private function markRun(string $listingId, string $from, string $to): void
    {
        // Marked as the price column, so a channel sent only what changed is
        // sent the rate for these nights and nothing else.
        $this->channels->markListingDirty($listingId, 'rates', $from, $to, ['rate_override']);
    }
}
