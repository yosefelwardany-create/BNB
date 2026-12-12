<?php

declare(strict_types=1);

namespace App\Domain\Operations\Services;

use App\Domain\Guests\Models\Guest;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskChecklistItem;
use App\Domain\Operations\Support\HousekeepingNotes;
use App\Domain\Operations\Support\TaskPhotoStorage;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationRevision;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A day's turnovers, one card per departure: who leaves and when, who comes
 * next and when, what changed, what housekeeping must know, and the clean
 * itself.
 *
 * "Today" is each property's own day. A portfolio across time zones has
 * several todays at once, and a cleaner in Auckland starting work must not be
 * shown Lisbon's yesterday. A named date is that calendar date everywhere.
 *
 * Who sees what follows the task policy, expressed once more as a query (see
 * {@see Task::scopeVisibleTo()}): somebody holding `tasks.view` sees every
 * departure at the properties they may see, with or without a clean; somebody
 * holding only `tasks.view_own` sees the departures whose clean was given to
 * them or to a crew they are in, and nothing else.
 *
 * The list costs a fixed number of queries however many turnovers there are.
 */
final class TodayTurnovers
{
    /** How far back a booking change is still news on the card. */
    private const RECENT_HOURS = 72;

    public function __construct(
        private readonly AccessControl $access,
        private readonly HousekeepingNotes $notes,
        private readonly UnitReadiness $readiness,
    ) {}

    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function list(User $user, Organization $organization, ?string $date = null, int $offset = 0): array
    {
        $seesAll = $this->access->allows($user, 'tasks.view', $organization);
        $restricted = $this->access->restrictedPropertyIds($user, $organization);
        $mayComplete = $this->access->allows($user, 'tasks.complete', $organization);

        $properties = Property::query()
            ->visibleTo($restricted)
            ->get(['id', 'organization_id', 'name', 'internal_name', 'timezone', 'check_in_time', 'check_out_time', 'cleaning_duration_minutes'])
            ->keyBy('id');

        /** @var array<string, string> $dayOf the day asked for, in each property's own calendar */
        $dayOf = $properties
            ->map(fn (Property $property): string => $date ?? $property->localNow()->addDays($offset)->toDateString())
            ->all();

        $days = array_values(array_unique($dayOf));
        sort($days);

        $meta = [
            'date' => $date,
            'offset' => $date === null ? $offset : null,
            'dates' => $days,
            'sees_all' => $seesAll,
            'photos_notice' => TaskPhotoStorage::notice(),
        ];

        if ($days === []) {
            return ['data' => [], 'meta' => $meta + ['timezones' => []]];
        }

        $departures = Reservation::query()
            ->blocking()
            ->when($restricted !== null, fn ($query) => $query->whereIn('property_id', $restricted))
            ->whereIn('check_out_date', $days)
            ->with(['guest' => fn ($query) => $query->select(self::guestColumns()), 'unit:id,property_id,name'])
            ->get()
            ->filter(fn (Reservation $reservation): bool => isset($dayOf[$reservation->property_id])
                && $reservation->check_out_date->toDateString() === $dayOf[$reservation->property_id])
            ->each(fn (Reservation $reservation) => $reservation->setRelation('property', $properties[$reservation->property_id]))
            ->values();

        $tasks = $departures->isEmpty() ? collect() : $this->turnoverTasks($departures, $user, $organization, $seesAll, $restricted);

        // Somebody with only their own rota sees only the departures they
        // were given a clean for.
        if (! $seesAll) {
            $departures = $departures->filter(fn (Reservation $reservation): bool => $tasks->has($reservation->getKey()))->values();
        }

        if ($departures->isEmpty()) {
            return ['data' => [], 'meta' => $meta + ['timezones' => []]];
        }

        // A photo only for the properties on the list, in one query.
        (new EloquentCollection($departures->map(fn (Reservation $r): Property => $r->property)->unique(fn (Property $p): string => $p->getKey())->values()->all()))
            ->load('coverPhoto');

        $arrivals = $this->nextArrivals($departures, $properties);
        $changes = $this->recentChanges([
            ...$departures->modelKeys(),
            ...collect($arrivals)->filter()->map(fn (Reservation $r): string => $r->getKey())->values()->all(),
        ]);

        $cards = $departures
            ->map(fn (Reservation $departure): array => $this->card(
                $departure,
                $arrivals[$departure->getKey()] ?? null,
                $tasks->get($departure->getKey()),
                $changes,
                $mayComplete,
            ))
            ->sortBy(fn (array $card): string => $card['departure']['at'].' '.$card['property']['name'])
            ->values()
            ->all();

        return [
            'data' => $cards,
            'meta' => $meta + ['timezones' => array_values(array_unique(array_column($cards, 'timezone')))],
        ];
    }

