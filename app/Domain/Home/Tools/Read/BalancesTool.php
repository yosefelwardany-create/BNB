<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Services\HomeStays;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Money\Money;

/**
 * Bookings with money still owed, per currency. Asking about it charges
 * nobody, and neither does anything else on Home.
 */
class BalancesTool extends Looks
{
    public static function key(): string
    {
        return 'balances_due';
    }

    public function describe(): string
    {
        return 'Bookings with a balance still due';
    }

    public function permissions(): array
    {
        return ['reservations.view', 'payments.view'];
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $due = Reservation::query()->with('guest')
            ->whereIn('property_id', $context->ids())
            ->whereIn('status', [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value, ReservationStatus::CheckedOut->value])
            ->where('balance_due', '>', 0);

        $totals = (clone $due)->toBase()->selectRaw('currency, count(*) as bookings, sum(balance_due) as amount')->groupBy('currency')->orderBy('currency')->get();
        $rows = $due->orderBy('check_in_date')->orderBy('id')->limit(25)->get();
        $count = (int) $totals->sum('bookings');

        return new HomeAnswer(
            $count === 0
                ? 'No booking has a balance due.'
                : Words::spelled($count, 'booking has', 'bookings have').' a balance due: '.Words::list($totals->map(fn (object $row): string => Words::money(Money::of((int) $row->amount, $row->currency)->jsonSerialize()))->all(), 6).'.',
            [
                ...($rows->isEmpty() ? [] : [Blocks::table(
                    $count > $rows->count() ? 'The first '.$rows->count().' by check-in' : null,
                    [['guest', 'Guest', 'text'], ['property', 'Property', 'text'], ['check_in', 'Check-in', 'date'], ['due', 'Still due', 'money']],
                    $rows->map(fn (Reservation $stay): array => [
                        'guest' => HomeStays::guest($stay),
                        'property' => $context->property($stay->property_id)?->displayName(),
                        'check_in' => $stay->check_in_date->toDateString(),
                        'due' => $stay->balanceDue()->jsonSerialize(),
                        '_href' => '/reservations?search='.$stay->confirmation_code,
                    ])->all(),
                )]),
                Blocks::coverage($context),
            ],
        );
    }
}
