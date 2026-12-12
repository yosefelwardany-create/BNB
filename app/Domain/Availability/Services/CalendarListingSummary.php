<?php

declare(strict_types=1);

namespace App\Domain\Availability\Services;

use App\Domain\Listings\Models\Listing;
use App\Domain\Pricing\Models\PricingRule;
use App\Domain\Pricing\Models\Promotion;
use App\Domain\Properties\Models\CancellationPolicy;
use Carbon\CarbonImmutable;

/**
 * What the calendar's month view says about one listing beside its months:
 * its discounts, how long and how far ahead it may be booked, and how a
 * booking is cancelled.
 *
 * Only facts Habitat holds. Where a number is not stored it is null and the
 * screen says "not set" rather than guessing; where the facts come from the
 * channel (an Airbnb listing imported through the channel manager) they are
 * reported apart, named as the channel's, because Habitat neither set them
 * nor can promise they are current.
 *
 * Every read is bounded: one listing, the rules and promotions that could
 * apply to it (at most a page of each), and the policy it resolves to.
 */
final class CalendarListingSummary
{
    private const MAX_ROWS = 20;

    /**
     * @return array<string, mixed>
     */
    public function for(Listing $listing, ?CarbonImmutable $today = null): array
    {
        $listing->loadMissing('property');
        $today ??= CarbonImmutable::today();
        $property = $listing->property;

        return [
            'listing_id' => $listing->getKey(),
            'property_id' => $listing->property_id,
            'currency' => $listing->currency,
            'availability' => [
                // The listing's own, else the property's: what a booking is
                // checked against.
                'minimum_nights' => $this->integer($listing->resolved('minimum_nights')),
                'maximum_nights' => $this->integer($listing->resolved('maximum_nights')),
                'advance_notice_hours' => $this->integer($listing->advance_notice_hours),
                'booking_window_days' => $this->integer($listing->booking_window_days),
            ],
            'discounts' => [...$this->lengthOfStay($listing, $today), ...$this->promotions($listing, $today)],
            'cancellation' => $this->policy($listing),
            'channel' => $this->channel(is_array($property?->settings['hostex'] ?? null) ? $property->settings['hostex'] : null),
        ];
    }

    /**
     * Pricing rules that take money off a stay of so many nights or more:
     * a weekly or monthly discount, in Habitat's own terms.
     *
     * @return list<array<string, mixed>>
     */
    private function lengthOfStay(Listing $listing, CarbonImmutable $today): array
    {
        return PricingRule::query()
            ->applicableTo($listing)
            ->whereIn('adjustment_type', [PricingRule::ADJUST_DECREASE_PERCENT, PricingRule::ADJUST_DECREASE_FIXED])
            ->where(fn ($q) => $q->where('kind', PricingRule::KIND_LENGTH_OF_STAY)->orWhereNotNull('conditions->nights_min'))
            ->limit(self::MAX_ROWS)
            ->get()
            ->filter(fn (PricingRule $rule): bool => $rule->isInForce($today)
                && ($rule->stay_to === null || ! $rule->stay_to->lt($today)))
            ->map(fn (PricingRule $rule): array => [
                'source' => 'rule',
                'name' => $rule->name,
                'minimum_nights' => $this->integer($rule->conditions['nights_min'] ?? null),
                'percent' => $rule->adjustment_type === PricingRule::ADJUST_DECREASE_PERCENT
                    ? round(((int) $rule->adjustment_value) / 100, 2)
                    : null,
                // Minor units of the listing's currency, per night.
                'amount' => $rule->adjustment_type === PricingRule::ADJUST_DECREASE_FIXED
                    ? (int) $rule->adjustment_value
                    : null,
                'stay_from' => $rule->stay_from?->toDateString(),
                'stay_to' => $rule->stay_to?->toDateString(),
            ])
            ->values()
            ->all();
    }

