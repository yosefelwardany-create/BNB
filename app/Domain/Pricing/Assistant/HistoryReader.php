<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant;

use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Availability\Services\AvailabilityEngine;
use App\Domain\Listings\Models\Listing;
use App\Domain\Pricing\Assistant\Data\FutureNight;
use App\Domain\Pricing\Assistant\Data\PastNight;
use App\Domain\Pricing\Assistant\Data\PropertyHistory;
use App\Domain\Pricing\Assistant\Data\Stay;
use App\Domain\Pricing\Models\PricingAssistantBatch;
use App\Domain\Pricing\Models\PricingAssistantBatchChange;
use App\Domain\Pricing\Models\PricingRule;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\AutomaticPricing;
use App\Domain\Pricing\Services\PricingRuleEvaluator;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use Carbon\CarbonImmutable;

/**
 * Reads one property the way the pricing bot needs it, from Habitat's own
 * records only:
 *
 *  - the main listing automatic pricing prices (the primary one in the
 *    property's currency);
 *  - the past year's nights from the availability engine (sold, still open,
 *    blocked) and what each sold night earned (the booked nightly rates);
 *  - the bookings that count as business (confirmed, in house, checked
 *    out) with when they were made;
 *  - the nights ahead with what each costs now, worked out by automatic
 *    pricing's own planner, so the prices are exactly the Pricing page's
 *    and a guest's quote's, and the night's own manual price and minimum
 *    stay, marked when an accepted, not undone suggestion set them.
 *
 * Only nights the property was on the market count: from its activation,
 * or its first booking if that is earlier (an imported history).
 */
final class HistoryReader
{
    public function __construct(
        private readonly AutomaticPricing $pricing,
        private readonly AvailabilityEngine $availability,
        private readonly PricingRuleEvaluator $evaluator,
    ) {}

    public function read(Property $property, int $horizon = PricingAlgorithm::DEFAULT_HORIZON): PropertyHistory
    {
        $today = $this->pricing->localToday($property);
        $settings = PropertyPricing::for($property);
        $listings = $this->pricing->listings($property);
        $listing = $listings->first();
        $notes = [];

        $base = [
            'propertyId' => (string) $property->getKey(),
            'propertyName' => $property->displayName(),
            'currency' => (string) $property->currency,
            'today' => $today,
            'mode' => (string) $settings->mode,
            'floor' => $settings->floorIn((string) $property->currency)?->minorUnits,
            'strategies' => $settings->strategyConfig(),
        ];

        if (! $listing instanceof Listing) {
            return new PropertyHistory(...$base);
        }

        if ($listings->count() > 1) {
            $notes[] = sprintf(
                'This property has %d listings; the bot reads the main one, %s.',
                $listings->count(),
                $listing->name ?: 'the primary listing',
            );
        }

        $ahead = max($horizon, PricingAlgorithm::DEFAULT_HORIZON);
        $from = $this->marketSince($property, $listing, $today);
        $to = $today->addDays($ahead);

        $calendar = $this->availability->calendar($listing, $from, $to);
        $planned = collect($this->pricing->plan($property, $settings, $listing, $today, $ahead, withStrategies: false)['nights'])
            ->keyBy('date');

        $reservationIds = [];
        foreach ($calendar as $day) {
            foreach ($day->reservationIds as $id) {
                $reservationIds[$id] = true;
            }
        }

        $reservations = Reservation::query()
            ->whereKey(array_keys($reservationIds))
            ->whereIn('status', ReservationStatus::revenueValues())
            ->get(['id', 'check_in_date', 'check_out_date', 'booked_at', 'currency']);

        [$revenue, $otherCurrency] = $this->revenueByNight($reservations->modelKeys(), $from, $today, (string) $listing->currency);

        if ($otherCurrency > 0) {
            $notes[] = sprintf('%s were sold in another currency and are left out of revenue figures.', Wording::nights($otherCurrency));
        }

        $zone = $property->timezone ?: 'UTC';
        $stays = $reservations->map(fn (Reservation $reservation): Stay => new Stay(
            $reservation->check_in_date->toDateString(),
            $reservation->check_out_date->toDateString(),
            $reservation->booked_at?->setTimezone($zone)->toDateString(),
        ))->sortBy('checkIn')->values()->all();

        $rows = CalendarDay::query()
            ->where('listing_id', $listing->getKey())
            ->where('calendar_date', '>=', $today->toDateString())
            ->where('calendar_date', '<', $to->toDateString())
            ->get(['calendar_date', 'rate_override', 'minimum_nights'])
            ->keyBy(fn (CalendarDay $day): string => $day->calendar_date->toDateString());

        $byBot = $this->setByAssistant($listing, $today, $to);

        $past = [];
        $future = [];
        $todayDate = $today->toDateString();

        foreach ($calendar as $day) {
            $open = $day->isAvailable ? $day->remainingUnits : 0;

            if ($day->date < $todayDate) {
                $past[] = new PastNight($day->date, $day->soldUnits, $open, $revenue[$day->date] ?? 0);

                continue;
            }

            $plan = $planned->get($day->date);
            $row = $rows->get($day->date);
            $override = $row?->rate_override === null ? null : (int) $row->rate_override;
            $minStayOverride = $row?->minimum_nights === null ? null : (int) $row->minimum_nights;
            $priceByBot = $override !== null && ($byBot['nightly_price'][$day->date] ?? null) === $override;

            $future[] = new FutureNight(
                date: $day->date,
                price: $plan?->current->minorUnits ?? 0,
                sold: $day->soldUnits,
                open: $open,
                override: $override,
                automaticBasisPoints: $plan?->currentBasisPoints ?? 0,
                minStay: max(1, (int) ($day->minimumNights ?? 1)),
                minStayOverride: $minStayOverride,
                closedToArrival: $day->closedToArrival,
                priceSetByAssistant: $priceByBot,
                minStaySetByAssistant: $minStayOverride !== null && ($byBot['min_stay'][$day->date] ?? null) === $minStayOverride,
                usualPrice: $priceByBot && $plan !== null
                    ? AutomaticPricing::price($plan->base, $plan->currentBasisPoints, $plan->floor, null)->minorUnits
                    : null,
            );
        }

        return new PropertyHistory(
            ...$base,
            rules: $this->rules($listing, $today),
            listingId: (string) $listing->getKey(),
            defaultMinStay: $listing->minimumNights(),
            past: $past,
            stays: $stays,
            future: $future,
            notes: $notes,
        );
    }

