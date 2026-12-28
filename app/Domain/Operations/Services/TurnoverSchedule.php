<?php

declare(strict_types=1);

namespace App\Domain\Operations\Services;

use App\Domain\Guests\Models\Guest;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Enums\TurnoverState;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskChecklistItem;
use App\Domain\Operations\Models\TaskComment;
use App\Domain\Operations\Models\TaskMediaConversion;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Models\TurnoverReport;
use App\Domain\Operations\Models\TurnoverSupplyFlag;
use App\Domain\Operations\PhotoChecks\PhotoCheckPresenter;
use App\Domain\Operations\Support\NextArrivals;
use App\Domain\Operations\Support\TurnoverStateFilter;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationFeeClaim;
use App\Domain\Reservations\Services\ChangeConflicts;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * The host's turnover schedule: every clean tied to a departure, and every
 * re-clean, in a range of days.
 *
 * A turnover's day is its property's own calendar day, so a portfolio across
 * time zones lines up the way each place lives it. Each row says when the
 * guest leaves (a late checkout recorded on the booking included), when the
 * next one arrives (an early check-in included), the window in between, who
 * is on it, where it stands ({@see TurnoverState}, decided nowhere else), how
 * far the checklist has got and how much media came back.
 *
 * Filters run in SQL ({@see TurnoverStateFilter}); the counts behind the
 * filter chips come from one aggregate query. The list costs a fixed number
 * of queries however many turnovers it holds.
 *
 * Host-only: a cleaner never reaches this (the route asks for `tasks.view`),
 * and a member limited to some properties sees only theirs.
 */
final class TurnoverSchedule
{
    /** A window shorter than this between guests is "tight". */
    public const TIGHT_MINUTES = 240;

    /** The longest range one request may ask for. */
    public const MAX_DAYS = 62;

    /** A safety net on one answer; a range this busy is narrowed with filters. */
    private const MAX_ROWS = 1500;

    public const QUICK = ['unassigned', 'same_day', 'issues'];

    /** How a cleaner's report reads to the host. */
    private const REPORT_KINDS = [
        TurnoverReport::ISSUE => 'Issue',
        TurnoverReport::DAMAGE => 'Damage',
        TurnoverReport::LEFT_BEHIND => 'Left behind',
    ];

    public function __construct(
        private readonly AccessControl $access,
        private readonly PhotoCheckPresenter $photoChecks,
    ) {}