    // ------------------------------------------------------------------
    // Queries
    // ------------------------------------------------------------------

    /**
     * The clean for each departure, keyed by its reservation: the one the
     * scheduler made for it when there is one, else any other cleaning task on
     * the booking that has not been called off.
     *
     * @param  Collection<int, Reservation>  $departures
     * @param  list<string>|null  $restricted
     * @return Collection<string, Task>
     */
    private function turnoverTasks(Collection $departures, User $user, Organization $organization, bool $seesAll, ?array $restricted): Collection
    {
        return Task::query()
            ->whereIn('reservation_id', $departures->modelKeys())
            ->where('kind', TaskKind::Cleaning->value)
            ->visibleTo($user->getKey(), $seesAll, $seesAll ? [] : $this->teamIds($user, $organization), $restricted)
            ->with(['assignee:id,first_name,last_name', 'team:id,organization_id,name', 'checklistItems'])
            ->withCount('photos')
            ->get()
            ->groupBy('reservation_id')
            ->map(fn (Collection $candidates, string $reservationId): Task => $candidates
                ->sortBy(fn (Task $task): int => match (true) {
                    $task->generation_key === 'turnover:'.$reservationId && $task->status !== TaskStatus::Cancelled => 0,
                    $task->status !== TaskStatus::Cancelled => 1,
                    default => 2,
                })
                ->first());
    }