    /**
     * Active pricing rules that already do part of what the bot would
     * suggest, so that it does not do it twice. Only rules the pricing
     * engine can apply count: in force today, with an adjustment it knows
     * and conditions it can read. A rule it would skip changes no price,
     * so the bot does the job itself.
     *
     * @return list<array{kind: string, name: string, window_days: int|null}>
     */
    private function rules(Listing $listing, CarbonImmutable $today): array
    {
        $adjustments = [
            PricingRule::ADJUST_SET, PricingRule::ADJUST_INCREASE_PERCENT, PricingRule::ADJUST_DECREASE_PERCENT,
            PricingRule::ADJUST_INCREASE_FIXED, PricingRule::ADJUST_DECREASE_FIXED,
        ];

        return PricingRule::query()
            ->applicableTo($listing)
            ->whereIn('kind', [PricingRule::KIND_LAST_MINUTE, PricingRule::KIND_GAP_NIGHT, PricingRule::KIND_ORPHAN_NIGHT, PricingRule::KIND_EARLY_BOOKING])
            ->get()
            ->filter(fn (PricingRule $rule): bool => $rule->isInForce($today)
                && in_array($rule->adjustment_type, $adjustments, true)
                && (int) $rule->adjustment_value !== 0
                && $this->evaluator->validate((array) ($rule->conditions ?? [])) === [])
            ->map(fn (PricingRule $rule): array => [
                'kind' => (string) $rule->kind,
                'name' => (string) ($rule->name ?: 'unnamed'),
                'window_days' => isset($rule->conditions['lead_time_max']) ? (int) $rule->conditions['lead_time_max'] : null,
            ])
            ->values()
            ->all();
    }

    /**
     * The first night that counts: a year back at most, from when the
     * property went on the market or its first booking, whichever is first.
     */
    private function marketSince(Property $property, Listing $listing, CarbonImmutable $today): CarbonImmutable
    {
        $yearBack = $today->subDays(365);
        $zone = $property->timezone ?: 'UTC';
        $start = ($property->activated_at ?? $listing->created_at ?? $property->created_at)?->setTimezone($zone);
        $start = $start === null ? $yearBack : CarbonImmutable::parse($start->toDateString());

        $firstBooking = Reservation::query()
            ->where('property_id', $property->getKey())
            ->whereIn('status', ReservationStatus::revenueValues())
            ->where('check_out_date', '>', $yearBack->toDateString())
            ->min('check_in_date');

        if ($firstBooking !== null) {
            $start = min($start, CarbonImmutable::parse((string) $firstBooking)->startOfDay());
        }

        return $start->greaterThan($yearBack) ? min($start, $today) : $yearBack;
    }

    /**
     * What each past night earned, in the listing's currency, and how many
     * nights were sold in another one.
     *
     * @param  list<string>  $reservationIds
     * @return array{0: array<string, int>, 1: int}
     */
    private function revenueByNight(array $reservationIds, CarbonImmutable $from, CarbonImmutable $today, string $currency): array
    {
        $revenue = [];
        $other = 0;

        foreach (array_chunk($reservationIds, 1000) as $chunk) {
            ReservationNight::query()
                ->whereIn('reservation_id', $chunk)
                ->where('stay_date', '>=', $from->toDateString())
                ->where('stay_date', '<', $today->toDateString())
                ->get(['stay_date', 'rate_amount', 'currency'])
                ->each(function (ReservationNight $night) use (&$revenue, &$other, $currency): void {
                    if (strtoupper((string) $night->currency) !== strtoupper($currency)) {
                        $other++;

                        return;
                    }

                    $date = $night->stay_date->toDateString();
                    $revenue[$date] = ($revenue[$date] ?? 0) + (int) $night->rate_amount;
                });
        }

        return [$revenue, $other];
    }

    /**
     * What accepted, not undone suggestions last wrote on each night ahead.
     *
     * @return array{nightly_price: array<string, int>, min_stay: array<string, int>}
     */
    private function setByAssistant(Listing $listing, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $values = ['nightly_price' => [], 'min_stay' => []];

        PricingAssistantBatchChange::query()
            ->where('listing_id', $listing->getKey())
            ->whereIn('type', [PricingAssistantBatchChange::TYPE_NIGHTLY_PRICE, PricingAssistantBatchChange::TYPE_MIN_STAY])
            ->where('night', '>=', $from->toDateString())
            ->where('night', '<', $to->toDateString())
            ->whereHas('batch', fn ($query) => $query->where('status', PricingAssistantBatch::STATUS_APPLIED))
            ->orderBy('created_at')
            ->orderBy('position')
            ->get(['type', 'night', 'applied'])
            ->each(function (PricingAssistantBatchChange $change) use (&$values): void {
                $values[$change->type][$change->night->toDateString()] = (int) ($change->applied['value'] ?? 0);
            });

        return $values;
    }
}
