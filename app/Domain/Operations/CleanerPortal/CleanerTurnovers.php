<?php

declare(strict_types=1);

namespace App\Domain\Operations\CleanerPortal;

use App\Domain\Locks\Models\AccessCode;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TurnoverReport;
use App\Domain\Operations\Models\TurnoverSupplyFlag;
use App\Domain\Operations\Support\TaskPhotoStorage;
use App\Domain\Organization\Models\Organization;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * A cleaner's own turnovers, and nothing else.
 *
 * Every query starts from {@see Task::scopeVisibleTo()} with "sees all" off:
 * the clean was given to this cleaner, or to a crew they are in, at a
 * property they (and a host previewing them) may reach. A preview runs this
 * same code for the cleaner it shows; the sample cleaner never reaches it.
 *
 * What a cleaner reads is built in {@see CleanerTurnoverPresenter}, which
 * never writes a price, a payout, a guest's contact details or a word of the
 * inbox. The list costs a fixed number of queries however long it is.
 */
final class CleanerTurnovers
{
    public const DEFAULT_DAYS = 14;

    public const MAX_DAYS = 62;

    /** What a cleaner needs of a property, and nothing about its money. */
    private const PROPERTY_COLUMNS = [
        'id', 'organization_id', 'name', 'internal_name', 'timezone', 'check_in_time', 'check_out_time',
        'cleaning_duration_minutes', 'address_line_1', 'address_line_2', 'city', 'state', 'postal_code',
        'country_code', 'latitude', 'longitude', 'cleaner_access_notes',
    ];

    public function __construct(private readonly CleanerTurnoverPresenter $presenter) {}