    /**
     * The crews somebody belongs to, which is what makes a crew's clean theirs.
     *
     * @return list<string>
     */
    private function teamIds(User $user, Organization $organization): array
    {
        return $user->memberships()
            ->where('organization_id', $organization->getKey())
            ->with('teams:id')
            ->get()
            ->flatMap(fn ($membership): array => $membership->teams->pluck('id')->all())
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The next stay in the same space after each departure, in one query for
     * the lot: the same rule the turnover scheduler uses to decide a clean is
     * urgent (same property, same unit when the departure had one, a stay that
     * holds the dates, arriving on or after the departure day).
     *
     * @param  Collection<int, Reservation>  $departures
     * @param  Collection<string, Property>  $properties
     * @return array<string, Reservation|null>
     */
    private function nextArrivals(Collection $departures, Collection $properties): array
    {
        $ids = $departures->modelKeys();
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

        $nextIds = array_values(array_unique(array_map(static fn (object $row): string => (string) $row->next_id, $pairs)));

        $next = $nextIds === []
            ? collect()
            : Reservation::query()
                ->whereKey($nextIds)
                ->with(['guest' => fn ($query) => $query->select(self::guestColumns())])
                ->get()
                ->each(function (Reservation $reservation) use ($properties): void {
                    if (isset($properties[$reservation->property_id])) {
                        $reservation->setRelation('property', $properties[$reservation->property_id]);
                    }
                })
                ->keyBy('id');

        $result = [];

        foreach ($pairs as $row) {
            $arrival = $next->get((string) $row->next_id);

            if ($arrival !== null && $arrival->relationLoaded('property')) {
                $result[(string) $row->departure_id] = $arrival;
            }
        }

        return $result;
    }

    /**
     * Booking changes recorded lately, newest first, by reservation.
     *
     * @param  list<string>  $reservationIds
     * @return Collection<string, Collection<int, ReservationRevision>>
     */
    private function recentChanges(array $reservationIds): Collection
    {
        $since = now()->subHours(self::RECENT_HOURS);

        return ReservationRevision::query()
            ->whereIn('reservation_id', array_values(array_unique($reservationIds)))
            ->whereIn('kind', [ReservationRevision::MODIFIED, ReservationRevision::BOOKED])
            ->where(fn ($query) => $query->where('changed_at', '>=', $since)
                ->orWhere(fn ($q) => $q->whereNull('changed_at')->where('created_at', '>=', $since)))
            ->orderByDesc('changed_at')
            ->orderByDesc('created_at')
            ->get()
            ->groupBy('reservation_id');
    }

    // ------------------------------------------------------------------
    // The card
    // ------------------------------------------------------------------

    /**
     * @param  Collection<string, Collection<int, ReservationRevision>>  $changes
     * @return array<string, mixed>
     */
    private function card(Reservation $departure, ?Reservation $arrival, ?Task $task, Collection $changes, bool $mayComplete): array
    {
        /** @var Property $property */
        $property = $departure->property;
        $leavesAt = $departure->departureMoment();
        $arrivesAt = $arrival?->arrivalMoment();

        $estimate = (int) ($task?->estimated_minutes ?: ($property->cleaning_duration_minutes ?: 120));
        $window = $arrivesAt === null ? null : (int) floor(($arrivesAt->getTimestamp() - $leavesAt->getTimestamp()) / 60);

        return [
            'id' => $departure->getKey(),
            'date' => $departure->check_out_date->toDateString(),
            'timezone' => $property->timezone,
            'property' => [
                'id' => $property->getKey(),
                'name' => $property->displayName(),
                'photo_url' => $property->coverPhoto?->url(),
            ],
            'unit' => $departure->unit === null ? null : [
                'id' => $departure->unit->getKey(),
                'name' => $departure->unit->name,
            ],
            'departure' => [
                'reservation_id' => $departure->getKey(),
                'guest_first_name' => self::firstName($departure->guest),
                'guests' => $departure->guestCounts()['total'] ?? null,
                'at' => $leavesAt->toIso8601String(),
                'late_checkout' => $departure->check_out_time !== null
                    && self::clock($departure->check_out_time, '11:00') > self::clock($property->check_out_time, '11:00'),
                'checked_out' => $departure->status === ReservationStatus::CheckedOut,
            ],
            'next_arrival' => $arrival === null ? null : [
                'reservation_id' => $arrival->getKey(),
                'guest_first_name' => self::firstName($arrival->guest),
                'guests' => $arrival->guestCounts()['total'] ?? null,
                'nights' => (int) $arrival->nights,
                'date' => $arrival->check_in_date->toDateString(),
                'at' => $arrivesAt?->toIso8601String(),
                'same_day' => $arrival->check_in_date->toDateString() === $departure->check_out_date->toDateString(),
                'early_check_in' => $arrival->check_in_time !== null
                    && self::clock($arrival->check_in_time, '15:00') < self::clock($property->check_in_time, '15:00'),
            ],
            'window' => [
                'from' => $leavesAt->toIso8601String(),
                'until' => $arrivesAt?->toIso8601String(),
                'minutes' => $window,
                'estimated_minutes' => $estimate,
                'too_short' => $window !== null && $window < $estimate,
            ],
            'changes' => [
                ...$this->describeChanges($changes->get($departure->getKey()), 'departure', $property),
                ...($arrival === null ? [] : $this->describeChanges($changes->get($arrival->getKey()), 'arrival', $property)),
            ],
            'notes' => [
                ...$this->notes->for($departure, 'departure'),
                ...($arrival === null ? [] : $this->notes->for($arrival, 'arrival')),
            ],
            'task' => $task === null ? null : $this->taskSummary($task, $mayComplete),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function taskSummary(Task $task, bool $mayComplete): array
    {
        $items = $task->checklistItems;
        $refusal = $this->readiness->refusal($task);
        $ready = UnitReadiness::readyInfo($task);

        $cannot = match (true) {
            $ready !== null => null,
            $refusal !== null => $refusal['message'],
            ! $mayComplete => 'You can see this clean but not complete it.',
            default => null,
        };

        return [
            'id' => $task->getKey(),
            'reference' => $task->reference,
            'kind' => $task->kind->value,
            'status' => $task->status->value,
            'status_label' => $task->status->label(),
            'status_colour' => $task->status->colour(),
            'assignee' => $task->assignee === null ? null : [
                'id' => $task->assignee->getKey(),
                'name' => $task->assignee->fullName(),
            ],
            'team' => $task->team === null ? null : [
                'id' => $task->team->getKey(),
                'name' => $task->team->name,
            ],
            'estimated_minutes' => $task->estimated_minutes,
            'scheduled_start' => $task->scheduled_start?->toIso8601String(),
            'due_at' => $task->due_at?->toIso8601String(),
            'checklist' => [
                'total' => $items->count(),
                'done' => $items->filter(fn (TaskChecklistItem $item): bool => $item->isDone())->count(),
            ],
            'checklist_items' => $items->map(fn (TaskChecklistItem $item): array => [
                'id' => $item->getKey(),
                'label' => $item->label,
                'section' => $item->section,
                'status' => $item->status,
                'requires_photo' => (bool) $item->requires_photo,
            ])->values()->all(),
            'photos' => (int) ($task->photos_count ?? 0),
            'ready' => $ready,
            'can_mark_ready' => $ready === null && $cannot === null,
            'cannot_mark_ready_reason' => $cannot,
        ];
    }

    /**
     * What a booking change means for the clean, in a few words: "Extended by
     * 1 night", "Arrives 1 day earlier", "Guests 2 → 3". A change only to the
     * price is not housekeeping's business and is left off.
     *
     * @param  Collection<int, ReservationRevision>|null  $revisions
     * @return list<array{reservation_id: string, which: string, summary: string, changed_at: string|null, today: bool}>
     */
    private function describeChanges(?Collection $revisions, string $which, Property $property): array
    {
        if ($revisions === null) {
            return [];
        }

        $today = $property->localNow()->toDateString();
        $described = [];

        foreach ($revisions as $revision) {
            $summary = self::summarise($revision);

            if ($summary === null) {
                continue;
            }

            $at = $revision->changed_at ?? ($revision->created_at === null ? null : CarbonImmutable::parse($revision->created_at));

            $described[] = [
                'reservation_id' => $revision->reservation_id,
                'which' => $which,
                'summary' => $summary,
                'changed_at' => $at?->toIso8601String(),
                'today' => $at !== null && $at->setTimezone($property->timezone)->toDateString() === $today,
            ];
        }

        return $described;
    }

    public static function summarise(ReservationRevision $revision): ?string
    {
        if ($revision->kind === ReservationRevision::BOOKED) {
            return 'New booking';
        }

        $parts = [];
        [$oldIn, $oldOut, $newIn, $newOut] = [$revision->old_check_in, $revision->old_check_out, $revision->new_check_in, $revision->new_check_out];

        if ($oldIn !== null && $oldOut !== null && $newIn !== null && $newOut !== null
            && (! $oldIn->equalTo($newIn) || ! $oldOut->equalTo($newOut))) {
            $inShift = (int) $oldIn->diffInDays($newIn, false);
            $outShift = (int) $oldOut->diffInDays($newOut, false);

            $parts[] = match (true) {
                $inShift === 0 && $outShift > 0 => sprintf('Extended by %s', self::count($outShift, 'night')),
                $inShift === 0 && $outShift < 0 => sprintf('Shortened by %s, leaves earlier', self::count(-$outShift, 'night')),
                $outShift === 0 && $inShift < 0 => sprintf('Arrives %s earlier', self::count(-$inShift, 'day')),
                $outShift === 0 && $inShift > 0 => sprintf('Arrives %s later', self::count($inShift, 'day')),
                $inShift === $outShift => sprintf('Moved %s %s', self::count(abs($inShift), 'day'), $inShift > 0 ? 'later' : 'earlier'),
                default => 'Dates changed',
            };
        }

        if ($revision->old_guests !== null && $revision->new_guests !== null && $revision->old_guests !== $revision->new_guests) {
            $parts[] = sprintf('Guests %d → %d', $revision->old_guests, $revision->new_guests);
        }

        // Times are written by whoever records an agreed early check-in or
        // late checkout; the card's flags show the new time itself.
        $meta = (array) ($revision->metadata ?? []);
        foreach (['check_in_time' => 'Check-in time changed', 'check_out_time' => 'Check-out time changed'] as $key => $words) {
            $old = $meta['old_'.$key] ?? null;
            $new = $meta['new_'.$key] ?? null;

            if (($old !== null || $new !== null) && $old !== $new) {
                $parts[] = $words;
            }
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Only what the card and the note redaction need. Contact details are read
     * so they can be taken out of the notes, and never written to the card.
     *
     * @return list<string>
     */
    private static function guestColumns(): array
    {
        return ['id', 'organization_id', 'first_name', 'last_name', 'display_name', 'email', 'phone', 'secondary_phone'];
    }

    /** The guest's first name, and nothing that could be an address or a number. */
    private static function firstName(?Guest $guest): ?string
    {
        if ($guest === null) {
            return null;
        }

        $first = trim((string) $guest->first_name);

        if ($first === '') {
            $first = trim((string) strtok((string) $guest->display_name, " \t"));
        }

        if ($first === '' || str_contains($first, '@') || preg_match('/\d/', $first) === 1) {
            return null;
        }

        return $first;
    }

    /** "13:00" from a time column, whatever shape the driver gave it. */
    private static function clock(mixed $value, string $fallback): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('H:i');
        }

        $text = trim((string) ($value ?? ''));

        return preg_match('/^(\d{1,2}):(\d{2})/', $text, $match) === 1
            ? sprintf('%02d:%s', (int) $match[1], $match[2])
            : $fallback;
    }

    private static function count(int $number, string $unit): string
    {
        return sprintf('%d %s', $number, $number === 1 ? $unit : $unit.'s');
    }
}
