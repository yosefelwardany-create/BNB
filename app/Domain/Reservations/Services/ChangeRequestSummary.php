<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Services;

use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use Carbon\CarbonImmutable;

/**
 * What a change request comes to, worked out once, here, for every screen.
 *
 * The thread's card, the booking's list and the notification drawer all show
 * this and nothing else: the kind of change; the stay before and after (dates,
 * times, nights, guests); the total before and after with the signed
 * difference; the payout before and after where it is known; where those
 * figures came from (the channel's own, typed by a person, or estimated here
 * at the booked nightly rate, with the working); and what the guest said.
 *
 * Every amount is in the request's own currency, as money
 * (`{amount, currency, formatted}`); nothing here converts or adds amounts of
 * different currencies.
 */
final class ChangeRequestSummary
{
    /**
     * @return array<string, mixed>
     */
    public static function for(ReservationAlterationRequest $request, ?Reservation $reservation = null): array
    {
        $currency = $request->currency ?? ($reservation === null ? 'XXX' : BookedRate::currencyOf($reservation));
        $kind = self::kindOf($request);
        $money = static fn (?int $amount): ?array => $amount === null ? null : ReservationRevisions::money($amount, $currency);

        $current = self::stay(
            $request->current_check_in,
            $request->current_check_out,
            ChangeConflicts::time($request->current_check_in_time),
            ChangeConflicts::time($request->current_check_out_time),
            $request->current_guests,
        );
        $requested = self::stay(
            self::requestedCheckIn($request),
            self::requestedCheckOut($request),
            ChangeConflicts::time($request->requested_check_in_time) ?? $current['check_in_time'],
            ChangeConflicts::time($request->requested_check_out_time) ?? $current['check_out_time'],
            $request->requested_guests ?? $request->current_guests,
        );

        $totalDelta = $request->requested_total !== null && $request->current_total !== null
            ? $request->requested_total - $request->current_total
            : null;
        $payoutDelta = $request->requested_payout !== null && $request->current_payout !== null
            ? $request->requested_payout - $request->current_payout
            : null;

        $priceSource = $request->price_source
            ?? ($request->origin === ReservationAlterationRequest::ORIGIN_CHANNEX && $request->requested_total !== null ? ReservationAlterationRequest::PRICE_CHANNEL : null);
        $payoutSource = $request->metadata['payout_source'] ?? ($request->requested_payout === null ? null : $priceSource);

        return [
            'kind' => $kind,
            'kind_label' => self::kindLabel($kind),
            'origin' => $request->origin,
            'currency' => $currency,
            'timezone' => $reservation?->property?->timezone,
            'current' => $current,
            'requested' => $requested,
            'nights_change' => $current['nights'] !== null && $requested['nights'] !== null ? $requested['nights'] - $current['nights'] : null,
            'guests_change' => $current['guests'] !== null && $requested['guests'] !== null ? $requested['guests'] - $current['guests'] : null,
            'total' => [
                'current' => $money($request->current_total),
                'requested' => $money($request->requested_total),
                'delta' => $money($totalDelta),
                'direction' => self::direction($totalDelta),
                'source' => $priceSource,
                'basis' => self::priceBasis($request, $priceSource),
            ],
            'payout' => [
                'current' => $money($request->current_payout),
                'requested' => $money($request->requested_payout),
                'delta' => $money($payoutDelta),
                'direction' => self::direction($payoutDelta),
                'source' => $payoutSource,
                'basis' => self::payoutBasis($request, $payoutSource),
            ],
            'guest_note' => $request->guest_note,
        ];
    }

    /**
     * The headline, in words, for a notification's body: "Extension · +2
     * nights · adds EUR 240.00 · new payout EUR 1,180.00".
     */
    public static function line(ReservationAlterationRequest $request): string
    {
        $summary = self::for($request);
        $currency = $summary['currency'];
        $parts = [$summary['kind_label']];

        if (is_int($summary['nights_change']) && $summary['nights_change'] !== 0) {
            $parts[] = sprintf('%+d %s', $summary['nights_change'], abs($summary['nights_change']) === 1 ? 'night' : 'nights');
        }

        if (is_int($summary['guests_change']) && $summary['guests_change'] !== 0) {
            $parts[] = sprintf('%+d %s', $summary['guests_change'], abs($summary['guests_change']) === 1 ? 'guest' : 'guests');
        }

        $delta = $summary['total']['delta']['amount'] ?? null;

        if (is_int($delta) && $delta !== 0) {
            $parts[] = sprintf('%s %s %s', $delta > 0 ? 'adds' : 'takes off', $currency, BookedRate::format(abs($delta), $currency));
        }

        $payout = $summary['payout']['requested']['amount'] ?? null;
        $total = $summary['total']['requested']['amount'] ?? null;

        if (is_int($payout)) {
            $parts[] = sprintf('new payout %s %s', $currency, BookedRate::format($payout, $currency));
        } elseif (is_int($total)) {
            $parts[] = sprintf('new total %s %s', $currency, BookedRate::format($total, $currency));
        }

        return implode(' · ', $parts);
    }

