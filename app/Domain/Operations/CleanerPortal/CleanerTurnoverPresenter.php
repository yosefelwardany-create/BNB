<?php

declare(strict_types=1);

namespace App\Domain\Operations\CleanerPortal;

use App\Domain\Guests\Models\Guest;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskChecklistItem;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Models\TurnoverReport;
use App\Domain\Operations\Models\TurnoverSupplyFlag;
use App\Domain\Operations\PhotoChecks\PhotoCheckPresenter;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Operations\Services\UnitReadiness;
use App\Domain\Operations\Support\HousekeepingNotes;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;

/**
 * A turnover as a cleaner reads it.
 *
 * Built field by field from an allow-list, never by serialising a model: a
 * cleaner gets the property's name, address and way in, when to be out and
 * when the next guest arrives, the guest's first name and head count, what
 * to prepare, the clean's state, timer and checklist, and their media. Never
 * a price, payout, fee or currency; never a guest's surname, email, phone or
 * booking reference; never a message, thread, owner or channel.
 */
final class CleanerTurnoverPresenter
{
    /** Read to take contact details out of the notes; never written out. */
    public const GUEST_COLUMNS = ['id', 'organization_id', 'first_name', 'last_name', 'display_name', 'email', 'phone', 'secondary_phone'];

    public function __construct(
        private readonly HousekeepingNotes $notes,
        private readonly TaskService $tasks,
        private readonly PhotoCheckPresenter $photoChecks,
    ) {}

    /** The property's own calendar day the clean belongs to. */
    public function dayOf(Task $task): ?string
    {
        if ($task->reservation !== null) {
            return $task->reservation->check_out_date->toDateString();
        }

        $at = $task->scheduled_start ?? $task->due_at;

        return $at?->setTimezone($task->property->timezone ?? 'UTC')->toDateString();
    }

    /**
     * When the unit is free, and when it must be ready.
     *
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null}
     */
    public function windowOf(Task $task, ?Reservation $arrival): array
    {
        $from = $task->reservation !== null && $task->property !== null
            ? $task->reservation->departureMoment()
            : $task->scheduled_start;

        $until = $arrival?->arrivalMoment() ?? $task->due_at;

        return [$from, $until];
    }

