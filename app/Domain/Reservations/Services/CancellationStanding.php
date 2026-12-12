<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Services;

use App\Domain\Channels\Services\HostexPropertySynchronizer;
use App\Domain\Properties\Models\CancellationPolicy;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationCharge;
use App\Domain\Reservations\Support\AirbnbCancellationPolicies;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Where a booking stands against its cancellation policy right now: which
 * policy, whether a free or partial refund still applies, what the guest
 * would get back if they cancelled now, under which tier, and when that
 * next changes.
 *
 * Read on the property's clock, against its local check-in. Which policy:
 *
 *  - A booking taken here (direct, or the booking website): the Habitat
 *    policy attached to it, evaluated by {@see CancellationPolicy::quote()}
 *    exactly as a cancellation would be, by the property's local date.
 *  - A booking from a channel: the policy the channel sent with it, or, for
 *    an Airbnb listing connected through Hostex, the listing's current
 *    Airbnb policy. Airbnb's named policies are worked out from its
 *    published standard rules ({@see AirbnbCancellationPolicies}) and always
 *    labelled an estimate: Airbnb decides the refund. A Habitat policy
 *    attached to a channel booking is not the one the guest agreed to, so it
 *    is never shown as theirs.
 *  - Nothing known: it says the channel did not provide one. Nothing is
 *    invented.
 */
final class CancellationStanding
{
    public const NOT_PROVIDED = 'Cancellation policy not provided by the channel';

    public const ESTIMATE = 'Estimate — Airbnb decides the actual refund';

    private const HABITAT_CHANNELS = ['direct', 'website'];

    /**
     * @return array<string, mixed>
     */
    public function evaluate(Reservation $reservation, ?CarbonImmutable $at = null): array
    {
        $reservation->loadMissing(['property', 'listing']);
        $zone = $this->zone($reservation);
        $now = ($at ?? CarbonImmutable::now())->setTimezone($zone);
        $checkInAt = $this->checkInAt($reservation, $zone);
        $checkOutAt = $this->checkOutAt($reservation, $zone);

        $base = [
            'evaluated_at' => $now->toIso8601String(),
            'timezone' => $zone,
            'check_in_at' => $checkInAt->toIso8601String(),
            'long_term' => (int) $reservation->nights >= AirbnbCancellationPolicies::LONG_TERM_NIGHTS,
        ];

        $status = $reservation->status;

        if ($status->isCancelled()) {
            return $base + $this->notApplicable('This booking is cancelled, so no cancellation policy applies any more.');
        }

        if ($status->isEnquiry()) {
            return $base + $this->notApplicable('No booking yet. A cancellation policy applies once the guest books.');
        }

        if ($status === ReservationStatus::CheckedOut || $now->greaterThanOrEqualTo($checkOutAt)) {
            return $base + $this->notApplicable('The stay is over, so there is nothing left to cancel.');
        }

        if (in_array($reservation->bookingChannel(), self::HABITAT_CHANNELS, true)) {
            $policy = $this->habitatPolicy($reservation);

            return $base + ($policy === null
                ? $this->unknown('No cancellation policy is attached to this booking.', null)
                : $this->habitat($reservation, $policy, $now, $zone));
        }

        [$name, $source, $sourceLabel] = $this->channelPolicyName($reservation);

        if ($name === null) {
            return $base + $this->unknown(self::NOT_PROVIDED, null);
        }

        $airbnb = $reservation->bookingChannel() === 'airbnb';
        $key = $airbnb ? AirbnbCancellationPolicies::key($name) : null;
        $longTermNote = null;

        if ($airbnb && $base['long_term'] && ($key === null || ! AirbnbCancellationPolicies::isLongTerm($key))) {
            // Airbnb applies a long-term policy to a stay of 28 nights or
            // more, whatever the listing's short-stay one is.
            $longTerm = $this->longTermName($reservation);
            $key = AirbnbCancellationPolicies::key($longTerm) ?? 'long_term';
            $key = AirbnbCancellationPolicies::isLongTerm($key) ? $key : 'long_term';
            $longTermNote = sprintf('Stays of %d nights or more follow Airbnb’s long-term policy.', AirbnbCancellationPolicies::LONG_TERM_NIGHTS);
        }

        if ($key === null) {
            return $base + $this->unknown(
                $airbnb
                    ? 'Habitat knows this policy only by name, so it cannot work out the refund. Airbnb decides the actual refund.'
                    : 'Habitat knows this policy only by name, so it cannot work out the refund. The channel decides the actual refund.',
                ['name' => AirbnbCancellationPolicies::displayName($name), 'key' => null, 'source' => $source, 'source_label' => $sourceLabel],
            );
        }

        return $base + $this->airbnb($reservation, $key, $now, $checkInAt, $checkOutAt, $zone, [
            'source' => $source,
            'source_label' => $sourceLabel,
            'note' => $longTermNote,
        ]);
    }