    /**
     * The kind of change: as logged, or worked out from what is asked.
     */
    public static function kindOf(ReservationAlterationRequest $request): string
    {
        $stored = $request->kind;
        $dateKinds = [
            ReservationAlterationRequest::KIND_DATE_CHANGE,
            ReservationAlterationRequest::KIND_EXTENSION,
            ReservationAlterationRequest::KIND_SHORTER_STAY,
        ];

        if ($stored !== null && ! in_array($stored, $dateKinds, true) && isset(ReservationAlterationRequest::KINDS[$stored])) {
            return $stored;
        }

        $currentNights = self::nights($request->current_check_in, $request->current_check_out);
        $requestedNights = self::nights(self::requestedCheckIn($request), self::requestedCheckOut($request));
        $datesMoved = self::datesMoved($request);

        if ($datesMoved && $currentNights !== null && $requestedNights !== null) {
            return match (true) {
                $requestedNights > $currentNights => ReservationAlterationRequest::KIND_EXTENSION,
                $requestedNights < $currentNights => ReservationAlterationRequest::KIND_SHORTER_STAY,
                default => ReservationAlterationRequest::KIND_DATE_CHANGE,
            };
        }

        if ($stored !== null && isset(ReservationAlterationRequest::KINDS[$stored])) {
            return $stored;
        }

        return match (true) {
            ChangeConflicts::time($request->requested_check_in_time) !== null => ReservationAlterationRequest::KIND_EARLY_CHECK_IN,
            ChangeConflicts::time($request->requested_check_out_time) !== null => ReservationAlterationRequest::KIND_LATE_CHECK_OUT,
            $request->requested_guests !== null && $request->requested_guests !== $request->current_guests => ReservationAlterationRequest::KIND_GUEST_COUNT,
            $request->requested_total !== null && $request->requested_total !== $request->current_total => ReservationAlterationRequest::KIND_PRICE,
            default => ReservationAlterationRequest::KIND_DATE_CHANGE,
        };
    }

    public static function kindLabel(string $kind): string
    {
        return ReservationAlterationRequest::KINDS[$kind] ?? 'Change';
    }

    public static function requestedCheckIn(ReservationAlterationRequest $request): ?CarbonImmutable
    {
        return $request->requested_check_in ?? $request->current_check_in;
    }

    public static function requestedCheckOut(ReservationAlterationRequest $request): ?CarbonImmutable
    {
        return $request->requested_check_out ?? $request->current_check_out;
    }

    public static function datesMoved(ReservationAlterationRequest $request): bool
    {
        return self::sameDay(self::requestedCheckIn($request), $request->current_check_in) === false
            || self::sameDay(self::requestedCheckOut($request), $request->current_check_out) === false;
    }

    /**
     * Whether the guest leaves at a different moment: another day, or
     * another time.
     */
    public static function departureMoved(ReservationAlterationRequest $request): bool
    {
        $time = ChangeConflicts::time($request->requested_check_out_time);

        return self::sameDay(self::requestedCheckOut($request), $request->current_check_out) === false
            || ($time !== null && $time !== ChangeConflicts::time($request->current_check_out_time));
    }

    public static function arrivalMoved(ReservationAlterationRequest $request): bool
    {
        $time = ChangeConflicts::time($request->requested_check_in_time);

        return self::sameDay(self::requestedCheckIn($request), $request->current_check_in) === false
            || ($time !== null && $time !== ChangeConflicts::time($request->current_check_in_time));
    }

    /**
     * @return array{check_in: ?string, check_out: ?string, check_in_time: ?string, check_out_time: ?string, nights: ?int, guests: ?int}
     */
    private static function stay(?CarbonImmutable $checkIn, ?CarbonImmutable $checkOut, ?string $inTime, ?string $outTime, ?int $guests): array
    {
        return [
            'check_in' => $checkIn?->toDateString(),
            'check_out' => $checkOut?->toDateString(),
            'check_in_time' => $inTime,
            'check_out_time' => $outTime,
            'nights' => self::nights($checkIn, $checkOut),
            'guests' => $guests,
        ];
    }

    private static function nights(?CarbonImmutable $checkIn, ?CarbonImmutable $checkOut): ?int
    {
        return $checkIn !== null && $checkOut !== null ? (int) $checkIn->diffInDays($checkOut) : null;
    }

    private static function sameDay(?CarbonImmutable $a, ?CarbonImmutable $b): ?bool
    {
        if ($a === null || $b === null) {
            return null;
        }

        return $a->toDateString() === $b->toDateString();
    }

    private static function direction(?int $delta): ?string
    {
        return match (true) {
            $delta === null => null,
            $delta > 0 => 'adds',
            $delta < 0 => 'takes_off',
            default => 'none',
        };
    }

    private static function priceBasis(ReservationAlterationRequest $request, ?string $source): string
    {
        $channel = $request->origin === ReservationAlterationRequest::ORIGIN_CHANNEX ? 'Airbnb' : 'the channel';

        return match ($source) {
            ReservationAlterationRequest::PRICE_CHANNEL => sprintf('%s\'s own figures, from the change request.', ucfirst($channel)),
            ReservationAlterationRequest::PRICE_STAFF => sprintf(
                'The new total %s typed when logging the request.',
                $request->createdBy?->fullName() ?? 'staff',
            ),
            ReservationAlterationRequest::PRICE_ESTIMATED => trim('Estimated by Habitat at the booked nightly rate, not the channel\'s figure. '.self::formula($request)),
            ReservationAlterationRequest::PRICE_UNCHANGED => 'The price stays as booked.',
            default => 'No new price was given, and there is no booked nightly rate to estimate one from.',
        };
    }

    private static function payoutBasis(ReservationAlterationRequest $request, ?string $source): ?string
    {
        if ($request->requested_payout === null) {
            return $request->current_payout === null
                ? 'No payout is stored for this booking.'
                : 'The payout after the change is not known.';
        }

        return match ($source) {
            ReservationAlterationRequest::PRICE_CHANNEL => 'Airbnb\'s payout for the changed booking: its total less the commission.',
            ReservationAlterationRequest::PRICE_UNCHANGED => 'The payout stays as booked.',
            default => 'Estimated by Habitat: the new total less the same share the channel keeps now.',
        };
    }

    private static function formula(ReservationAlterationRequest $request): string
    {
        $formula = $request->metadata['formula'] ?? null;

        return is_string($formula) && $formula !== '' ? $formula : '';
    }
}