    /**
     * @param  list<array{label: string, code: string, valid_from: string|null, valid_until: string|null}>  $codes
     * @param  array{open_supply_flags: int, reports: int}  $counts
     * @return array<string, mixed>
     */
    public function card(Task $task, CleanerPerspective $who, ?Reservation $arrival, array $codes, array $counts, bool $detailed): array
    {
        /** @var Property $property */
        $property = $task->property;
        $departure = $task->reservation;
        $timezone = $property->timezone ?: 'UTC';
        [$leavesAt, $deadline] = $this->windowOf($task, $arrival);
        $arrivesAt = $arrival?->arrivalMoment();
        $estimate = (int) ($task->estimated_minutes ?: ($property->cleaning_duration_minutes ?: 120));
        $window = $leavesAt !== null && $deadline !== null ? (int) floor(($deadline->getTimestamp() - $leavesAt->getTimestamp()) / 60) : null;
        $date = $this->dayOf($task);
        $state = $task->turnoverState();
        $items = $task->checklistItems;
        $ready = UnitReadiness::readyInfo($task);

        $card = [
            'id' => (string) $task->getKey(),
            'reference' => $task->reference,
            'kind' => $task->kind->value,
            'date' => $date,
            'timezone' => $timezone,
            'is_today' => $date === $property->localNow()->toDateString(),
            'property' => [
                'id' => (string) $property->getKey(),
                'name' => $property->displayName(),
                'address' => self::address($property),
                'map_url' => self::mapUrl($property),
            ],
            'unit' => $task->unit === null ? null : ['id' => (string) $task->unit->getKey(), 'name' => $task->unit->name],
            'access' => [
                'notes' => self::text($property->cleaner_access_notes),
                'codes' => $codes,
            ],
            'checkout' => [
                'at' => $leavesAt?->toIso8601String(),
                'late' => $departure !== null && $departure->check_out_time !== null
                    && self::clock($departure->check_out_time, '11:00') > self::clock($property->check_out_time, '11:00'),
                'guest_first_name' => self::firstName($departure?->guest),
                'guests' => $departure === null ? null : ($departure->guestCounts()['total'] ?? null),
            ],
            'next_check_in' => $arrival === null ? null : [
                'at' => $arrivesAt?->toIso8601String(),
                'date' => $arrival->check_in_date->toDateString(),
                'early' => $arrival->check_in_time !== null
                    && self::clock($arrival->check_in_time, '15:00') < self::clock($property->check_in_time, '15:00'),
                'same_day' => $departure !== null && $arrival->check_in_date->toDateString() === $departure->check_out_date->toDateString(),
                'guest_first_name' => self::firstName($arrival->guest),
                'guests' => $arrival->guestCounts()['total'] ?? null,
                'nights' => (int) $arrival->nights,
            ],
            'window' => [
                'from' => $leavesAt?->toIso8601String(),
                'until' => $deadline?->toIso8601String(),
                'minutes' => $window,
                'estimated_minutes' => $estimate,
                'tight' => $window !== null && $window < $estimate,
            ],
            'prep_notes' => [
                ...($departure === null ? [] : $this->notes->for($departure, 'departure')),
                ...($arrival === null ? [] : $this->notes->for($arrival, 'arrival')),
            ],
            'state' => $state->value,
            'state_label' => $state->label(),
            'state_colour' => $state->colour(),
            'timer' => [
                'started_at' => $task->started_at?->toIso8601String(),
                'completed_at' => $task->completed_at?->toIso8601String(),
                'elapsed_minutes' => $task->started_at === null ? null
                    : max(0, (int) floor((($task->completed_at ?? CarbonImmutable::now())->getTimestamp() - $task->started_at->getTimestamp()) / 60)),
                'estimated_minutes' => $estimate,
            ],
            'checklist' => [
                'done' => $items->filter(fn (TaskChecklistItem $item): bool => $item->isDone())->count(),
                'total' => $items->count(),
            ],
            'counts' => [
                'media' => (int) ($task->photos_count ?? ($task->relationLoaded('photos') ? $task->photos->count() : 0)),
                'open_supply_flags' => $counts['open_supply_flags'],
                'reports' => $counts['reports'],
            ],
            'issue' => $task->issue_flagged_at === null ? null : [
                'flagged_at' => $task->issue_flagged_at->toIso8601String(),
                'summary' => $task->issue_summary,
            ],
            'ready' => $ready === null ? null : [
                'at' => $ready['at'],
                'by_name' => $ready['by_name'],
                'photos' => $ready['photos'],
                'videos' => $ready['videos'],
                'note' => $ready['note'],
            ],
            'actions' => $this->actions($task, $ready !== null),
        ];

        if ($detailed) {
            $card = array_replace($card, $this->details($task, $who));
        }

        return $card;
    }