    /**
     * Promotions taken off without a code, open for booking today, for this
     * property or for every property.
     *
     * @return list<array<string, mixed>>
     */
    private function promotions(Listing $listing, CarbonImmutable $today): array
    {
        $date = $today->toDateString();

        return Promotion::query()
            ->active()
            ->automatic()
            ->where(fn ($q) => $q->whereNull('bookable_from')->orWhere('bookable_from', '<=', $date))
            ->where(fn ($q) => $q->whereNull('bookable_to')->orWhere('bookable_to', '>=', $date))
            ->where(fn ($q) => $q->whereNull('stay_to')->orWhere('stay_to', '>=', $date))
            ->orderBy('name')
            ->limit(self::MAX_ROWS * 2)
            ->get()
            // An empty or missing property list means every property, as
            // the promotion's own eligibility check reads it.
            ->filter(fn (Promotion $promotion): bool => ($promotion->property_ids === null
                    || $promotion->property_ids === []
                    || in_array((string) $listing->property_id, array_map('strval', $promotion->property_ids), true))
                && ($promotion->maximum_uses === null || (int) $promotion->times_used < (int) $promotion->maximum_uses))
            ->take(self::MAX_ROWS)
            ->map(fn (Promotion $promotion): array => [
                'source' => 'promotion',
                'name' => $promotion->name,
                'minimum_nights' => $this->integer($promotion->minimum_nights),
                'percent' => $promotion->discount_type === Promotion::PERCENT ? round((float) $promotion->discount_value, 2) : null,
                // A fixed promotion is off the whole stay, in its own currency.
                'amount' => $promotion->discount_type === Promotion::FIXED ? (int) $promotion->discount_value : null,
                'amount_currency' => $promotion->discount_type === Promotion::FIXED ? $promotion->currency : null,
                'free_nights' => $promotion->discount_type === Promotion::FREE_NIGHTS ? (int) $promotion->discount_value : null,
                'stay_from' => $promotion->stay_from?->toDateString(),
                'stay_to' => $promotion->stay_to?->toDateString(),
            ])
            ->values()
            ->all();
    }

    /**
     * The cancellation policy a booking of this listing takes: the
     * listing's own, else the property's.
     *
     * @return array<string, mixed>|null
     */
    private function policy(Listing $listing): ?array
    {
        $id = $listing->resolved('cancellation_policy_id');

        if ($id === null) {
            return null;
        }

        $policy = CancellationPolicy::query()->whereKey($id)->first(['id', 'name', 'description', 'free_cancellation_days']);

        return $policy === null ? null : [
            'name' => $policy->name,
            'description' => $policy->description,
            'free_cancellation_days' => $this->integer($policy->free_cancellation_days),
        ];
    }

    /**
     * The rules the channel itself holds for the listing, as last imported
     * through the channel manager. Read-only here: they are changed on the
     * channel, and only what was imported is reported.
     *
     * @param  array<string, mixed>|null  $source
     * @return array<string, mixed>|null
     */
    private function channel(?array $source): ?array
    {
        $rules = is_array($source['price_rules'] ?? null) ? $source['price_rules'] : null;

        if ($rules === null || $rules === []) {
            return null;
        }

        $name = match ($source['channel_type'] ?? null) {
            'airbnb' => 'Airbnb',
            'booking_site', 'booking' => 'Booking.com',
            'vrbo' => 'Vrbo',
            default => 'The channel',
        };

        $discounts = [];
        foreach ([
            'long_term_discount' => 'length_of_stay',
            'early_bird_discount' => 'early_booking',
            'last_minute_discount' => 'last_minute',
        ] as $key => $kind) {
            foreach (is_array($rules[$key] ?? null) ? $rules[$key] : [] as $entry) {
                $discount = $this->channelDiscount($kind, $entry);

                if ($discount !== null) {
                    $discounts[] = $discount;
                }
            }
        }

        return [
            'name' => $name,
            'synced_at' => is_string($source['synced_at'] ?? null) ? $source['synced_at'] : null,
            'minimum_nights' => $this->integer($rules['minimum_stay'] ?? null),
            'maximum_nights' => $this->integer($rules['maximum_stay'] ?? null),
            'advance_notice_hours' => $this->integer($rules['advance_notice'] ?? null),
            'booking_window_days' => $this->integer($rules['availability_window'] ?? null),
            'cancellation_policy' => $this->words($rules['cancellation_policy'] ?? null),
            'long_term_cancellation_policy' => $this->words($rules['long_term_cancellation_policy'] ?? null),
            'discounts' => array_slice($discounts, 0, self::MAX_ROWS),
        ];
    }

    /**
     * One of the channel's discounts, when it reads as a threshold and a
     * percentage; anything else is left out rather than guessed at.
     *
     * @return array<string, mixed>|null
     */
    private function channelDiscount(string $kind, mixed $entry): ?array
    {
        if (! is_array($entry)) {
            return null;
        }

        $percent = $entry['discount'] ?? $entry['percent'] ?? $entry['percentage'] ?? null;
        $threshold = $kind === 'length_of_stay'
            ? ($entry['nights'] ?? $entry['min_nights'] ?? $entry['days'] ?? null)
            : ($entry['days'] ?? $entry['lead_days'] ?? null);

        if (! is_numeric($percent) || ! is_numeric($threshold) || (float) $percent <= 0) {
            return null;
        }

        return [
            'kind' => $kind,
            'percent' => round((float) $percent, 2),
            'threshold' => (int) $threshold,
        ];
    }

    private function integer(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /** "strict_long_term" as "Strict long term". */
    private function words(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return ucfirst(mb_strtolower(trim(str_replace(['_', '-'], ' ', $value))));
    }
}
