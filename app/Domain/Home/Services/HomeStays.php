<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Home\Support\Words;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\PhotoChecks\PhotoCheckArrivals;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who comes and goes, on each property's own day, and whether the place is
 * ready for them.
 *
 * "Ready" needs evidence: a photo check that passed, or, where no photo check
 * is switched on, a clean somebody finished. With neither the answer is that
 * it is not known, never that it is fine.
 */
class HomeStays
{
    public const READY = 'ready';

    public const NOT_READY = 'not_ready';

    public const UNKNOWN = 'unknown';

    public function __construct(private readonly PhotoCheckArrivals $checks) {}

    /**
     * Arrivals on each property's own day, `$offset` days from its today,
     * earliest first.
     *
     * @param  Collection<int, Property>  $properties
     * @return Collection<int, Reservation>
     */
    public function arrivals(Collection $properties, int $offset = 0): Collection
    {
        return $this->on($properties, 'check_in_date', $offset, [ReservationStatus::Confirmed, ReservationStatus::CheckedIn])
            ->sortBy(fn (Reservation $stay): int => $stay->arrivalMoment()->getTimestamp())->values();
    }

    /**
     * @param  Collection<int, Property>  $properties
     * @return Collection<int, Reservation>
     */
    public function departures(Collection $properties, int $offset = 0): Collection
    {
        return $this->on($properties, 'check_out_date', $offset, [ReservationStatus::Confirmed, ReservationStatus::CheckedIn, ReservationStatus::CheckedOut])
            ->sortBy(fn (Reservation $stay): int => $stay->departureMoment()->getTimestamp())->values();
    }

    /**
     * Who is staying tonight.
     *
     * @param  Collection<int, Property>  $properties
     * @return Collection<int, Reservation>
     */
    public function staying(Collection $properties): Collection
    {
        $days = $this->days($properties, 0);

        return $this->query($properties)
            ->whereIn('status', [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value])
            ->where('check_in_date', '<=', max($days ?: [now()->toDateString()]))
            ->where('check_out_date', '>', min($days ?: [now()->toDateString()]))
            ->get()
            ->each(fn (Reservation $stay) => $stay->setRelation('property', $properties->firstWhere('id', $stay->property_id)))
            ->filter(fn (Reservation $stay): bool => $stay->check_in_date->toDateString() <= $days[$stay->property_id]
                && $stay->check_out_date->toDateString() > $days[$stay->property_id])
            ->values();
    }

    /**
     * @return array{state: string, label: string, reason: string|null, check: PhotoCheck|null, task: Task|null}
     */
    public function readiness(Reservation $arrival): array
    {
        $photos = $this->checks->readiness($arrival);

        if ($photos !== null) {
            return $photos['problem'] === null
                ? ['state' => self::READY, 'label' => 'Checked', 'reason' => null, 'check' => $photos['check'], 'task' => null]
                : ['state' => self::NOT_READY, 'label' => 'Unchecked', 'reason' => $photos['problem'], 'check' => $photos['check'], 'task' => null];
        }

        // No photo check here, so the clean after the last stay is what there
        // is to go on.
        $last = $this->checks->lastStay($arrival);
        $clean = $last === null ? null : Task::query()
            ->where('property_id', $arrival->property_id)
            ->where('reservation_id', $last->getKey())
            ->where('kind', TaskKind::Cleaning->value)
            ->where('status', '!=', TaskStatus::Cancelled->value)
            ->orderByDesc('id')
            ->first();

        if ($clean === null) {
            return ['state' => self::UNKNOWN, 'label' => 'Not known', 'reason' => 'No photo check is switched on here, and no clean is recorded since the last stay.', 'check' => null, 'task' => null];
        }

        if ($clean->status === TaskStatus::Completed) {
            return ['state' => self::READY, 'label' => 'Cleaned', 'reason' => 'The clean is marked finished. No photo check is switched on here.', 'check' => null, 'task' => $clean];
        }

        return ['state' => self::NOT_READY, 'label' => 'Clean not finished', 'reason' => sprintf('Its clean (%s) is %s.', $clean->reference, mb_strtolower($clean->status->label())), 'check' => null, 'task' => $clean];
    }

    /** "Check-in in 42 minutes", "Check-in was due 10 minutes ago". */
    public static function checkInWords(Reservation $arrival, ?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now();
        $at = $arrival->arrivalMoment();

        return $at->greaterThan($now) ? 'Check-in '.Words::until($at, $now) : 'Check-in was due '.Words::until($at, $now);
    }

    public static function guest(Reservation $stay): string
    {
        $name = trim((string) ($stay->guest?->display_name ?? ''));

        return $name === '' ? 'A guest' : $name;
    }

    /**
     * @param  Collection<int, Property>  $properties
     * @param  list<ReservationStatus>  $statuses
     * @return Collection<int, Reservation>
     */
    private function on(Collection $properties, string $column, int $offset, array $statuses): Collection
    {
        if ($properties->isEmpty()) {
            return collect();
        }

        $days = $this->days($properties, $offset);

        return $this->query($properties)
            ->whereIn('status', array_map(static fn (ReservationStatus $status): string => $status->value, $statuses))
            ->whereIn($column, array_values(array_unique($days)))
            ->get()
            ->filter(fn (Reservation $stay): bool => $stay->{$column}->toDateString() === $days[$stay->property_id])
            ->each(fn (Reservation $stay) => $stay->setRelation('property', $properties->firstWhere('id', $stay->property_id)))
            ->values();
    }

    /** @param  Collection<int, Property>  $properties */
    private function query(Collection $properties): Builder
    {
        return Reservation::query()->with(['guest', 'unit'])->whereIn('property_id', $properties->pluck('id')->values()->all());
    }

    /**
     * @param  Collection<int, Property>  $properties
     * @return array<string, string>
     */
    private function days(Collection $properties, int $offset): array
    {
        return $properties->mapWithKeys(fn (Property $property): array => [
            (string) $property->getKey() => $property->localNow()->addDays($offset)->toDateString(),
        ])->all();
    }
}