    /**
     * @return array{accept: bool, start: bool, mark_ready: bool}
     */
    private function actions(Task $task, bool $ready): array
    {
        $status = $task->status;

        return [
            'accept' => $status === TaskStatus::Assigned || ($status === TaskStatus::Pending && $task->isAssigned()),
            'start' => in_array($status, [TaskStatus::Pending, TaskStatus::Assigned, TaskStatus::Accepted], true),
            'mark_ready' => ! $ready && $status === TaskStatus::InProgress && $task->kind->blocksArrival(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function details(Task $task, CleanerPerspective $who): array
    {
        $mine = $who->cleaner?->getKey();
        $open = $task->status->isOpen();
        $media = $task->photos;

        $sections = [];

        foreach ($task->checklistItems as $item) {
            $name = self::text($item->section) ?? 'Checklist';
            $sections[$name] ??= ['name' => $name, 'items' => []];
            $sections[$name]['items'][] = $this->item($item, $media->where('checklist_item_id', $item->getKey())->values()->all(), $mine, $open);
        }

        $flags = TurnoverSupplyFlag::query()->where('task_id', $task->getKey())->with('media')->orderBy('created_at')->get();
        $reports = TurnoverReport::query()->where('task_id', $task->getKey())->with('media')->orderBy('created_at')->get();

        return [
            'checklist' => [
                'done' => $task->checklistItems->filter(fn (TaskChecklistItem $item): bool => $item->isDone())->count(),
                'total' => $task->checklistItems->count(),
                'sections' => array_values($sections),
            ],
            'media' => $media->map(fn (TaskPhoto $photo): array => $this->media($photo, $mine, $open))->values()->all(),
            'supply_flags' => $flags->map(fn (TurnoverSupplyFlag $flag): array => $this->supplyFlag($flag, $mine, $open))->values()->all(),
            'reports' => $reports->map(fn (TurnoverReport $report): array => $this->report($report, $mine, $open))->values()->all(),
            'blockers' => $this->tasks->completionBlockers($task),
            'photo_check' => $this->photoChecks->forCleaner($task),
            'limits' => MediaRules::limits(),
        ];
    }

    /**
     * @param  list<TaskPhoto>  $media
     * @return array<string, mixed>
     */
    public function item(TaskChecklistItem $item, array $media, ?string $mine, bool $open): array
    {
        $proof = $item->proofRequired();

        $met = match ($proof) {
            null => true,
            TaskChecklistItem::PROOF_PHOTO => collect($media)->contains(fn (TaskPhoto $photo): bool => ! $photo->isVideo()),
            TaskChecklistItem::PROOF_VIDEO => collect($media)->contains(fn (TaskPhoto $photo): bool => $photo->isVideo()),
            default => $media !== [],
        };

        return [
            'id' => (string) $item->getKey(),
            'label' => $item->label,
            'section' => $item->section,
            'status' => $item->status,
            'note' => $item->notes,
            'proof' => $proof,
            'proof_met' => $met,
            'media' => array_map(fn (TaskPhoto $photo): array => $this->media($photo, $mine, $open), $media),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function media(TaskPhoto $photo, ?string $mine, bool $open): array
    {
        $isMine = $mine !== null && $photo->uploaded_by_id === $mine;

        return [
            'id' => (string) $photo->getKey(),
            'type' => $photo->isVideo() ? TaskPhoto::VIDEO : TaskPhoto::IMAGE,
            'stage' => $photo->stage,
            'checklist_item_id' => $photo->checklist_item_id,
            'report_id' => $photo->turnover_report_id,
            'supply_flag_id' => $photo->supply_flag_id,
            'caption' => $photo->caption,
            'mime_type' => $photo->mime_type,
            'size_bytes' => $photo->size_bytes,
            'duration_seconds' => $photo->duration_seconds,
            'url' => $photo->url(),
            'poster_url' => $photo->posterUrl(),
            'created_at' => $photo->created_at?->toIso8601String(),
            'mine' => $isMine,
            'can_delete' => $isMine && $open,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function supplyFlag(TurnoverSupplyFlag $flag, ?string $mine, bool $open): array
    {
        return [
            'id' => (string) $flag->getKey(),
            'item' => $flag->item,
            'label' => $flag->label(),
            'note' => $flag->note,
            'flagged_at' => $flag->created_at?->toIso8601String(),
            'resolved_at' => $flag->resolved_at?->toIso8601String(),
            'mine' => $mine !== null && $flag->flagged_by_id === $mine,
            'media' => $flag->media->map(fn (TaskPhoto $photo): array => $this->media($photo, $mine, $open))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function report(TurnoverReport $report, ?string $mine, bool $open): array
    {
        return [
            'id' => (string) $report->getKey(),
            'kind' => $report->kind,
            'kind_label' => TurnoverReport::kindLabel($report->kind),
            'severity' => $report->severity,
            'summary' => $report->summary,
            'details' => $report->details,
            'created_at' => $report->created_at?->toIso8601String(),
            'mine' => $mine !== null && $report->reported_by_id === $mine,
            'media' => $report->media->map(fn (TaskPhoto $photo): array => $this->media($photo, $mine, $open))->values()->all(),
        ];
    }

    // ------------------------------------------------------------------

    /** "12 Rua Inventada, 1100-000 Lisbon, PT": what a satnav needs. */
    public static function address(Property $property): ?string
    {
        $locality = trim(implode(' ', array_filter([$property->postal_code, $property->city], self::filled(...))));

        $parts = array_values(array_filter([
            $property->address_line_1,
            $property->address_line_2,
            $locality,
            $property->state,
            $property->country_code,
        ], self::filled(...)));

        return $parts === [] ? null : implode(', ', array_map('trim', $parts));
    }

    /** A maps search for the address, or the pin where only that is known. */
    public static function mapUrl(Property $property): ?string
    {
        $address = self::address($property);

        if ($address !== null) {
            return 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($address);
        }

        if ($property->latitude !== null && $property->longitude !== null) {
            return sprintf('https://www.google.com/maps/search/?api=1&query=%s,%s', $property->latitude, $property->longitude);
        }

        return null;
    }

    /** The guest's first name, and nothing that could be an address or a number. */
    public static function firstName(?Guest $guest): ?string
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

    private static function text(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    private static function filled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
