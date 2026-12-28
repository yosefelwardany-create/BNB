<?php

declare(strict_types=1);

namespace App\Domain\Operations\PhotoChecks;

use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\PhotoFinding;
use App\Domain\Operations\Models\PhotoStandard;
use App\Domain\Operations\Models\Task;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\Unit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every apartment somebody may see, with where its photo checks stand: the
 * supervisor's list, and the operations team's board.
 *
 * A fixed number of queries however many apartments there are.
 */
final class PhotoCheckPlaces
{
    /** Cleans due up to here are "now"; later ones are another day's work. */
    private const SOON_DAYS = 1;

    public function __construct(private readonly PhotoCheckPresenter $present) {}

    /**
     * @param  list<string>|null  $allowed  property ids, null for all
     * @return list<array<string, mixed>>
     */
    public function list(?array $allowed): array
    {
        $properties = Property::query()->visibleTo($allowed)->operational()
            ->with(['units' => fn ($query) => $query->select(['id', 'organization_id', 'property_id', 'name'])->orderBy('name')])
            ->get(['id', 'organization_id', 'name', 'internal_name', 'timezone', 'status']);
        $ids = $properties->modelKeys();

        if ($ids === []) {
            return [];
        }

        $standards = PhotoStandard::query()->whereIn('property_id', $ids)
            ->withCount(['angles', 'readyAngles'])->get();

        $cleans = Task::query()
            ->whereIn('property_id', $ids)
            ->where('kind', TaskKind::Cleaning->value)
            ->whereNotIn('status', [TaskStatus::Completed->value, TaskStatus::Cancelled->value])
            ->where(fn ($query) => $query->whereNull('scheduled_start')->orWhere('scheduled_start', '<=', now()->addDays(self::SOON_DAYS)))
            ->with('assignee:id,first_name,last_name')
            // The one nearest to now: not tomorrow's, nor one forgotten weeks ago.
            ->orderByRaw('abs(extract(epoch from scheduled_start - ?::timestamptz)) nulls last', [now()->toIso8601String()])->orderByDesc('id')
            ->get(['id', 'organization_id', 'property_id', 'unit_id', 'reference', 'status', 'kind', 'scheduled_start', 'due_at', 'assigned_to_id']);

        $latest = $this->latestChecks($ids);
        $ofCleans = PhotoCheck::query()->whereIn('task_id', $cleans->modelKeys())->get()->groupBy('task_id');

        $damage = DB::table('photo_findings')->join('photo_checks', 'photo_checks.id', '=', 'photo_findings.photo_check_id')
            ->whereIn('photo_findings.property_id', $ids)
            ->where('photo_findings.kind', PhotoFinding::DAMAGE)
            ->where('photo_findings.status', PhotoFinding::OPEN)
            ->groupBy('photo_findings.property_id', 'photo_checks.unit_id')
            ->get(['photo_findings.property_id', 'photo_checks.unit_id', DB::raw('count(*) as open')]);

        $places = [];

        foreach ($properties as $property) {
            $several = $property->units->count() > 1;

            foreach ($several ? $property->units : [null] as $unit) {
                /** @var Unit|null $unit */
                $here = fn (Collection $rows): Collection => $rows->filter(fn (object $row): bool => $row->property_id === $property->getKey()
                    && ($unit === null || $row->unit_id === $unit->getKey()));

                $standard = $standards->first(fn (PhotoStandard $s): bool => $s->property_id === $property->getKey() && $s->unit_id === $unit?->getKey())
                    ?? $standards->first(fn (PhotoStandard $s): bool => $s->property_id === $property->getKey() && $s->unit_id === null);
                $clean = $here($cleans)->first();
                $checks = $here($latest);

                $places[] = [
                    'key' => $property->getKey().($unit === null ? '' : ':'.$unit->getKey()),
                    'property_id' => $property->getKey(),
                    'unit_id' => $unit?->getKey(),
                    'name' => $property->displayName(),
                    'unit_name' => $unit?->name,
                    'standard' => $standard === null ? null : [
                        'id' => $standard->getKey(),
                        'is_active' => $standard->is_active,
                        'angles' => (int) $standard->angles_count,
                        'ready_angles' => (int) $standard->ready_angles_count,
                    ],
                    'clean' => $clean === null ? null : [
                        'id' => $clean->getKey(),
                        'reference' => $clean->reference,
                        'status' => $clean->status->value,
                        'status_label' => $clean->status->label(),
                        'scheduled_start' => $clean->scheduled_start?->toIso8601String(),
                        'due_at' => $clean->due_at?->toIso8601String(),
                        'assignee' => $clean->assignee?->fullName(),
                        'checks' => ($ofCleans->get($clean->getKey()) ?? collect())
                            ->mapWithKeys(fn (PhotoCheck $check): array => [$check->kind => $this->present->summary($check)])->all() ?: null,
                    ],
                    'last_cleaning' => ($check = $checks->firstWhere('kind', PhotoCheck::CLEANING)) === null ? null : $this->present->summary($check),
                    'last_checkout' => ($check = $checks->firstWhere('kind', PhotoCheck::CHECKOUT)) === null ? null : $this->present->summary($check),
                    'open_damage' => (int) $here($damage)->sum('open'),
                ];
            }
        }

        usort($places, fn (array $a, array $b): int => strnatcasecmp($a['name'].' '.$a['unit_name'], $b['name'].' '.$b['unit_name']));

        return $places;
    }

    /**
     * The newest check of each kind in each apartment.
     *
     * @param  list<string>  $propertyIds
     * @return Collection<int, PhotoCheck>
     */
    private function latestChecks(array $propertyIds): Collection
    {
        return PhotoCheck::query()
            ->select('photo_checks.*')
            ->distinct(['property_id', 'unit_id', 'kind'])
            ->whereIn('property_id', $propertyIds)
            ->orderBy('property_id')->orderBy('unit_id')->orderBy('kind')->orderByDesc('id')
            ->get()
            // A property seen as one apartment may have checks with and without its unit.
            ->sortByDesc(fn (PhotoCheck $check): string => (string) $check->getKey())
            ->values();
    }
}