    /**
     * The days asked for, in the organisation's calendar. Nothing given is
     * yesterday to a fortnight on; a start alone runs a fortnight; an end
     * alone counts from yesterday.
     *
     * @return array{0: string, 1: string}
     */
    public function window(Organization $organization, ?string $from = null, ?string $to = null): array
    {
        $today = CarbonImmutable::now($organization->timezone ?: 'UTC')->startOfDay();

        if ($from === null) {
            return [$today->subDay()->toDateString(), $to ?? $today->addDays(self::DEFAULT_DAYS)->toDateString()];
        }

        return [$from, $to ?? CarbonImmutable::parse($from)->addDays(self::DEFAULT_DAYS)->toDateString()];
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function list(CleanerPerspective $who, Organization $organization, ?string $from = null, ?string $to = null): array
    {
        $today = CarbonImmutable::now($organization->timezone ?: 'UTC')->toDateString();
        [$from, $to] = $this->window($organization, $from, $to);

        $meta = $this->meta($who, $organization, $today) + ['from' => $from, 'to' => $to];

        if ($who->isSample()) {
            return ['data' => SampleCleanerDay::list($organization->timezone ?: 'UTC', $from, $to), 'meta' => $meta];
        }

        $tasks = $this->query($who)
            ->where(function (Builder $query) use ($from, $to): void {
                // Wide enough for every time zone; each clean's own day is
                // checked once its property is known.
                $start = CarbonImmutable::parse($from.' 00:00:00', 'UTC')->subHours(14);
                $end = CarbonImmutable::parse($to.' 23:59:59', 'UTC')->addHours(14);

                $query->whereBetween('scheduled_start', [$start, $end])
                    ->orWhere(fn (Builder $q) => $q->whereNull('scheduled_start')->whereBetween('due_at', [$start, $end]));
            })
            ->get()
            ->filter(function (Task $task) use ($from, $to): bool {
                $day = $this->presenter->dayOf($task);

                return $day !== null && $day >= $from && $day <= $to;
            })
            ->values();

        return [
            'data' => $this->present(new EloquentCollection($tasks->all()), $who, false),
            'meta' => $meta,
        ];
    }

    /**
     * One turnover, with its checklist by room, its media, supply flags and
     * reports.
     *
     * @return array{data: array<string, mixed>, meta: array<string, mixed>}
     */
    public function detail(CleanerPerspective $who, Organization $organization, string $id): array
    {
        $today = CarbonImmutable::now($organization->timezone ?: 'UTC')->toDateString();
        $meta = $this->meta($who, $organization, $today);

        if ($who->isSample()) {
            $sample = SampleCleanerDay::detail($organization->timezone ?: 'UTC', $id);
            abort_if($sample === null, 404, 'There is no such turnover in the sample day.');

            return ['data' => $sample, 'meta' => $meta];
        }

        $task = $this->find($who, $id);

        return ['data' => $this->present(new EloquentCollection([$task]), $who, true)[0], 'meta' => $meta];
    }

    /**
     * One turnover as the list shows it, after a change.
     *
     * @return array<string, mixed>
     */
    public function item(CleanerPerspective $who, Task $task): array
    {
        return $this->present(new EloquentCollection([$task->fresh() ?? $task]), $who, false)[0];
    }

    /**
     * The turnover, if it is this cleaner's; a 404 otherwise, the same answer
     * as for one that does not exist.
     */
    public function find(CleanerPerspective $who, string $id): Task
    {
        abort_if($who->isSample() || $who->cleaner === null || strlen($id) > 64, 404);

        $task = $this->query($who)->whereKey($id)->first();

        abort_if($task === null, 404, 'That turnover is not one of yours.');

        return $task;
    }

    // ------------------------------------------------------------------

    /**
     * The cleaner's own turnover work, with what the card needs loaded.
     */
    private function query(CleanerPerspective $who): Builder
    {
        $cleaner = $who->cleaner;

        abort_if($cleaner === null, 404);

        return Task::query()
            ->whereIn('kind', [TaskKind::Cleaning->value, TaskKind::Preparation->value, TaskKind::Inspection->value])
            ->where('is_recurring_template', false)
            ->visibleTo((string) $cleaner->getKey(), false, $who->teamIds, $who->propertyIds)
            ->with([
                'property' => fn ($query) => $query->select(self::PROPERTY_COLUMNS),
                'unit:id,property_id,name',
                'reservation.guest' => fn ($query) => $query->select(CleanerTurnoverPresenter::GUEST_COLUMNS),
                'checklistItems',
            ])
            ->withCount('photos')
            ->orderByRaw('coalesce(scheduled_start, due_at) asc nulls last')
            ->orderBy('id');
    }

    /**
     * @param  EloquentCollection<int, Task>  $tasks
     * @return list<array<string, mixed>>
     */
    private function present(EloquentCollection $tasks, CleanerPerspective $who, bool $detailed): array
    {
        if ($tasks->isEmpty()) {
            return [];
        }

        foreach ($tasks as $task) {
            $task->reservation?->setRelation('property', $task->property);
        }

        if ($detailed) {
            $tasks->load([
                'checklistItems.photos',
                'photos' => fn ($query) => $query->orderBy('created_at'),
            ]);
        }

        $ids = $tasks->modelKeys();
        $arrivals = $this->nextArrivals($tasks);
        $codes = $this->cleanerCodes($tasks, $arrivals);
        $openFlags = TurnoverSupplyFlag::query()->whereIn('task_id', $ids)->whereNull('resolved_at')
            ->selectRaw('task_id, count(*) as aggregate')->groupBy('task_id')->pluck('aggregate', 'task_id');
        $reports = TurnoverReport::query()->whereIn('task_id', $ids)
            ->selectRaw('task_id, count(*) as aggregate')->groupBy('task_id')->pluck('aggregate', 'task_id');

        return $tasks->map(fn (Task $task): array => $this->presenter->card(
            $task,
            $who,
            $arrivals[$task->getKey()] ?? null,
            $codes[$task->getKey()] ?? [],
            ['open_supply_flags' => (int) ($openFlags[$task->getKey()] ?? 0), 'reports' => (int) ($reports[$task->getKey()] ?? 0)],
            $detailed,
        ))->values()->all();
    }

    /**
     * The next stay in the same space after each clean's departure, in one
     * query for the lot: the same rule the turnover scheduler uses.
     *
     * @param  EloquentCollection<int, Task>  $tasks
     * @return array<string, Reservation>
     */
    private function nextArrivals(EloquentCollection $tasks): array
    {
        $byDeparture = [];

        foreach ($tasks as $task) {
            if ($task->reservation_id !== null && $task->reservation !== null) {
                $byDeparture[(string) $task->reservation_id][] = $task;
            }
        }

        if ($byDeparture === []) {
            return [];
        }

        $ids = array_keys($byDeparture);
        $statuses = ReservationStatus::blockingValues();

        $pairs = DB::select(sprintf(
            'select d.id as departure_id, n.id as next_id
               from reservations d
               cross join lateral (
                   select r.id from reservations r
                    where r.organization_id = d.organization_id
                      and r.property_id = d.property_id
                      and (d.unit_id is null or r.unit_id = d.unit_id)
                      and r.id <> d.id
                      and r.status in (%s)
                      and r.check_in_date >= d.check_out_date
                    order by r.check_in_date, r.id
                    limit 1
               ) n
              where d.id in (%s)',
            implode(', ', array_fill(0, count($statuses), '?')),
            implode(', ', array_fill(0, count($ids), '?')),
        ), [...$statuses, ...$ids]);

        if ($pairs === []) {
            return [];
        }

        $next = Reservation::query()
            ->whereKey(array_values(array_unique(array_map(static fn (object $row): string => (string) $row->next_id, $pairs))))
            ->with(['guest' => fn ($query) => $query->select(CleanerTurnoverPresenter::GUEST_COLUMNS)])
            ->get()
            ->keyBy('id');

        $result = [];

        foreach ($pairs as $row) {
            $arrival = $next->get((string) $row->next_id);

            foreach ($byDeparture[(string) $row->departure_id] ?? [] as $task) {
                if ($arrival !== null && $task->property !== null) {
                    $arrival->setRelation('property', $task->property);
                    $result[$task->getKey()] = $arrival;
                }
            }
        }

        return $result;
    }

    /**
     * Working cleaner codes on each clean's doors for its window: issued to a
     * real lock (never a simulated one, which opens nothing), active, and
     * valid at some point between the departure and the next arrival.
     *
     * @param  EloquentCollection<int, Task>  $tasks
     * @param  array<string, Reservation>  $arrivals
     * @return array<string, list<array{label: string, code: string, valid_from: string|null, valid_until: string|null}>>
     */
    private function cleanerCodes(EloquentCollection $tasks, array $arrivals): array
    {
        $propertyIds = array_values(array_unique(array_map(static fn (Task $task): string => (string) $task->property_id, $tasks->all())));

        $codes = AccessCode::query()
            ->where('purpose', AccessCode::CLEANER)
            ->where('status', AccessCode::ACTIVE)
            ->where('is_simulated', false)
            ->whereHas('lock', fn ($query) => $query->whereIn('property_id', $propertyIds))
            ->with('lock:id,property_id,unit_id,name,is_simulated')
            ->orderBy('valid_from')
            ->get();

        if ($codes->isEmpty()) {
            return [];
        }

        $result = [];

        foreach ($tasks as $task) {
            [$from, $until] = $this->presenter->windowOf($task, $arrivals[$task->getKey()] ?? null);

            if ($from === null) {
                continue;
            }

            $until ??= $from->addHours(12);

            foreach ($codes as $code) {
                $lock = $code->lock;

                if ($lock === null || $lock->is_simulated || (string) $lock->property_id !== (string) $task->property_id) {
                    continue;
                }

                if ($lock->unit_id !== null && $task->unit_id !== null && $lock->unit_id !== $task->unit_id) {
                    continue;
                }

                if (($code->valid_until !== null && $code->valid_until->lessThanOrEqualTo($from->subHour()))
                    || ($code->valid_from !== null && $code->valid_from->greaterThanOrEqualTo($until))) {
                    continue;
                }

                $result[$task->getKey()][] = [
                    'label' => (string) $lock->name,
                    'code' => (string) $code->code,
                    'valid_from' => $code->valid_from?->toIso8601String(),
                    'valid_until' => $code->valid_until?->toIso8601String(),
                ];
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(CleanerPerspective $who, Organization $organization, string $today): array
    {
        return [
            'today' => $today,
            'timezone' => $organization->timezone ?: 'UTC',
            'cleaner' => $who->describeCleaner(),
            'preview' => $who->describePreview(),
            'supplies' => SupplyCatalogue::all(),
            'limits' => MediaRules::limits(),
            'photos_notice' => TaskPhotoStorage::notice(),
        ];
    }
}