    // ------------------------------------------------------------------
    // A Habitat policy
    // ------------------------------------------------------------------

    /**
     * The policy a cancellation here would apply: the booking's policy, else
     * the copy kept when it was booked ({@see ReservationService}).
     */
    private function habitatPolicy(Reservation $reservation): ?CancellationPolicy
    {
        $policy = $reservation->cancellation_policy_id === null ? null : $reservation->cancellationPolicy;

        if ($policy !== null) {
            return $policy;
        }

        $snapshot = $reservation->cancellation_policy_snapshot;

        if (! is_array($snapshot) || $snapshot === []) {
            return null;
        }

        $policy = new CancellationPolicy;
        $policy->forceFill(array_intersect_key($snapshot, array_flip([
            'name', 'free_cancellation_days', 'tiers', 'refund_cleaning_fee', 'refund_taxes',
        ])));

        return $policy;
    }

    /**
     * @return array<string, mixed>
     */
    private function habitat(Reservation $reservation, CancellationPolicy $policy, CarbonImmutable $now, string $zone): array
    {
        $currency = $this->currency($reservation);
        $code = $currency ?? 'XXX';
        $accommodation = Money::of((int) $reservation->accommodation_total, $code);
        $fees = Money::of($this->refundableFees($reservation), $code);
        $taxes = Money::of((int) $reservation->taxes_total, $code);
        $charged = $accommodation->add($fees)->add($taxes);
        // The arrival day in the property's own zone, so "days before" is
        // counted between two local midnights and never off by one west of
        // Greenwich.
        $arrival = CarbonImmutable::parse($reservation->check_in_date->toDateString(), $zone);

        $quote = fn (CarbonImmutable $moment): array => $policy->quote($moment, $arrival, $accommodation, $fees, $taxes);
        $current = $quote($now);
        $refund = $current['refund'];

        $nextChange = null;
        $thresholds = array_values(array_unique(array_filter(array_merge(
            [(int) $policy->free_cancellation_days],
            array_map(fn (array $tier): int => (int) ($tier['days_before'] ?? 0), $policy->tiers ?? []),
        ), fn (int $days): bool => $days > 0)));
        rsort($thresholds);

        foreach ($thresholds as $days) {
            // The first moment fewer than `$days` whole days remain.
            $moment = $arrival->subDays($days - 1)->startOfDay();

            if ($moment->lessThanOrEqualTo($now)) {
                continue;
            }

            $then = $quote($moment);

            if ($then['refund']->minorUnits !== $refund->minorUnits) {
                $nextChange = $this->change($moment, $then['refund'], $charged, (float) $then['refund_percent'], $currency !== null);
                break;
            }
        }

        $paid = $currency === null ? Money::zero($code) : $reservation->netPaid();
        $tier = $current['tier'];
        $tierPercent = (float) $current['refund_percent'];

        return [
            'status' => 'known',
            'policy' => [
                'name' => $policy->name,
                'key' => $policy->slug,
                'source' => 'booking',
                'source_label' => 'Habitat policy on this booking',
                'summary' => $policy->description,
            ],
            'estimate' => false,
            'estimate_note' => null,
            'message' => null,
            'stage' => $this->stage($tierPercent, $refund, $charged),
            // A refund of the nights still applies; fees a policy always
            // returns are not a window.
            'applies_now' => $tierPercent > 0,
            'refund' => $currency === null ? null : $refund->jsonSerialize(),
            'refund_percent' => $this->share($refund, $charged),
            'base' => $currency === null ? null : $charged->jsonSerialize(),
            'tier' => [
                'label' => match (true) {
                    ($tier['free_window'] ?? false) === true => sprintf('Free cancellation up to %d day(s) before arrival', (int) $policy->free_cancellation_days),
                    $tier === null => 'No refund: past every refund threshold',
                    default => sprintf('%s%% of the nights from %d day(s) before arrival', $this->percentText($tierPercent), (int) ($tier['days_before'] ?? 0)),
                },
                'refund_percent' => $tierPercent,
                'days_before' => $tier === null ? null : (int) ($tier['days_before'] ?? 0),
            ],
            'next_change' => $nextChange,
            'paid' => $currency === null ? null : $paid->jsonSerialize(),
            'paid_note' => $currency !== null && $paid->lessThan($refund)
                ? sprintf('Only %s %s has been paid so far, and a refund cannot be more than was paid.', $paid->toDecimal(), $currency)
                : null,
            'explanation' => $current['explanation'],
            'days_before_arrival' => (int) $current['days_before_arrival'],
        ];
    }