    /**
     * @param  array{from: CarbonImmutable, to: CarbonImmutable, property_ids?: list<string>, cleaner_ids?: list<string>, states?: list<TurnoverState>, only?: string|null}  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function list(User $user, Organization $organization, array $filters): array
    {
        $restricted = $this->access->restrictedPropertyIds($user, $organization);
        $base = $this->base($filters, $restricted);

        $counts = $this->counts(clone $base);

        $query = clone $base;
        TurnoverStateFilter::apply($query, $filters['states'] ?? []);

        match ($filters['only'] ?? null) {
            'unassigned' => $query->whereRaw(...self::sql(TurnoverStateFilter::unassigned())),
            'same_day' => $query->whereRaw(...self::sql(TurnoverStateFilter::sameDay(ReservationStatus::blockingValues()))),
            'issues' => $query->whereRaw(...self::sql(TurnoverStateFilter::issues())),
            default => null,
        };

        $tasks = $this->load($query->orderBy('tasks.scheduled_start')->orderBy('tasks.id')->limit(self::MAX_ROWS + 1))->get();
        $truncated = $tasks->count() > self::MAX_ROWS;
        $tasks = $tasks->take(self::MAX_ROWS);

        $rows = $this->rows($tasks);

        return [
            'data' => $rows,
            'meta' => [
                'from' => $filters['from']->toDateString(),
                'to' => $filters['to']->toDateString(),
                'tight_minutes' => self::TIGHT_MINUTES,
                'max_days' => self::MAX_DAYS,
                'timezones' => array_values(array_unique(array_column($rows, 'timezone'))),
                'counts' => $counts,
                'truncated' => $truncated,
                'polled_at' => now()->toIso8601String(),
            ],
        ];
    }

    /**
     * One turnover with everything the host's drawer shows: the checklist by
     * room, the media, the reports and what this person may do about it.
     *
     * @return array<string, mixed>
     */
    public function detail(Task $task, User $user, Organization $organization): array
    {
        $loaded = $this->load(Task::query()->whereKey($task->getKey()))->firstOrFail();
        $row = $this->rows(new EloquentCollection([$loaded]))[0];

        $items = $loaded->checklistItems()->withCount('photos')->get();
        $media = TaskPhoto::query()
            ->where('task_id', $loaded->getKey())
            ->with(['uploadedBy:id,first_name,last_name', 'checklistItem:id,label'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $conversions = TaskMediaConversion::query()
            ->whereIn('task_photo_id', $media->modelKeys())
            ->with(['task:id,reference,title,status', 'feeClaim:id,reservation_id,status,kind'])
            ->get()
            ->groupBy('task_photo_id');
        $reports = TaskComment::query()
            ->where('task_id', $loaded->getKey())
            ->with('user:id,first_name,last_name')
            ->orderBy('created_at')
            ->get();
        // What the cleaner sent from their portal: issue, damage and
        // left-behind reports (their media is in $media too) and supplies
        // running low. Shown to the host here, not only in their own lists.
        $cleanerReports = TurnoverReport::query()
            ->where('task_id', $loaded->getKey())
            ->with('reportedBy:id,first_name,last_name')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $supplies = TurnoverSupplyFlag::query()
            ->where('task_id', $loaded->getKey())
            ->with('flaggedBy:id,first_name,last_name')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $allows = fn (string $permission): bool => $this->access->allows($user, $permission, $organization);
        $state = $loaded->turnoverState();
        $reservation = $loaded->reservation;

        return $row + [
            'description' => $loaded->description,
            'sections' => $this->sections($items),
            'media' => $media->map(fn (TaskPhoto $photo): array => $this->media($photo, $conversions->get($photo->getKey()) ?? collect()))->values()->all(),
            'reports' => $reports->map(fn (TaskComment $comment): array => [
                'id' => $comment->getKey(),
                'body' => $comment->body,
                'author' => $comment->user?->fullName(),
                'created_at' => $comment->created_at?->toIso8601String(),
            ])->values()->all(),
            'cleaner_reports' => $cleanerReports->map(fn (TurnoverReport $report): array => [
                'id' => $report->getKey(),
                'kind' => $report->kind,
                'kind_label' => self::REPORT_KINDS[$report->kind] ?? ucfirst(str_replace('_', ' ', (string) $report->kind)),
                'severity' => $report->severity,
                'summary' => $report->summary,
                'details' => $report->details,
                'by' => $report->reportedBy?->fullName(),
                'media_ids' => $media->where('turnover_report_id', $report->getKey())->modelKeys(),
                'created_at' => $report->created_at?->toIso8601String(),
            ])->values()->all(),
            'supply_flags' => $supplies->map(fn (TurnoverSupplyFlag $flag): array => [
                'id' => $flag->getKey(),
                'item' => $flag->item,
                'label' => $flag->label(),
                'note' => $flag->note,
                'by' => $flag->flaggedBy?->fullName(),
                'created_at' => $flag->created_at?->toIso8601String(),
                'resolved_at' => $flag->resolved_at?->toIso8601String(),
            ])->values()->all(),
            'supplies_open' => $supplies->filter(fn (TurnoverSupplyFlag $flag): bool => $flag->isOpen())->count(),
            'resolved_issues' => array_values((array) ($loaded->metadata['resolved_issues'] ?? [])),
            'ready' => UnitReadiness::readyInfo($loaded),
            'photo_checks' => PhotoCheck::query()->where('task_id', $loaded->getKey())->orderByDesc('kind')->get()
                ->map(fn (PhotoCheck $check): array => $this->photoChecks->summary($check))->all(),
            'blocked_reason' => $loaded->status === TaskStatus::Blocked ? $loaded->blocked_reason : null,
            'reservation' => $reservation === null ? null : [
                'id' => $reservation->getKey(),
                'confirmation_code' => $reservation->confirmation_code,
                'is_airbnb' => $reservation->bookingChannel() === 'airbnb',
            ],
            'can' => [
                'reassign' => $allows('tasks.assign') && $loaded->status->isOpen(),
                'reclean' => $this->access->allowsAny($user, ['tasks.create', 'tasks.assign'], $organization) && $state === TurnoverState::Ready,
                'clear_issue' => $this->access->allowsAny($user, ['tasks.update', 'tasks.assign'], $organization) && $state === TurnoverState::IssueFlagged,
                'create_ticket' => $allows('tasks.create'),
                'create_claim' => $allows('reservations.update') && $reservation !== null,
                // The same rule as POST operations/supply-flags/{flag}/resolve.
                'resolve_supplies' => $allows('tasks.view'),
            ],
        ];
    }

    /**
     * The row for one turnover, as the list shows it.
     *
     * @return array<string, mixed>
     */
    public function rowFor(Task $task): array
    {
        $loaded = $this->load(Task::query()->whereKey($task->getKey()))->firstOrFail();

        return $this->rows(new EloquentCollection([$loaded]))[0];
    }

    // ------------------------------------------------------------------
    // Queries
    // ------------------------------------------------------------------

    /**
     * Turnovers in the range, at the properties this person may see, narrowed
     * by property and cleaner. The state and quick filters are not applied
     * here, so the chips can count what each one would show.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $restricted
     */
    private function base(array $filters, ?array $restricted): Builder
    {
        /** @var CarbonImmutable $from */
        $from = $filters['from'];
        /** @var CarbonImmutable $to */
        $to = $filters['to'];

        $query = Task::query()
            ->where('tasks.kind', TaskKind::Cleaning->value)
            ->where(fn (Builder $q) => $q->whereNotNull('tasks.reservation_id')->orWhereNotNull('tasks.reclean_of_id'))
            // A coarse window the index can use, wide enough for every zone;
            // the exact test is each property's own calendar day.
            ->whereBetween('tasks.scheduled_start', [
                CarbonImmutable::parse($from->toDateString(), 'UTC')->subDay(),
                CarbonImmutable::parse($to->toDateString(), 'UTC')->addDays(2),
            ])
            ->whereRaw(
                '(tasks.scheduled_start at time zone (select p.timezone from properties p where p.id = tasks.property_id))::date between ? and ?',
                [$from->toDateString(), $to->toDateString()],
            );

        if ($restricted !== null) {
            $query->whereIn('tasks.property_id', $restricted);
        }

        if (($filters['property_ids'] ?? []) !== []) {
            $query->whereIn('tasks.property_id', $filters['property_ids']);
        }

        if (($filters['cleaner_ids'] ?? []) !== []) {
            $query->whereIn('tasks.assigned_to_id', $filters['cleaner_ids']);
        }

        return $query;
    }

    /**
     * What each filter chip would show, in one query.
     *
     * @return array{total: int, states: array<string, int>, quick: array<string, int>}
     */
    private function counts(Builder $base): array
    {
        $columns = ['count(*) as total'];
        $bindings = [];

        foreach (TurnoverState::cases() as $state) {
            [$sql, $values] = TurnoverStateFilter::predicate($state);
            $columns[] = sprintf('count(*) filter (where %s) as "state_%s"', $sql, $state->value);
            array_push($bindings, ...$values);
        }

        $quick = [
            'unassigned' => TurnoverStateFilter::unassigned(),
            'same_day' => TurnoverStateFilter::sameDay(ReservationStatus::blockingValues()),
            'issues' => TurnoverStateFilter::issues(),
        ];

        foreach ($quick as $name => [$sql, $values]) {
            $columns[] = sprintf('count(*) filter (where %s) as "quick_%s"', $sql, $name);
            array_push($bindings, ...$values);
        }

        $row = (array) $base->toBase()->selectRaw(implode(', ', $columns), $bindings)->first();

        $states = [];
        foreach (TurnoverState::cases() as $state) {
            $states[$state->value] = (int) ($row['state_'.$state->value] ?? 0);
        }

        $quickCounts = [];
        foreach (array_keys($quick) as $name) {
            $quickCounts[$name] = (int) ($row['quick_'.$name] ?? 0);
        }

        return ['total' => (int) ($row['total'] ?? 0), 'states' => $states, 'quick' => $quickCounts];
    }

    private function load(Builder $query): Builder
    {
        return $query
            ->select('tasks.*')
            ->with([
                'property:id,organization_id,name,internal_name,timezone,check_in_time,check_out_time,cleaning_duration_minutes',
                'property.coverPhoto',
                'unit:id,property_id,name',
                'assignee:id,first_name,last_name',
                'team:id,organization_id,name',
                'vendor:id,organization_id,name',
                'reservation:id,organization_id,property_id,unit_id,guest_id,status,source,source_metadata,confirmation_code,check_in_date,check_out_date,check_in_time,check_out_time',
                'recleanOf:id,reference',
            ])
            ->withCount([
                'checklistItems as checklist_total',
                'checklistItems as checklist_done' => fn (Builder $q) => $q->where('status', '<>', TaskChecklistItem::PENDING),
                'photos as media_count',
            ]);
    }

    /**
     * @param  EloquentCollection<int, Task>  $tasks
     * @return list<array<string, mixed>>
     */
    private function rows(EloquentCollection $tasks): array
    {
        if ($tasks->isEmpty()) {
            return [];
        }

        $properties = $tasks->map(fn (Task $task): ?Property => $task->property)->filter()->keyBy('id');

        $departures = $tasks->map(fn (Task $task): ?Reservation => $task->reservation)->filter()->unique('id')->values()
            ->each(function (Reservation $reservation) use ($properties): void {
                $reservation->setRelation('property', $properties->get((string) $reservation->property_id));
            })
            ->filter(fn (Reservation $reservation): bool => $reservation->property !== null)
            ->values();

        $arrivals = NextArrivals::for($departures, $properties);

        // The re-clean asked of each finished clean, if one was.
        $recleans = Task::query()
            ->whereIn('reclean_of_id', $tasks->modelKeys())
            ->orderBy('created_at')
            ->get(['id', 'reference', 'reclean_of_id', 'status', 'assigned_to_id', 'team_id', 'vendor_id', 'needs_reclean_at', 'issue_flagged_at'])
            ->keyBy('reclean_of_id');

        return $tasks->map(fn (Task $task): array => $this->row(
            $task,
            $task->reservation_id === null ? null : ($arrivals[$task->reservation_id] ?? null),
            $recleans->get($task->getKey()),
        ))->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Task $task, ?Reservation $next, ?Task $reclean): array
    {
        /** @var Property $property */
        $property = $task->property;
        $zone = (string) $property->timezone;
        $departure = $task->reservation;

        $leaves = $departure?->relationLoaded('property') && $departure->property !== null ? $departure->departureMoment() : null;
        $arrives = $next?->arrivalMoment();
        $window = $leaves !== null && $arrives !== null ? (int) floor(($arrives->getTimestamp() - $leaves->getTimestamp()) / 60) : null;
        $state = $task->turnoverState();

        return [
            'id' => $task->getKey(),
            'reference' => $task->reference,
            'title' => $task->title,
            'day' => $task->scheduled_start?->setTimezone($zone)->toDateString(),
            'timezone' => $zone,
            'property' => [
                'id' => $property->getKey(),
                'name' => $property->displayName(),
                'timezone' => $zone,
                'photo_url' => $property->coverPhoto?->url(),
            ],
            'unit' => $task->unit === null ? null : ['id' => $task->unit->getKey(), 'name' => $task->unit->name],
            'reservation_id' => $task->reservation_id,
            'checkout' => $departure === null || $leaves === null ? null : [
                'date' => $departure->check_out_date->toDateString(),
                'at' => $leaves->toIso8601String(),
                'late' => self::isLater($departure->check_out_time, $property->check_out_time, '11:00'),
            ],
            'next_check_in' => $next === null ? null : [
                'reservation_id' => $next->getKey(),
                'date' => $next->check_in_date->toDateString(),
                'at' => $arrives?->toIso8601String(),
                'early' => self::isEarlier($next->check_in_time, $property->check_in_time, '15:00'),
                'guest_first_name' => self::firstName($next->guest),
            ],
            'window_minutes' => $window,
            'same_day' => $departure !== null && $next !== null && $next->check_in_date->toDateString() === $departure->check_out_date->toDateString(),
            'tight' => $window !== null && $window < self::TIGHT_MINUTES,
            'assignee' => $task->assignee === null ? null : [
                'id' => $task->assignee->getKey(),
                'name' => $task->assignee->fullName(),
                'initials' => self::initials($task->assignee),
            ],
            'team' => $task->team === null ? null : ['id' => $task->team->getKey(), 'name' => $task->team->name],
            'vendor' => $task->vendor === null ? null : ['id' => $task->vendor->getKey(), 'name' => $task->vendor->name],
            'status' => $task->status->value,
            'state' => $state->value,
            'state_label' => $state->label(),
            'state_colour' => $state->colour(),
            'checklist' => ['done' => (int) ($task->checklist_done ?? 0), 'total' => (int) ($task->checklist_total ?? 0)],
            'media_count' => (int) ($task->media_count ?? 0),
            'issue_summary' => $task->issue_summary,
            'issue_flagged_at' => $task->issue_flagged_at?->toIso8601String(),
            'timer' => [
                'scheduled_start' => $task->scheduled_start?->toIso8601String(),
                'scheduled_end' => $task->scheduled_end?->toIso8601String(),
                'due_at' => $task->due_at?->toIso8601String(),
                'estimated_minutes' => $task->estimated_minutes === null ? null : (int) $task->estimated_minutes,
                'started_at' => $task->started_at?->toIso8601String(),
                'completed_at' => $task->completed_at?->toIso8601String(),
                'actual_minutes' => $task->actual_minutes === null ? null : (int) $task->actual_minutes,
            ],
            'is_reclean' => $task->reclean_of_id !== null,
            'reclean_of' => $task->recleanOf === null ? null : ['id' => $task->recleanOf->getKey(), 'reference' => $task->recleanOf->reference],
            'reclean' => $reclean === null ? null : [
                'id' => $reclean->getKey(),
                'reference' => $reclean->reference,
                'state' => $reclean->turnoverState()->value,
                'state_label' => $reclean->turnoverState()->label(),
                'state_colour' => $reclean->turnoverState()->colour(),
            ],
        ];
    }

    /**
     * The checklist grouped by room, rooms in the order their first step
     * appears.
     *
     * @param  Collection<int, TaskChecklistItem>  $items
     * @return list<array<string, mixed>>
     */
    private function sections(Collection $items): array
    {
        $sections = [];

        foreach ($items as $item) {
            $name = trim((string) $item->section) === '' ? 'General' : (string) $item->section;
            $sections[$name] ??= ['name' => $name, 'done' => 0, 'total' => 0, 'items' => []];
            $sections[$name]['total']++;
            $sections[$name]['done'] += $item->isDone() ? 1 : 0;
            $sections[$name]['items'][] = [
                'id' => $item->getKey(),
                'label' => $item->label,
                'status' => $item->status,
                'proof' => $item->proofRequired() ?? 'none',
                'notes' => $item->notes,
                'completed_at' => $item->completed_at?->toIso8601String(),
                'media_count' => (int) ($item->photos_count ?? 0),
            ];
        }

        return array_values($sections);
    }

    /**
     * @param  Collection<int, TaskMediaConversion>  $conversions
     * @return array<string, mixed>
     */
    private function media(TaskPhoto $photo, Collection $conversions): array
    {
        $ticket = $conversions->first(fn (TaskMediaConversion $link): bool => $link->kind === TaskMediaConversion::MAINTENANCE_TICKET && $link->task !== null);
        $claim = $conversions->first(fn (TaskMediaConversion $link): bool => $link->kind === TaskMediaConversion::DAMAGE_CLAIM && $link->feeClaim !== null);

        return [
            'id' => $photo->getKey(),
            'media_type' => $photo->isVideo() ? TaskPhoto::VIDEO : TaskPhoto::IMAGE,
            'mime_type' => $photo->mime_type,
            'stage' => $photo->stage,
            'caption' => $photo->caption,
            'checklist_item_id' => $photo->checklist_item_id,
            'checklist_item_label' => $photo->checklistItem?->label,
            'uploaded_by' => $photo->uploadedBy?->fullName(),
            'created_at' => $photo->created_at?->toIso8601String(),
            'duration_seconds' => $photo->duration_seconds,
            'size_bytes' => $photo->size_bytes,
            // Read through the API with the task policy's checks; `url` is a
            // short-lived signed link where the disk can issue one.
            'href' => 'task-photos/'.$photo->getKey(),
            'url' => self::signedUrl($photo),
            'maintenance_ticket' => $ticket === null ? null : [
                'id' => $ticket->task->getKey(),
                'reference' => $ticket->task->reference,
                'title' => $ticket->task->title,
            ],
            'damage_claim' => $claim === null ? null : [
                'id' => $claim->feeClaim->getKey(),
                'reservation_id' => $claim->feeClaim->reservation_id,
                'status' => $claim->feeClaim->status,
                'status_label' => ReservationFeeClaim::STATUSES[$claim->feeClaim->status] ?? $claim->feeClaim->status,
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @param  array{0: string, 1: list<string>}  $predicate
     * @return array{0: string, 1: list<string>}
     */
    private static function sql(array $predicate): array
    {
        return ['('.$predicate[0].')', $predicate[1]];
    }

    /** Whether a booking's own time is later than the property's usual one: a late checkout. */
    private static function isLater(mixed $own, mixed $usual, string $fallback): bool
    {
        $own = ChangeConflicts::time($own);

        return $own !== null && $own > (ChangeConflicts::time($usual) ?? $fallback);
    }

    /** Whether a booking's own time is earlier than the property's usual one: an early check-in. */
    private static function isEarlier(mixed $own, mixed $usual, string $fallback): bool
    {
        $own = ChangeConflicts::time($own);

        return $own !== null && $own < (ChangeConflicts::time($usual) ?? $fallback);
    }

    private static function initials(User $user): string
    {
        $first = mb_substr(trim((string) $user->first_name), 0, 1);
        $last = mb_substr(trim((string) $user->last_name), 0, 1);

        return mb_strtoupper($first.$last) ?: '?';
    }

    private static function firstName(?Guest $guest): ?string
    {
        if ($guest === null) {
            return null;
        }

        $first = trim((string) $guest->first_name);

        if ($first === '') {
            $first = trim((string) strtok((string) $guest->display_name, " \t"));
        }

        return $first === '' || str_contains($first, '@') || preg_match('/\d/', $first) === 1 ? null : $first;
    }

    private static function signedUrl(TaskPhoto $photo): ?string
    {
        try {
            return Storage::disk($photo->disk)->temporaryUrl($photo->path, now()->addMinutes(30));
        } catch (\Throwable) {
            return null;
        }
    }
}
