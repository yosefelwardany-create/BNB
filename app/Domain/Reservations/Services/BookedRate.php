<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Services;

use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAdjustment;
use App\Domain\Reservations\Models\ReservationCharge;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Reservations\Models\ReservationRevision;
use App\Support\Money\Money;
use InvalidArgumentException;

/**
 * The nightly rate a guest booked at, and what a change to the stay comes to.
 *
 * Booked nightly rate = accommodation ÷ nights, where accommodation is the sum
 * of the booking's nightly prices ({@see ReservationNight})
 * when it has them, and otherwise the total less cleaning, other fees and
 * taxes ({@see ReservationCharge}). The working is returned as a sentence
 * ("(1,240.00 − 120.00 cleaning − 35.00 fees) ÷ 7 nights = 155.00") so a
 * person can check it rather than take it on trust.
 *
 * A change keeps cleaning, fees and taxes as they are and re-prices the
 * nights: at the booked rate when only the dates or guests change, from a
 * new total when one is given, or from a new nightly rate.
 *
 * Amounts are integer minor units throughout; division rounds half away from
 * zero, to the currency's own minor unit.
 */
final class BookedRate
{
    /**
     * The booked rate of a reservation, with its working and the payout.
     *
     * @return array{currency: string, nights: int, total: int, accommodation: int, cleaning: int, other_fees: int, taxes: int, extras: int, nightly_rate: ?int, basis: string, formula: string, payout: ?int, payout_basis: ?string}
     */
    public function for(Reservation $reservation): array
    {
        $currency = self::currencyOf($reservation);
        $nights = (int) $reservation->nights > 0
            ? (int) $reservation->nights
            : (int) $reservation->check_in_date->diffInDays($reservation->check_out_date);

        $stayNights = $reservation->stayNights()->get(['rate_amount', 'currency']);
        $nightsSum = $stayNights->isEmpty()
            ? null
            : (int) $stayNights->filter(fn ($night): bool => $night->currency === null || strtoupper((string) $night->currency) === $currency)->sum('rate_amount');

        $cleaning = 0;
        $otherFees = 0;
        $taxes = 0;

        foreach ($reservation->charges()->get(['kind', 'code', 'label', 'amount']) as $charge) {
            $amount = (int) $charge->amount;

            if ($charge->kind === ReservationCharge::KIND_FEE && self::isCleaning($charge->code, $charge->label)) {
                $cleaning += $amount;
            } elseif (in_array($charge->kind, [
                ReservationCharge::KIND_FEE,
                ReservationCharge::KIND_UPSELL,
                ReservationCharge::KIND_DAMAGE,
                ReservationCharge::KIND_ADJUSTMENT,
            ], true)) {
                $otherFees += $amount;
            } elseif ($charge->kind === ReservationCharge::KIND_TAX) {
                $taxes += $amount;
            }
            // Discounts are already netted out of the total; commission and a
            // deposit are not the guest's price for the stay.
        }

        $total = (int) $reservation->grand_total;
        if ($total <= 0 && is_numeric($reservation->source_metadata['total_amount'] ?? null)) {
            $total = (int) $reservation->source_metadata['total_amount'];
        }

        [$payout, $payoutBasis] = $this->payout($reservation, $currency);

        return self::breakdown($total, $nightsSum, $cleaning, $otherFees, $taxes, $nights, $currency)
            + ['payout' => $payout, 'payout_basis' => $payoutBasis];
    }

    /**
     * The booked rate from the booking's figures, with its working.
     *
     * @return array{currency: string, nights: int, total: int, accommodation: int, cleaning: int, other_fees: int, taxes: int, extras: int, nightly_rate: ?int, basis: string, formula: string}
     */
    public static function breakdown(
        int $total,
        ?int $nightsSum,
        int $cleaning,
        int $otherFees,
        int $taxes,
        int $nights,
        string $currency,
    ): array {
        $deductions = array_filter([
            'cleaning' => $cleaning,
            'fees' => $otherFees,
            'taxes' => $taxes,
        ], static fn (int $amount): bool => $amount !== 0);

        $lessDeductions = $total - array_sum($deductions);
        $base = [
            'currency' => $currency,
            'nights' => $nights,
            'total' => $total,
            'cleaning' => $cleaning,
            'other_fees' => $otherFees,
            'taxes' => $taxes,
        ];

        if ($nightsSum !== null) {
            $accommodation = $nightsSum;
            $basis = 'nights';
        } elseif ($total > 0) {
            $accommodation = max(0, $lessDeductions);
            $basis = 'total_less_fees';
        } else {
            return $base + [
                'accommodation' => 0,
                'extras' => 0,
                'nightly_rate' => null,
                'basis' => 'none',
                'formula' => 'No price is stored for this booking, so there is no nightly rate to work out.',
            ];
        }

        $extras = $total > 0 ? $total - $accommodation : array_sum($deductions);

        if ($nights < 1) {
            return $base + [
                'accommodation' => $accommodation,
                'extras' => $extras,
                'nightly_rate' => null,
                'basis' => 'none',
                'formula' => 'This booking has no nights to divide by.',
            ];
        }

        $rate = self::divide($accommodation, $nights);
        $per = sprintf(' ÷ %s = %s', self::nightsText($nights), self::format($rate, $currency));

        // The owner's formula, total less what is not accommodation, whenever
        // it is what the nightly prices add up to; the nightly prices
        // themselves when they are all there is, or when the two differ.
        $formula = $total > 0 && $accommodation === $lessDeductions
            ? self::fromTotal($total, $deductions, $currency).$per
            : sprintf('%s in nightly prices%s', self::format($accommodation, $currency), $per);

        return $base + [
            'accommodation' => $accommodation,
            'extras' => $extras,
            'nightly_rate' => $rate,
            'basis' => $basis,
            'formula' => $formula,
        ];
    }