    // ------------------------------------------------------------------
    // An Airbnb policy known by name
    // ------------------------------------------------------------------

    /**
     * @param  array{source: string, source_label: string, note: ?string}  $origin
     * @return array<string, mixed>
     */
    private function airbnb(Reservation $reservation, string $key, CarbonImmutable $now, CarbonImmutable $checkInAt, CarbonImmutable $checkOutAt, string $zone, array $origin): array
    {
        $rules = AirbnbCancellationPolicies::RULES[$key];
        $currency = $this->currency($reservation);
        $code = $currency ?? 'XXX';
        $nights = $this->nightRates($reservation);
        $fees = $this->refundableFees($reservation);
        $total = array_sum($nights) + $fees;
        $bookedAt = $reservation->booked_at?->setTimezone($zone);
        $checkInTime = $checkInAt->format('H:i:s');

        $at = fn (CarbonImmutable $moment): array => $this->airbnbRefundAt($rules, $moment, $checkInAt, $checkInTime, $bookedAt, $nights, $fees);
        $current = $at($now);

        $candidates = [$checkInAt];
        foreach (['full_hours', 'partial_hours'] as $deadline) {
            if (isset($rules[$deadline])) {
                $candidates[] = $checkInAt->subHours((int) $rules[$deadline]);
            }
        }
        if (isset($rules['grace']) && $bookedAt !== null) {
            $candidates[] = $bookedAt->addHours(48);
        }
        if ($now->greaterThanOrEqualTo($checkInAt)) {
            // During the stay the refund shrinks as each night starts.
            $next = CarbonImmutable::parse($now->toDateString().' '.$checkInTime, $zone);
            $candidates[] = $next->greaterThan($now) ? $next : $next->addDay();
        }

        usort($candidates, fn (CarbonImmutable $a, CarbonImmutable $b): int => $a <=> $b);

        $nextChange = null;
        foreach ($candidates as $candidate) {
            if ($candidate->lessThanOrEqualTo($now) || $candidate->greaterThanOrEqualTo($checkOutAt)) {
                continue;
            }

            $then = $at($candidate->addSecond());

            if ($then['refund'] !== $current['refund']) {
                $nextChange = $this->change($candidate, Money::of($then['refund'], $code), Money::of($total, $code), $then['percent'], $currency !== null);
                break;
            }
        }

        $refund = Money::of($current['refund'], $code);
        $base = Money::of($total, $code);

        return [
            'status' => 'known',
            'policy' => [
                'name' => $rules['name'],
                'key' => $key,
                'source' => $origin['source'],
                'source_label' => $origin['source_label'],
                'summary' => $rules['summary'],
            ],
            'estimate' => true,
            'estimate_note' => self::ESTIMATE,
            'message' => $origin['note'],
            'stage' => $this->stage($current['nights_refunded'] > 0 ? $current['percent'] : 0.0, $refund, $base),
            'applies_now' => $current['nights_refunded'] > 0,
            'refund' => $currency === null ? null : $refund->jsonSerialize(),
            'refund_percent' => $this->share($refund, $base),
            'base' => $currency === null ? null : $base->jsonSerialize(),
            'tier' => [
                'label' => $current['label'],
                'refund_percent' => $current['percent'],
                'days_before' => null,
            ],
            'next_change' => $nextChange,
            'paid' => null,
            'paid_note' => null,
            'explanation' => $current['label'].'. '.$rules['summary'],
            'days_before_arrival' => (int) floor($now->startOfDay()->diffInDays($checkInAt->startOfDay(), false)),
        ];
    }

