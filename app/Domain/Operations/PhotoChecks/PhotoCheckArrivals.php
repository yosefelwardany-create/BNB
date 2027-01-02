<?php

declare(strict_types=1);

namespace App\Domain\Operations\PhotoChecks;

use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\PhotoStandard;
use App\Domain\Operations\Models\Task;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Warns when a guest is about to arrive at an apartment whose photo check has
 * not passed since the last guest left.
 *
 * An open clean holds nobody at the door: the booking goes ahead whatever the
 * task says. So the people who can still do something are told while there is
 * time, and once more if the guest may come in and it is still not right.
 */
final class PhotoCheckArrivals
{
    /** A guest left the same day: earlier than this the clean is still under way. */
    private const SAME_DAY_HOURS = 2;

    /** The apartment has been empty, so there is no reason to wait. */
    private const EMPTY_HOURS = 6;

    /** How long after the arrival time the second warning is still news. */
    private const LATE_HOURS = 2;

    /** The cleans that get an apartment ready after a stay, not one during it. */
    private const AFTER_A_STAY = ['turnover_scheduler', 'reclean'];

    public function __construct(private readonly PhotoCheckNotifications $notifications) {}

    /** Look at every arrival coming up in this organization. Returns how many were warned about. */
    public function sweep(): int
    {
        $now = CarbonImmutable::now();
        $watched = PhotoStandard::query()->where('is_active', true)->whereHas('readyAngles')->distinct()->pluck('property_id')->all();

        if ($watched === []) {
            return 0;
        }

        return Reservation::query()
            ->with(['property' => fn ($query) => $query->withCount('units'), 'unit'])
            ->whereIn('property_id', $watched)
            ->whereIn('status', [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value])
            // A day either side covers every timezone; the hour is settled below.
            ->whereBetween('check_in_date', [$now->subDay()->toDateString(), $now->addDay()->toDateString()])
            ->orderBy('id')
            ->get()
            ->filter(fn (Reservation $arrival): bool => $this->warn($arrival, $now))
            ->count();
    }

    private function warn(Reservation $arrival, CarbonImmutable $now): bool
    {
        $property = $arrival->property;
        $at = $arrival->arrivalMoment();

        if ($property === null || $at->lessThan($now->subHours(self::LATE_HOURS)) || $at->greaterThan($now->addHours(self::EMPTY_HOURS))) {
            return false;
        }

        if ($this->standard($arrival) === null) {
            return false;
        }

        [$here, $last] = $this->stayBefore($arrival);

        $sameDay = $last !== null && $last->check_out_date->isSameDay($arrival->check_in_date);
        $due = $arrival->status === ReservationStatus::CheckedIn || $at->lessThanOrEqualTo($now);

        if (! $due && $at->greaterThan($now->addHours($sameDay ? self::SAME_DAY_HOURS : self::EMPTY_HOURS))) {
            return false;
        }

        [$check, $problem] = $this->state($here, $last);

        // Once ahead and once when due, however often this runs. A moved arrival is a new one.
        if ($problem === null || ! Cache::add(sprintf('photo-check-arrival:%s:%s:%d', $arrival->getKey(), $due ? 'due' : 'ahead', $at->getTimestamp()), true, now()->addDays(2))) {
            return false;
        }

        $this->notifications->arrivalNotReady($arrival, $check, $problem, $due);

        return true;
    }

    /**
     * Whether the apartment an arrival is coming to has been checked, by the
     * same reading the warning makes, whatever the hour. Null where no photo
     * check is switched on: nothing is known from photos there. Looks only;
     * never warns anybody.
     *
     * @return array{check: PhotoCheck|null, problem: string|null}|null
     */
    public function readiness(Reservation $arrival): ?array
    {
        if ($arrival->property === null || $this->standard($arrival) === null) {
            return null;
        }

        [$check, $problem] = $this->state(...$this->stayBefore($arrival));

        return ['check' => $check, 'problem' => $problem];
    }

    /** The last stay in the space an arrival is coming to. */
    public function lastStay(Reservation $arrival): ?Reservation
    {
        return $this->stayBefore($arrival)[1];
    }

    /** The check an arrival's place answers to, when it is switched on and can be made. */
    private function standard(Reservation $arrival): ?PhotoStandard
    {
        $standard = PhotoStandard::forPlace((string) $arrival->property->getKey(), $arrival->unit_id);

        return $standard === null || ! $standard->is_active || ! $standard->readyAngles()->exists() ? null : $standard;
    }

    /**
     * The same space, as a query filter, and the last stay in it.
     *
     * @return array{0: callable(Builder): Builder, 1: Reservation|null}
     */
    private function stayBefore(Reservation $arrival): array
    {
        $property = $arrival->property;

        // A property with one unit is one apartment, whether or not a row names the unit.
        $unitId = ($property->units_count ?? $property->units()->count()) > 1 ? $arrival->unit_id : null;
        $here = fn (Builder $query): Builder => $query->where('property_id', $property->getKey())
            ->when($unitId !== null, fn (Builder $q): Builder => $q->where(fn (Builder $w): Builder => $w->where('unit_id', $unitId)->orWhereNull('unit_id')));

        $last = $here(Reservation::query())
            ->whereKeyNot($arrival->getKey())
            ->whereIn('status', [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value, ReservationStatus::CheckedOut->value])
            ->where('check_out_date', '<=', $arrival->check_in_date->toDateString())
            ->orderByDesc('check_out_date')->orderByDesc('id')
            ->first();

        return [$here, $last];
    }

    /**
     * The check that speaks for the apartment as it is now, and what is
     * missing; no problem when it passed.
     *
     * @param  callable(Builder): Builder  $here
     * @return array{0: PhotoCheck|null, 1: string|null}
     */
    private function state(callable $here, ?Reservation $last): array
    {
        $cleans = fn (Builder $query): Builder => $query->where('kind', TaskKind::Cleaning->value)
            ->where('reservation_id', $last?->getKey())->whereIn('generated_by', self::AFTER_A_STAY);

        $check = $here(PhotoCheck::query())
            ->where('kind', PhotoCheck::CLEANING)
            // Since the last guest's day of departure, or for their clean when they left early.
            ->when($last !== null, fn (Builder $query): Builder => $query->where(fn (Builder $since): Builder => $since
                ->where('created_at', '>=', $last->property->localDateTime($last->check_out_date, '00:00')->utc())
                ->orWhereHas('task', $cleans)))
            ->orderByDesc('id')
            ->first();

        if ($check === null) {
            return [null, $last === null ? 'It has never had a photo check.' : 'It has had no photo check since the last guest left.'];
        }

        if (in_array($check->status, PhotoCheck::CLEARS_A_CLEAN, true)) {
            $sentBack = $last !== null && $cleans(Task::query())
                ->whereNotIn('status', [TaskStatus::Completed->value, TaskStatus::Cancelled->value])
                ->whereKeyNot($check->task_id)
                ->where('created_at', '>', $check->finished_at ?? $check->created_at)
                ->exists();

            return [$check, $sentBack ? 'It was sent back for a re-clean and has not been checked again.' : null];
        }

        return [$check, match ($check->status) {
            PhotoCheck::NEEDS_FIX => 'The photo check found things to put right, and they have not passed yet.',
            PhotoCheck::NEEDS_REVIEW => 'The AI could not check every photo, so a manager has to look.',
            default => 'The photo check was started but is not finished.',
        }];
    }
}
