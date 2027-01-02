<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Home\Data\HomeContext;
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

    /** Where an arrival keeps the look it shares with the others of its list. */
    private const BATCH = 'home_readiness';

    public function __construct(private readonly PhotoCheckArrivals $checks) {}

    /**
     * Arrivals on each property's own day, `$offset` days from its today,
     * earliest first. Today's and tomorrow's are looked up together, once.
     *
     * @return Collection<int, Reservation>
     */
    public function arrivals(HomeContext $context, int $offset = 0): Collection
    {
        $both = $context->once('arrivals:'.implode(',', $context->ids()), function () use ($context): Collection {
            $arrivals = $this->on($context->properties, 'check_in_date', [0, 1], [ReservationStatus::Confirmed, ReservationStatus::CheckedIn])
                ->sortBy(fn (Reservation $stay): int => $stay->arrivalMoment()->getTimestamp())->values();
            $states = null;

            // Whether each is ready is looked up for all, the first time one is asked about.
            $ready = function (string $id) use (&$states, $arrivals): array {
                $states ??= $this->look($arrivals);

                return $states[$id];
            };

            return $arrivals->each(fn (Reservation $stay): Reservation => $stay->setRelation(self::BATCH, $ready));
        });
        $days = $this->days($context->properties, $offset);

        return $both->filter(fn (Reservation $stay): bool => $stay->check_in_date->toDateString() === $days[$stay->property_id])->values();
    }

    /**
     * @param  Collection<int, Property>  $properties
     * @return Collection<int, Reservation>
     */
    public function departures(Collection $properties, int $offset = 0): Collection
    {
        return $this->on($properties, 'check_out_date', [$offset], [ReservationStatus::Confirmed, ReservationStatus::CheckedIn, ReservationStatus::CheckedOut])
            ->sortBy(fn (Reservation $stay): int => $stay->departureMoment()->getTimestamp())->values();
    }

    /**
     * Who comes, leaves and stays today, read once for everything that asks.
     *
     * @return array{arrivals: Collection<int, Reservation>, departures: Collection<int, Reservation>, staying: Collection<int, Reservation>}
     */
    public function today(HomeContext $context): array
    {
        return $context->once('stays:'.implode(',', $context->ids()), fn (): array => [
            'arrivals' => $this->arrivals($context),
            'departures' => $this->departures($context->properties),
            'staying' => $this->staying($context->properties),
        ]);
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
        return $arrival->relationLoaded(self::BATCH)
            ? $arrival->getRelation(self::BATCH)((string) $arrival->getKey())
            : $this->look(collect([$arrival]))[$arrival->getKey()];
    }

    /**
     * @param  Collection<int, Reservation>  $arrivals
     * @return array<string, array{state: string, label: string, reason: string|null, check: PhotoCheck|null, task: Task|null}>
     */
    private function look(Collection $arrivals): array
    {
        $photos = $this->checks->readiness($arrivals);
        $lasts = collect($photos)->reject(fn (array $one): bool => $one['watched'])->pluck('last')->filter()->map->getKey()->unique()->values();

        // Without a photo check, the clean after the last stay is what there
        // is to go on.
        $cleans = $lasts->isEmpty() ? collect() : Task::query()
            ->whereIn('reservation_id', $lasts->all())
            ->where('kind', TaskKind::Cleaning->value)
            ->where('status', '!=', TaskStatus::Cancelled->value)
            ->orderBy('id')
            ->get()
            // The newest of each.
            ->keyBy('reservation_id');

        return array_map(fn (array $one): array => $this->verdict($one, $one['last'] === null ? null : $cleans->get($one['last']->getKey())), $photos);
    }

    /**
     * @param  array{watched: bool, check: PhotoCheck|null, problem: string|null, last: Reservation|null}  $photos
     * @return array{state: string, label: string, reason: string|null, check: PhotoCheck|null, task: Task|null}
     */
    private function verdict(array $photos, ?Task $clean): array
    {
        if ($photos['watched']) {
            return $photos['problem'] === null
                ? ['state' => self::READY, 'label' => 'Checked', 'reason' => null, 'check' => $photos['check'], 'task' => null]
                : ['state' => self::NOT_READY, 'label' => 'Unchecked', 'reason' => $photos['problem'], 'check' => $photos['check'], 'task' => null];
        }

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
     * @param  list<int>  $offsets
     * @param  list<ReservationStatus>  $statuses
     * @return Collection<int, Reservation>
     */
    private function on(Collection $properties, string $column, array $offsets, array $statuses): Collection
    {
        if ($properties->isEmpty()) {
            return collect();
        }

        $days = array_map(fn (int $offset): array => $this->days($properties, $offset), $offsets);

        return $this->query($properties)
            ->whereIn('status', array_map(static fn (ReservationStatus $status): string => $status->value, $statuses))
            ->whereIn($column, array_values(array_unique(array_merge(...array_map(array_values(...), $days)))))
            ->get()
            ->filter(fn (Reservation $stay): bool => in_array($stay->{$column}->toDateString(), array_column($days, $stay->property_id), true))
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