    /**
     * What Airbnb's rules refund at one moment, in minor units.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, int>  $nights  night date => rate
     * @return array{refund: int, nights_refunded: int, percent: float, label: string}
     */
    private function airbnbRefundAt(array $rules, CarbonImmutable $moment, CarbonImmutable $checkInAt, string $checkInTime, ?CarbonImmutable $bookedAt, array $nights, int $fees): array
    {
        $dates = array_keys($nights);

        $result = function (array $refunded, float $percent, string $label, bool $withFees) use ($nights, $fees): array {
            $amount = 0;
            foreach ($refunded as $date) {
                $amount += (int) round($nights[$date] * $percent / 100);
            }

            return [
                'refund' => $amount + ($withFees ? $fees : 0),
                'nights_refunded' => $percent > 0 ? count($refunded) : 0,
                'percent' => $percent,
                'label' => $label,
            ];
        };

        if ($moment->lessThan($checkInAt)) {
            $grace = $rules['grace'] ?? null;

            if ($grace !== null && $bookedAt !== null
                && $moment->lessThanOrEqualTo($bookedAt->addHours(48))
                && $moment->lessThanOrEqualTo($checkInAt->subDays((int) $grace['grace_days']))) {
                return $result($dates, 100.0, 'Full refund: cancelled within 48 hours of booking', true);
            }

            if (isset($rules['full_hours']) && $moment->lessThanOrEqualTo($checkInAt->subHours((int) $rules['full_hours']))) {
                return $result($dates, 100.0, sprintf('Full refund up to %s before check-in', $this->hoursText((int) $rules['full_hours'])), true);
            }

            if (isset($rules['partial_hours']) && $moment->lessThanOrEqualTo($checkInAt->subHours((int) $rules['partial_hours']))) {
                $percent = (float) $rules['partial_percent'];

                return $result($dates, $percent, sprintf('%s%% of the nights up to %s before check-in', $this->percentText($percent), $this->hoursText((int) $rules['partial_hours'])), true);
            }

            if (isset($rules['first_nights_kept'])) {
                $kept = (int) $rules['first_nights_kept'];

                return $result(array_slice($dates, $kept), 100.0, sprintf('The first %d nights are not refunded', $kept), true);
            }

            if (isset($rules['late'])) {
                $kept = (int) $rules['late']['nonrefundable_nights'];
                $percent = (float) $rules['late']['percent'];

                return $result(
                    array_slice($dates, $kept),
                    $percent,
                    $percent >= 100
                        ? sprintf('The first %s not refunded; the other nights are', $kept === 1 ? 'night is' : $kept.' nights are')
                        : sprintf('The first %s not refunded; %s%% of the other nights are', $kept === 1 ? 'night is' : $kept.' nights are', $this->percentText($percent)),
                    true,
                );
            }

            return $result([], 0.0, 'No refund of the nights; fees are refunded', true);
        }

        // The stay has started: the night under way is not refundable, nor
        // are the ones the policy keeps after it.
        $today = $moment->toDateString();
        $firstUnstarted = $moment->format('H:i:s') >= $checkInTime
            ? $moment->addDay()->toDateString()
            : $today;

        if (isset($rules['after_check_in'])) {
            $from = CarbonImmutable::parse($firstUnstarted)->addDays((int) $rules['after_check_in']['additional_nights'])->toDateString();
            $percent = (float) $rules['after_check_in']['percent'];
            $left = array_values(array_filter($dates, fn (string $date): bool => $date >= $from));

            return $result($left, $percent, $left === []
                ? 'No refund: no nights are left to refund'
                : sprintf('%s%% of the nights from %s', $this->percentText($percent), $from), false);
        }

        if (isset($rules['first_nights_kept'])) {
            $from = CarbonImmutable::parse($firstUnstarted)->addDays((int) $rules['first_nights_kept'])->toDateString();
            $left = array_values(array_filter($dates, fn (string $date): bool => $date >= $from));

            return $result($left, 100.0, $left === []
                ? 'No refund: the next 30 nights are kept and none are left after them'
                : sprintf('The nights from %s are refunded', $from), false);
        }

        return $result([], 0.0, 'No refund after check-in', false);
    }

