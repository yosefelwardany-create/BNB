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
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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
     * Whether the apartments some guests are coming to have been checked, by
     * the same reading the warning makes, whatever the hour. `watched` is
     * false where no photo check is switched on: nothing is known from photos
     * there. Looks only, never warns anybody, and looks as often for forty
     * arrivals as for one.
     *
     * @param  Collection<int, Reservation>  $arrivals  Each with its property.
     * @return array<string, array{watched: bool, check: PhotoCheck|null, problem: string|null, last: Reservation|null}> By arrival.
     */
    public function readiness(Collection $arrivals): array
    {
        $arrivals = $arrivals->filter(fn (Reservation $arrival): bool => $arrival->property !== null)->keyBy('id');

        if ($arrivals->isEmpty()) {
            return [];
        }

        EloquentCollection::make($arrivals->pluck('property')->unique('id')->whereNull('units_count'))->loadCount('units');

        $standards = PhotoStandard::query()->whereIn('property_id', $arrivals->pluck('property_id')->unique()->all())->withExists('readyAngles')->get();
        $here = $arrivals->map($this->here(...));
        $lasts = $this->atOnce(Reservation::class, $arrivals->map(fn (Reservation $arrival, string $id): Builder => $this->before($arrival, $here[$id])));
        $lasts->each(fn (Reservation $last, string $id) => $last->setRelation('property', $arrivals[$id]->property));

        $watched = $arrivals->filter(function (Reservation $arrival) use ($standards): bool {
            $standard = $standards->where('property_id', $arrival->property_id)
                ->filter(fn (PhotoStandard $one): bool => $one->unit_id === null || $one->unit_id === $arrival->unit_id)
                ->sortBy(fn (PhotoStandard $one): bool => $one->unit_id === null)->first();

            return $standard !== null && $standard->is_active && $standard->ready_angles_exists;
        });
        $checks = $this->atOnce(PhotoCheck::class, $watched->map(fn (Reservation $arrival, string $id): Builder => $this->checked($here[$id], $lasts->get($id))));
        $sentBack = $this->atOnce(Task::class, $checks
            ->filter(fn (PhotoCheck $check, string $id): bool => $lasts->has($id) && in_array($check->status, PhotoCheck::CLEARS_A_CLEAN, true))
            ->map(fn (PhotoCheck $check, string $id): Builder => $this->sentBack($check, $lasts[$id])));

        return $arrivals->map(fn (Reservation $arrival, string $id): array => [
            'watched' => $watched->has($id),
            'check' => $checks->get($id),
            'problem' => $watched->has($id) ? $this->problem($checks->get($id), $lasts->get($id), $sentBack->has($id)) : null,
            'last' => $lasts->get($id),
        ])->all();
    }

    /**
     * The first row of each query, all asked in one go.
     *
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @param  Collection<string, Builder>  $queries
     * @return Collection<string, T> By the key its query came with; nothing found, no entry.
     */
    private function atOnce(string $model, Collection $queries): Collection
    {
        if ($queries->isEmpty()) {
            return collect();
        }

        $rows = $queries->map(fn (Builder $query, string $key): QueryBuilder => DB::query()->selectRaw('? as asked', [$key])->selectSub($query->select('id')->limit(1), 'found'))->values();
        $found = $rows->slice(1)->reduce(fn (QueryBuilder $all, QueryBuilder $one): QueryBuilder => $all->unionAll($one), $rows[0])->pluck('found', 'asked')->filter();
        $models = $model::query()->whereKey($found->unique()->values()->all())->get()->keyBy('id');

        return $found->map(fn (string $id): ?Model => $models->get($id))->filter();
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
        $here = $this->here($arrival);

        return [$here, $this->before($arrival, $here)->first()];
    }

    /** @return callable(Builder): Builder */
    private function here(Reservation $arrival): callable
    {
        $property = $arrival->property;

        // A property with one unit is one apartment, whether or not a row names the unit.
        $unitId = ($property->units_count ?? $property->units()->count()) > 1 ? $arrival->unit_id : null;

        return fn (Builder $query): Builder => $query->where('property_id', $property->getKey())
            ->when($unitId !== null, fn (Builder $q): Builder => $q->where(fn (Builder $w): Builder => $w->where('unit_id', $unitId)->orWhereNull('unit_id')));
    }

    /** @param  callable(Builder): Builder  $here */
    private function before(Reservation $arrival, callable $here): Builder
    {
        return $here(Reservation::query())
            ->whereKeyNot($arrival->getKey())
            ->whereIn('status', [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value, ReservationStatus::CheckedOut->value])
            ->where('check_out_date', '<=', $arrival->check_in_date->toDateString())
            ->orderByDesc('check_out_date')->orderByDesc('id');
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
        $check = $this->checked($here, $last)->first();

        return [$check, $this->problem($check, $last, $check !== null && $last !== null && $this->sentBack($check, $last)->exists())];
    }

    private function problem(?PhotoCheck $check, ?Reservation $last, bool $sentBack): ?string
    {
        return match (true) {
            $check === null => $last === null ? 'It has never had a photo check.' : 'It has had no photo check since the last guest left.',
            in_array($check->status, PhotoCheck::CLEARS_A_CLEAN, true) => $sentBack ? 'It was sent back for a re-clean and has not been checked again.' : null,
            $check->status === PhotoCheck::NEEDS_FIX => 'The photo check found things to put right, and they have not passed yet.',
            $check->status === PhotoCheck::NEEDS_REVIEW => 'The AI could not check every photo, so a manager has to look.',
            default => 'The photo check was started but is not finished.',
        };
    }

    /**
     * The newest check since the last stay.
     *
     * @param  callable(Builder): Builder  $here
     */
    private function checked(callable $here, ?Reservation $last): Builder
    {
        return $here(PhotoCheck::query())
            ->where('kind', PhotoCheck::CLEANING)
            // Since the last guest's day of departure, or for their clean when they left early.
            ->when($last !== null, fn (Builder $query): Builder => $query->where(fn (Builder $since): Builder => $since
                ->where('created_at', '>=', $last->property->localDateTime($last->check_out_date, '00:00')->utc())
                ->orWhereHas('task', fn (Builder $task): Builder => $this->cleans($task, $last))))
            ->orderByDesc('id');
    }

    /** The clean was given out again after the check had passed. */
    private function sentBack(PhotoCheck $check, Reservation $last): Builder
    {
        return $this->cleans(Task::query(), $last)
            ->whereNotIn('status', [TaskStatus::Completed->value, TaskStatus::Cancelled->value])
            ->whereKeyNot($check->task_id)
            ->where('created_at', '>', $check->finished_at ?? $check->created_at);
    }

    private function cleans(Builder $query, Reservation $last): Builder
    {
        return $query->where('kind', TaskKind::Cleaning->value)
            ->where('reservation_id', $last->getKey())->whereIn('generated_by', self::AFTER_A_STAY);
    }
}
