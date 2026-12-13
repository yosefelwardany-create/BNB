<?php

declare(strict_types=1);

namespace App\Domain\Operations\Services;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\ChecklistTemplate;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskChecklistItem;
use App\Domain\Properties\Models\Property;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Room-by-room cleaning checklists a host keeps per property.
 *
 * An item is a step in a room (`section`) with the proof it asks for:
 * `none`, `photo`, `video` or `any` (a photo or a video). The older
 * `requires_photo` flag is kept in step for whatever still reads it: true
 * whenever some proof is asked for, since a video is task media too.
 *
 * Copying a checklist to other listings replaces each one's own checklist or
 * makes one, and never adds a second at the same property. Applying a changed
 * checklist re-issues it on that property's upcoming cleans that nobody has
 * started: never one under way, finished, with a step ticked or a photo
 * taken, because those are a record of work somebody did against the old one.
 */
final class ChecklistTemplates
{
    public const PROOFS = ['none', 'photo', 'video', 'any'];

    /**
     * Rooms a host starts from, each with the steps most turnovers need.
     *
     * @var list<array{section: string, items: list<array{label: string, proof: string}>}>
     */
    public const STARTERS = [
        ['section' => 'Kitchen', 'items' => [
            ['label' => 'Wash, dry and put away all dishes', 'proof' => 'none'],
            ['label' => 'Wipe counters, hob and splashback', 'proof' => 'none'],
            ['label' => 'Clean inside the microwave and oven door', 'proof' => 'none'],
            ['label' => 'Empty the fridge of guest food and wipe the shelves', 'proof' => 'photo'],
            ['label' => 'Empty the bins and put in fresh liners', 'proof' => 'none'],
        ]],
        ['section' => 'Bathroom', 'items' => [
            ['label' => 'Clean and disinfect toilet, sink and shower', 'proof' => 'none'],
            ['label' => 'Clear hair from drains', 'proof' => 'none'],
            ['label' => 'Polish mirrors and taps', 'proof' => 'none'],
            ['label' => 'Fresh towels and bath mat set out', 'proof' => 'photo'],
        ]],
        ['section' => 'Bedroom', 'items' => [
            ['label' => 'Strip beds and check mattress protectors', 'proof' => 'none'],
            ['label' => 'Dust surfaces and bedside lamps', 'proof' => 'none'],
            ['label' => 'Check under beds and in drawers for left items', 'proof' => 'none'],
        ]],
        ['section' => 'Living area', 'items' => [
            ['label' => 'Vacuum and mop floors', 'proof' => 'none'],
            ['label' => 'Plump cushions and fold throws', 'proof' => 'none'],
            ['label' => 'Wipe remotes, switches and door handles', 'proof' => 'none'],
        ]],
        ['section' => 'Linens', 'items' => [
            ['label' => 'Make beds with fresh linen', 'proof' => 'photo'],
            ['label' => 'Bag used linen for the laundry', 'proof' => 'none'],
        ]],
        ['section' => 'Restock', 'items' => [
            ['label' => 'Toilet paper, soap and shampoo topped up', 'proof' => 'none'],
            ['label' => 'Coffee, tea, sugar and kitchen roll topped up', 'proof' => 'none'],
            ['label' => 'Note anything running low', 'proof' => 'none'],
        ]],
        ['section' => 'Staging / Final check', 'items' => [
            ['label' => 'Lights off, windows closed, heating or AC set', 'proof' => 'none'],
            ['label' => 'Welcome items set out', 'proof' => 'photo'],
            ['label' => 'Walkthrough video of every room', 'proof' => 'video'],
            ['label' => 'Door locked and keys back where they belong', 'proof' => 'none'],
        ]],
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TaskService $tasks,
    ) {}

    /**
     * Items as they are stored: each with its room, its proof and the old
     * flag kept in step. An item that only says `requires_photo` (an older
     * client) asks for a photo.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array{section: string|null, label: string, proof: string, requires_photo: bool}>
     */
    public static function normalise(array $items): array
    {
        return array_values(array_map(static function (array $item): array {
            $proof = isset($item['proof']) && in_array($item['proof'], self::PROOFS, true)
                ? (string) $item['proof']
                : (! empty($item['requires_photo']) ? 'photo' : 'none');
            $section = isset($item['section']) ? trim((string) $item['section']) : '';

            return [
                'section' => $section === '' ? null : $section,
                'label' => trim((string) ($item['label'] ?? '')),
                'proof' => $proof,
                'requires_photo' => $proof !== 'none',
            ];
        }, $items));
    }