    // ------------------------------------------------------------------
    // Which policy the channel sent
    // ------------------------------------------------------------------

    /**
     * The name of the policy a channel gave for this booking, where it came
     * from, and how to say that.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    private function channelPolicyName(Reservation $reservation): array
    {
        $channelName = match ($reservation->bookingChannel()) {
            'airbnb' => 'Airbnb',
            'booking.com' => 'Booking.com',
            'vrbo' => 'Vrbo',
            'expedia' => 'Expedia',
            default => 'the channel',
        };

        $sent = $reservation->source_metadata['cancellation_policy'] ?? null;
        $sentName = is_array($sent) ? ($sent['name'] ?? null) : $sent;

        if (is_string($sentName) && trim($sentName) !== '') {
            return [trim($sentName), 'channel', sprintf('Sent by %s with this booking', $channelName)];
        }

        if ($reservation->bookingChannel() !== 'airbnb') {
            return [null, null, null];
        }

        $rules = $this->hostexRules($reservation);
        $current = $rules['cancellation_policy'] ?? null;

        if (is_string($current) && trim($current) !== '') {
            return [trim($current), 'listing', 'The Airbnb listing’s current policy, as Hostex reports it; the booking may have been made under an earlier one'];
        }

        return [null, null, null];
    }

    private function longTermName(Reservation $reservation): ?string
    {
        $sent = $reservation->source_metadata['cancellation_policy'] ?? null;
        $sentLongTerm = is_array($sent) ? ($sent['long_term_name'] ?? null) : null;

        if (is_string($sentLongTerm) && $sentLongTerm !== '') {
            return $sentLongTerm;
        }

        $name = $this->hostexRules($reservation)['long_term_cancellation_policy'] ?? null;

        return is_string($name) ? $name : null;
    }

    /**
     * The Airbnb listing's booking rules Hostex last reported, kept on the
     * property ({@see HostexPropertySynchronizer}).
     *
     * @return array<string, mixed>
     */
    private function hostexRules(Reservation $reservation): array
    {
        $hostex = $reservation->property?->settings['hostex'] ?? null;

        if (! is_array($hostex) || ($hostex['channel_type'] ?? null) !== 'airbnb' || ! is_array($hostex['price_rules'] ?? null)) {
            return [];
        }

        return $hostex['price_rules'];
    }

    // ------------------------------------------------------------------
    // Pieces
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function notApplicable(string $message): array
    {
        return $this->empty('not_applicable', $message, null);
    }

    /**
     * @param  array<string, mixed>|null  $policy
     * @return array<string, mixed>
     */
    private function unknown(string $message, ?array $policy): array
    {
        return $this->empty($policy === null ? 'unknown' : 'name_only', $message, $policy === null ? null : $policy + ['summary' => null]);
    }

    /**
     * @param  array<string, mixed>|null  $policy
     * @return array<string, mixed>
     */
    private function empty(string $status, string $message, ?array $policy): array
    {
        return [
            'status' => $status,
            'policy' => $policy,
            'estimate' => $policy !== null,
            'estimate_note' => null,
            'message' => $message,
            'stage' => null,
            'applies_now' => false,
            'refund' => null,
            'refund_percent' => null,
            'base' => null,
            'tier' => null,
            'next_change' => null,
            'paid' => null,
            'paid_note' => null,
            'explanation' => null,
            'days_before_arrival' => null,
        ];
    }