    /**
     * What a stay of `$nights` nights comes to, from the booked figures.
     *
     * Cleaning, fees and taxes (`extras`) are carried over unchanged. With a
     * new total, the nightly rate is what is left of it per night; with a new
     * nightly rate, the total follows; with neither, the booked nightly rate
     * is kept.
     *
     * @param  array{currency: string, total: int, extras: int, nightly_rate: ?int}  $booked
     * @return array{nights: int, total: int, accommodation: int, extras: int, nightly_rate: int, difference: int, price_basis: string, formula: string}
     *
     * @throws InvalidArgumentException when the price cannot be worked out
     */
    public static function preview(array $booked, int $nights, ?int $total = null, ?int $nightlyRate = null): array
    {
        if ($nights < 1) {
            throw new InvalidArgumentException('Check-out must be after check-in.');
        }

        $currency = $booked['currency'];
        $extras = (int) $booked['extras'];
        $carried = $extras === 0 ? '' : sprintf(' + %s cleaning, fees and taxes', self::format($extras, $currency));

        if ($total !== null) {
            $accommodation = $total - $extras;

            if ($accommodation < 0) {
                throw new InvalidArgumentException(sprintf(
                    'The new total is less than the cleaning, fees and taxes carried over (%s).',
                    self::format($extras, $currency),
                ));
            }

            $rate = self::divide($accommodation, $nights);
            $basis = ReservationAdjustment::BASIS_TOTAL;
            $formula = sprintf(
                '%s ÷ %s = %s',
                $extras === 0
                    ? self::format($total, $currency)
                    : sprintf('(%s − %s cleaning, fees and taxes)', self::format($total, $currency), self::format($extras, $currency)),
                self::nightsText($nights),
                self::format($rate, $currency),
            );
        } else {
            $rate = $nightlyRate ?? $booked['nightly_rate'];

            if ($rate === null) {
                throw new InvalidArgumentException('This booking has no nightly rate to keep. Enter a new total or a nightly rate.');
            }

            if ($rate < 0) {
                throw new InvalidArgumentException('A nightly rate cannot be negative.');
            }

            $accommodation = $rate * $nights;
            $total = $accommodation + $extras;
            $basis = $nightlyRate !== null ? ReservationAdjustment::BASIS_NIGHTLY_RATE : ReservationAdjustment::BASIS_KEPT_RATE;
            $formula = sprintf(
                '%s × %s%s = %s',
                self::format($rate, $currency),
                self::nightsText($nights),
                $carried,
                self::format($total, $currency),
            );
        }

        return [
            'nights' => $nights,
            'total' => $total,
            'accommodation' => $accommodation,
            'extras' => $extras,
            'nightly_rate' => $rate,
            'difference' => $total - (int) $booked['total'],
            'price_basis' => $basis,
            'formula' => $formula,
        ];
    }

    /**
     * "1,240.00" for 124000 minor units of a two-decimal currency.
     */
    public static function format(int $minorUnits, string $currency): string
    {
        $exponent = Money::exponent($currency);
        $value = $minorUnits / (10 ** $exponent);

        return ($minorUnits < 0 ? '-' : '').number_format(abs($value), $exponent, '.', ',');
    }

    /**
     * An amount divided by a count, rounded half away from zero.
     */
    public static function divide(int $amount, int $by): int
    {
        if ($by < 1) {
            throw new InvalidArgumentException('Cannot divide by fewer than one night.');
        }

        return (int) round($amount / $by, 0, PHP_ROUND_HALF_UP);
    }

    public static function nightsText(int $nights): string
    {
        return $nights === 1 ? '1 night' : $nights.' nights';
    }

    /**
     * The currency to work in: the booking's, or the placeholder Channex uses
     * when it gives none.
     */
    public static function currencyOf(Reservation $reservation): string
    {
        $currency = strtoupper(trim((string) $reservation->currency));

        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'XXX';
    }

    /**
     * What the channel pays out for the stay, and where that figure came
     * from, when one is stored.
     *
     * @return array{0: ?int, 1: ?string}
     */
    private function payout(Reservation $reservation, string $currency): array
    {
        $reported = $reservation->source_metadata['payout_amount'] ?? null;

        if (is_numeric($reported) && (int) $reported > 0) {
            return [(int) $reported, 'The payout the channel reported for this booking.'];
        }

        $revision = ReservationRevision::query()
            ->where('reservation_id', $reservation->getKey())
            ->whereNotNull('payout')
            ->where('currency', $currency)
            ->orderByDesc('changed_at')
            ->orderByDesc('created_at')
            ->first();

        if ($revision !== null) {
            return [(int) $revision->payout, 'Airbnb payout from the latest Channex revision: its total less the OTA commission.'];
        }

        if ((int) $reservation->channel_commission > 0 && (int) $reservation->expected_payout > 0) {
            return [(int) $reservation->expected_payout, 'The total less the channel commission recorded here.'];
        }

        return [null, null];
    }

    /**
     * "(1,240.00 − 120.00 cleaning − 35.00 fees)", or the total alone.
     *
     * @param  array<string, int>  $deductions
     */
    private static function fromTotal(int $total, array $deductions, string $currency): string
    {
        if ($deductions === []) {
            return self::format($total, $currency);
        }

        $parts = [self::format($total, $currency)];

        foreach ($deductions as $label => $amount) {
            $parts[] = sprintf('%s %s', self::format($amount, $currency), $label);
        }

        return '('.implode(' − ', $parts).')';
    }

    private static function isCleaning(?string $code, ?string $label): bool
    {
        return preg_match('/clean/i', (string) $code.' '.(string) $label) === 1;
    }
}