    /**
     * What copying a checklist to these properties does, or would do.
     *
     * @param  Collection<int, Property>  $properties
     * @return array{created: list<array{property_id: string, property_name: string, template_id: string|null}>, replaced: list<array{property_id: string, property_name: string, template_id: string|null}>, skipped: list<array{property_id: string, property_name: string, reason: string}>}
     */
    public function duplicate(ChecklistTemplate $source, Collection $properties, bool $dryRun): array
    {
        $plan = ['created' => [], 'replaced' => [], 'skipped' => []];

        $run = function () use ($source, $properties, $dryRun, &$plan): void {
            foreach ($properties as $property) {
                $entry = ['property_id' => (string) $property->getKey(), 'property_name' => $property->displayName()];

                if ($property->getKey() === $source->property_id) {
                    $plan['skipped'][] = $entry + ['reason' => 'This is the checklist being copied.'];

                    continue;
                }

                $own = $this->ownTemplate((string) $property->getKey(), (string) $source->kind)->first();

                if ($dryRun) {
                    $plan[$own === null ? 'created' : 'replaced'][] = $entry + ['template_id' => $own?->getKey()];

                    continue;
                }

                $copy = $own ?? new ChecklistTemplate([
                    'organization_id' => $source->organization_id,
                    'kind' => $source->kind,
                    'property_id' => $property->getKey(),
                ]);

                $copy->organization_id = $source->organization_id;
                $copy->fill([
                    'name' => $source->property_id === null ? $source->name : sprintf('%s checklist', $property->displayName()),
                    'description' => $source->description,
                    'items' => $source->items ?? [],
                    'is_active' => true,
                ])->save();

                $plan[$own === null ? 'created' : 'replaced'][] = $entry + ['template_id' => (string) $copy->getKey()];
            }
        };

        $dryRun ? $run() : DB::transaction($run);

        if (! $dryRun) {
            $this->audit->record(
                action: 'checklist_template.duplicated',
                subject: $source,
                newValues: [
                    'created' => array_column($plan['created'], 'property_id'),
                    'replaced' => array_column($plan['replaced'], 'property_id'),
                ],
                description: sprintf('Checklist "%s" copied to %d listing(s)', $source->name, count($plan['created']) + count($plan['replaced'])),
            );
        }

        return $plan;
    }

    /**
     * The upcoming cleans this checklist would be re-issued on: open, not
     * started, nothing ticked and no media taken yet.
     *
     * @return Builder<Task>
     */
    public function upcoming(ChecklistTemplate $template, ?array $restricted): Builder
    {
        $query = Task::query()
            ->where('kind', $template->kind)
            ->whereIn('status', [TaskStatus::Pending->value, TaskStatus::Assigned->value, TaskStatus::Accepted->value])
            ->whereNull('started_at')
            // Upcoming: from yesterday on, so this morning's not-yet-started
            // clean is still brought up to date.
            ->where(fn (Builder $q) => $q->whereNull('scheduled_start')->orWhere('scheduled_start', '>=', now()->subDay()))
            ->whereDoesntHave('checklistItems', fn (Builder $q) => $q->where('status', '<>', TaskChecklistItem::PENDING))
            ->whereDoesntHave('photos');

        if ($template->property_id !== null) {
            $query->where('property_id', $template->property_id);
        } else {
            // The general checklist is only what a property without its own uses.
            $query->whereNotIn('property_id', ChecklistTemplate::query()
                ->select('property_id')
                ->where('kind', $template->kind)
                ->where('is_active', true)
                ->whereNotNull('property_id'));
        }

        if ($restricted !== null) {
            $query->whereIn('property_id', $restricted);
        }

        return $query;
    }

    /**
     * Re-issue the checklist on those cleans. Each is locked and checked
     * again before its steps are replaced, so a clean a cleaner starts in
     * the meantime is left as it is.
     *
     * @param  list<string>|null  $restricted
     */
    public function apply(ChecklistTemplate $template, ?array $restricted): int
    {
        $ids = $this->upcoming($template, $restricted)->pluck('id')->all();
        $updated = 0;

        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $template, $restricted, &$updated): void {
                $task = $this->upcoming($template, $restricted)->whereKey($id)->lockForUpdate()->first();

                if ($task === null) {
                    return;
                }

                $task->checklistItems()->delete();
                $this->tasks->applyTemplate($task, $template);
                $updated++;
            });
        }

        $this->audit->record(
            action: 'checklist_template.applied',
            subject: $template,
            newValues: ['tasks_updated' => $updated],
            description: sprintf('Checklist "%s" re-issued on %d upcoming clean(s)', $template->name, $updated),
        );

        return $updated;
    }

    /** @return Builder<ChecklistTemplate> */
    private function ownTemplate(string $propertyId, string $kind): Builder
    {
        return ChecklistTemplate::query()
            ->where('property_id', $propertyId)
            ->where('kind', $kind)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderByDesc('updated_at');
    }
}