    /**
     * @return array{at: string, refund: array<string, mixed>|null, refund_percent: ?float, tier_percent: ?float}
     */
    private function change(CarbonImmutable $moment, Money $refund, Money $base, ?float $tierPercent, bool $withMoney): array
    {
        return [
            'at' => $moment->toIso8601String(),
            'refund' => $withMoney ? $refund->jsonSerialize() : null,
            'refund_percent' => $this->share($refund, $base),
            'tier_percent' => $tierPercent,
        ];
    }

    /**
     * Full when everything comes back, partial when some of the nights do,
     * none when no night does (fees a policy always returns aside).
     */
    private function stage(float $nightsPercent, Money $refund, Money $base): string
    {
        return match (true) {
            $nightsPercent <= 0 => 'none',
            $refund->minorUnits >= $base->minorUnits => 'full',
            default => 'partial',
        };
    }

    private function share(Money $refund, Money $base): ?float
    {
        return $base->minorUnits > 0 ? round($refund->minorUnits / $base->minorUnits * 100, 1) : null;
    }

    /**
     * Each night's rate, from the booking's nights, else its accommodation
     * spread evenly over its nights.
     *
     * @return array<string, int> night date => minor units
     */
    private function nightRates(Reservation $reservation): array
    {
        $rows = $reservation->stayNights()->get(['id', 'reservation_id', 'stay_date', 'rate_amount']);

        if ($rows->isNotEmpty()) {
            $rates = [];
            foreach ($rows as $night) {
                $rates[$night->stay_date->toDateString()] = ($rates[$night->stay_date->toDateString()] ?? 0) + (int) $night->rate_amount;
            }
            ksort($rates);

            return $rates;
        }

        $count = max(1, (int) $reservation->nights);
        $total = (int) $reservation->accommodation_total;
        $rates = [];
        $date = $reservation->check_in_date;

        for ($i = 0; $i < $count; $i++) {
            $rates[$date->addDays($i)->toDateString()] = intdiv($total, $count) + ($i < $total % $count ? 1 : 0);
        }

        return $rates;
    }

    private function refundableFees(Reservation $reservation): int
    {
        return (int) $reservation->charges()
            ->where('kind', ReservationCharge::KIND_FEE)
            ->where('is_refundable', true)
            ->sum('amount');
    }

    private function currency(Reservation $reservation): ?string
    {
        $currency = (string) $reservation->currency;

        return $currency === '' || $currency === 'XXX' ? null : $currency;
    }

    private function zone(Reservation $reservation): string
    {
        $zone = $reservation->property?->timezone;

        return is_string($zone) && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'UTC';
    }

    public function checkInAt(Reservation $reservation, ?string $zone = null): CarbonImmutable
    {
        $zone ??= $this->zone($reservation);

        return CarbonImmutable::parse($reservation->check_in_date->toDateString().' '.$this->time($reservation, 'check_in_time', '15:00'), $zone);
    }

    public function checkOutAt(Reservation $reservation, ?string $zone = null): CarbonImmutable
    {
        $zone ??= $this->zone($reservation);

        return CarbonImmutable::parse($reservation->check_out_date->toDateString().' '.$this->time($reservation, 'check_out_time', '11:00'), $zone);
    }

    /**
     * The booking's own time, else the listing's, else the property's, else
     * the usual one.
     */
    public function time(Reservation $reservation, string $field, string $fallback): string
    {
        foreach ([$reservation->getAttribute($field), $reservation->listing?->resolved($field), $reservation->property?->getAttribute($field)] as $value) {
            if ($value instanceof \DateTimeInterface) {
                return $value->format('H:i');
            }

            if (is_string($value) && preg_match('/^(\d{1,2}):(\d{2})/', $value, $match) === 1) {
                return sprintf('%02d:%s', (int) $match[1], $match[2]);
            }
        }

        return $fallback;
    }

    private function hoursText(int $hours): string
    {
        return $hours % 24 === 0 && $hours >= 48 ? ($hours / 24).' days' : $hours.' hours';
    }

    private function percentText(float $percent): string
    {
        return rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.');
    }
}
