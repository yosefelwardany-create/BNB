<?php

declare(strict_types=1);

namespace App\Domain\Operations\Board;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskPriority;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Exceptions\InvalidTaskTransitionException;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskAgent;
use App\Domain\Operations\Models\TaskChange;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Platform\Services\SequenceGenerator;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every change to a card on the Operations board goes through here, whoever
 * makes it, and each one is written down: who, what it was before and after,
 * why, and where it came from. That record is what lets a person check a bot's
 * work and take any one change back.
 *
 * A person's changes go through the task services they always went through,
 * with everything that comes with them (completing a task checks its
 * checklist and tells the rest of the product it is done). A bot's changes are
 * quieter on purpose: they write the board and its history and nothing else,
 * so no automation, webhook or notice fires because a bot tidied a card. The
 * bots never send anything to anybody.
 */
final class CardActions
{
    /** The work stamps a move replaces, kept so an undo can put them back. */
    private const LIFECYCLE = ['accepted_at', 'started_at', 'completed_at', 'blocked_reason', 'actual_minutes'];

    /** What a person may change on a card through the board, besides its column, labels and deadline. */
    public const EDITABLE = ['title', 'description', 'priority', 'property_id', 'kind'];

    public const GENERATED_BY = 'operations_bot';

    public function __construct(
        private readonly TaskService $tasks,
        private readonly SequenceGenerator $sequences,
        private readonly AuditLogger $audit,
    ) {}

    // ------------------------------------------------------------------
    // Creating
    // ------------------------------------------------------------------

    /**
     * Add a card.
     *
     * @param  array{title: string, property: Property, kind?: TaskKind|string|null, description?: string|null, priority?: TaskPriority|string|null, due_at?: DateTimeInterface|null, labels?: list<string>, reservation_id?: string|null, unit_id?: string|null, generation_key?: string|null, metadata?: array<string, mixed>, column?: BoardColumn|null}  $attributes
     */
    public function create(array $attributes, Actor $actor, ?string $reason = null, ?CardSource $source = null, ?string $rule = null): Task
    {
        $property = $attributes['property'];
        $kind = $attributes['kind'] ?? TaskKind::Custom;
        $kind = $kind instanceof TaskKind ? $kind : (TaskKind::tryFrom((string) $kind) ?? TaskKind::Custom);
        $priority = $attributes['priority'] ?? null;
        $priority = $priority instanceof TaskPriority ? $priority : TaskPriority::tryFrom((string) $priority);
        $labels = Labels::normalise($attributes['labels'] ?? []);
        $dueAt = self::instant($attributes['due_at'] ?? null);

        $fields = [
            'kind' => $kind,
            'title' => Str::limit(trim($attributes['title']), 250, ''),
            'description' => $attributes['description'] ?? null,
            'property' => $property,
            'priority' => $priority ?? $kind->defaultPriority(),
            'due_at' => $dueAt,
            'labels' => $labels,
            'reservation_id' => $attributes['reservation_id'] ?? null,
            'unit_id' => $attributes['unit_id'] ?? null,
            'metadata' => $attributes['metadata'] ?? null,
        ];

        $task = $actor->isAgent()
            ? $this->insertForBot($fields + ['generation_key' => $attributes['generation_key'] ?? null])
            : $this->tasks->create(array_filter($fields, static fn ($value): bool => $value !== null));

        if ($actor->isAgent() && $actor->agent !== null) {
            $this->linkAgent($task, $actor->agent);
        }

        $column = $attributes['column'] ?? BoardColumn::Todo;

        if ($column === BoardColumn::InProgress || $column === BoardColumn::Blocked) {
            $task = $this->tasks->transitionTo(
                $task,
                $column === BoardColumn::InProgress ? TaskStatus::InProgress : TaskStatus::Blocked,
                $column === BoardColumn::Blocked ? $this->blockedReason($actor, $reason) : null,
            );
        }

        $after = array_filter([
            'column' => BoardColumn::of($task->status)?->value,
            'title' => $task->title,
            'priority' => $task->priority->value,
            'labels' => $labels === [] ? null : Labels::sorted($labels),
            'due_at' => self::iso($task->due_at),
            'responsible_agents' => $actor->isAgent() ? $this->agentIds($task) : null,
        ], static fn ($value): bool => $value !== null);

        $this->record($task, $actor, TaskChange::CREATED, sprintf('Added to %s', BoardColumn::of($task->status)?->label() ?? 'the board'),
            reason: $reason, before: null, after: $after, source: $source, rule: $rule, meta: ['added' => $labels]);

        return $task;
    }

    /**
     * A bot's card: written straight to the board, with no event fired, so no
     * automation or webhook acts on it. Same reference series as any task.
     *
     * @param  array<string, mixed>  $fields
     */
    private function insertForBot(array $fields): Task
    {
        /** @var Property $property */
        $property = $fields['property'];
        /** @var TaskKind $kind */
        $kind = $fields['kind'];
        /** @var TaskPriority $priority */
        $priority = $fields['priority'];

        $task = new Task;
        $task->fill([
            'title' => $fields['title'],
            'description' => $fields['description'],
            'reservation_id' => $fields['reservation_id'],
            'unit_id' => $fields['unit_id'],
            'due_at' => $fields['due_at'],
            'labels' => $fields['labels'],
            'metadata' => $fields['metadata'],
            'generated_by' => self::GENERATED_BY,
            'generation_key' => $fields['generation_key'],
        ]);
        $task->organization_id = $property->organization_id;
        $task->property_id = $property->getKey();
        $task->kind = $kind;
        $task->priority = $priority;
        $task->currency = $property->currency;
        $task->billable_to = $kind->defaultBillableTo();
        $task->reference = $this->sequences->next(
            (string) $property->organization_id,
            SequenceGenerator::TASK.':'.$kind->value,
            strtoupper(substr($kind->value, 0, 3)),
            5,
        );

        if ($kind === TaskKind::Maintenance) {
            $task->sla_due_at = now()->addHours($priority->slaHours());
        }

        $task->save();

        return $task;
    }

    // ------------------------------------------------------------------
    // Moving
    // ------------------------------------------------------------------

    /**
     * Move a card to another column, through the task's own lifecycle.
     *
     * @throws CardMoveRefused
     */
    public function move(Task $task, BoardColumn $to, Actor $actor, ?string $reason = null, ?CardSource $source = null, ?string $rule = null): Task
    {
        $from = BoardColumn::of($task->status);

        if ($from === $to) {
            return $task;
        }

        if ($from === null) {
            throw new CardMoveRefused('A cancelled task is not on the board.');
        }

        if ($from === BoardColumn::Done) {
            throw new CardMoveRefused('A finished card stays in Done. Add a new card for more work.');
        }

        if ($from === BoardColumn::InProgress && $to === BoardColumn::Todo) {
            throw new CardMoveRefused('Work under way does not go back to To do. Move it to Blocked if it is waiting on something.');
        }

        $beforeStatus = $task->status;
        $lifecycle = $this->lifecycle($task);

        if ($to === BoardColumn::Done) {
            $blockers = $this->tasks->completionBlockers($task);

            if ($blockers !== []) {
                throw new CardMoveRefused('This card cannot be done yet.', $blockers);
            }

            $task = $actor->isAgent()
                ? $this->completeForBot($task, $actor, $reason)
                : $this->tasks->complete($task);
        } else {
            $target = match ($to) {
                BoardColumn::InProgress => TaskStatus::InProgress,
                BoardColumn::Blocked => TaskStatus::Blocked,
                default => $task->isAssigned() ? TaskStatus::Assigned : TaskStatus::Pending,
            };

            try {
                $task = $this->tasks->transitionTo(
                    $task,
                    $target,
                    $target === TaskStatus::Blocked ? $this->blockedReason($actor, $reason) : null,
                );
            } catch (InvalidTaskTransitionException $exception) {
                throw new CardMoveRefused($exception->getMessage());
            }
        }

        $this->record($task, $actor, TaskChange::MOVED, sprintf('Moved to %s', $to->label()),
            reason: $reason,
            before: ['column' => $from->value, 'status' => $beforeStatus->value],
            after: ['column' => $to->value, 'status' => $task->status->value],
            source: $source, rule: $rule,
            meta: ['lifecycle' => $lifecycle],
        );

        return $task;
    }

    /** A bot finishing its own card: the record and the audit entry, no event. */
    private function completeForBot(Task $task, Actor $actor, ?string $reason): Task
    {
        $task->status = TaskStatus::Completed;
        $task->completed_at = now();
        $task->started_at ??= $task->completed_at;
        $task->actual_minutes ??= $task->durationMinutes() ?? $task->estimated_minutes;
        $task->save();

        $this->audit->record(
            action: 'task.completed',
            subject: $task,
            newValues: ['status' => TaskStatus::Completed->value],
            description: sprintf('Moved to Done by %s on the Operations board.%s', $actor->name, $reason === null ? '' : ' '.$reason),
        );

        return $task;
    }

    private function blockedReason(Actor $actor, ?string $reason): string
    {
        return Str::limit($reason ?? sprintf('Moved to Blocked by %s on the Operations board.', $actor->name), 500, '');
    }

    /**
     * @return array<string, mixed>
     */
    private function lifecycle(Task $task): array
    {
        $stamps = [];

        foreach (self::LIFECYCLE as $field) {
            $value = $task->getAttribute($field);
            $stamps[$field] = $value instanceof DateTimeInterface ? self::iso($value) : $value;
        }

        return $stamps;
    }

    // ------------------------------------------------------------------
    // Labels and deadlines
    // ------------------------------------------------------------------

    /**
     * @param  iterable<mixed>  $labels
     */
    public function setLabels(Task $task, iterable $labels, Actor $actor, ?string $reason = null, ?CardSource $source = null, ?string $rule = null): Task
    {
        $before = Labels::normalise($task->labelList());
        $after = Labels::normalise($labels);

        if (Labels::sorted($before) === Labels::sorted($after)) {
            return $task;
        }

        $task->labels = $after;
        $task->save();

        $this->record($task, $actor, TaskChange::LABELS_CHANGED, Labels::describeChange($before, $after),
            reason: $reason,
            before: ['labels' => Labels::sorted($before)],
            after: ['labels' => Labels::sorted($after)],
            source: $source, rule: $rule,
            meta: ['added' => array_values(array_diff($after, $before)), 'removed' => array_values(array_diff($before, $after))],
        );

        return $task;
    }

    /**
     * @param  list<string>  $labels
     */
    public function addLabels(Task $task, array $labels, Actor $actor, ?string $reason = null, ?CardSource $source = null, ?string $rule = null): Task
    {
        return $this->setLabels($task, [...$task->labelList(), ...$labels], $actor, $reason, $source, $rule);
    }

    /**
     * @param  list<string>  $labels
     */
    public function removeLabels(Task $task, array $labels, Actor $actor, ?string $reason = null, ?CardSource $source = null, ?string $rule = null): Task
    {
        $drop = Labels::normalise($labels);

        return $this->setLabels(
            $task,
            array_values(array_filter(Labels::normalise($task->labelList()), static fn (string $label): bool => ! in_array($label, $drop, true))),
            $actor, $reason, $source, $rule,
        );
    }

    public function setDeadline(Task $task, ?DateTimeInterface $dueAt, Actor $actor, ?string $reason = null, ?CardSource $source = null, ?string $rule = null): Task
    {
        $before = self::iso($task->due_at);
        $after = self::iso($dueAt);

        if (self::sameInstant($before, $after)) {
            return $task;
        }

        $task->due_at = $after === null ? null : CarbonImmutable::parse($after);
        $task->save();

        [$action, $summary] = match (true) {
            $before === null => [TaskChange::DEADLINE_SET, 'Deadline set to '.$this->local($task, $after)],
            $after === null => [TaskChange::DEADLINE_CLEARED, 'Deadline cleared'],
            default => [TaskChange::DEADLINE_CHANGED, 'Deadline moved to '.$this->local($task, $after)],
        };

        $this->record($task, $actor, $action, $summary,
            reason: $reason, before: ['due_at' => $before], after: ['due_at' => $after], source: $source, rule: $rule);

        return $task;
    }

    // ------------------------------------------------------------------
    // Other fields
    // ------------------------------------------------------------------

    /**
     * Change a card's title, notes, priority, kind or property.
     *
     * @param  array<string, mixed>  $changes
     */
    public function update(Task $task, array $changes, Actor $actor, ?string $reason = null, ?CardSource $source = null, ?string $rule = null): Task
    {
        $before = [];
        $after = [];

        foreach (self::EDITABLE as $field) {
            if (! array_key_exists($field, $changes)) {
                continue;
            }

            $current = $this->comparable($task, $field);
            $wanted = $this->normaliseField($field, $changes[$field]);

            if ($current !== $wanted) {
                $before[$field] = $current;
                $after[$field] = $wanted;
            }
        }

        if ($after === []) {
            return $task;
        }

        // A card moved to another property is that property's agent's to
        // look after, not the old one's.
        if (array_key_exists('property_id', $after)) {
            $agents = $this->agentIds($task);
            $kept = array_values(array_filter($agents, static fn (string $id): bool => $id === $after['property_id']));

            if ($kept !== $agents) {
                $before['responsible_agents'] = $agents;
                $after['responsible_agents'] = $kept;
            }
        }

        $this->apply($task, $after);

        $this->record($task, $actor, TaskChange::UPDATED, $this->describeUpdate($task, $after),
            reason: $reason, before: $before, after: $after, source: $source, rule: $rule);

        return $task;
    }

    // ------------------------------------------------------------------
    // Removing and restoring
    // ------------------------------------------------------------------

    /**
     * Take a card off the board. Not cancelled and not deleted: hidden until
     * somebody restores it, with everything on it kept.
     */
    public function remove(Task $task, Actor $actor, ?string $reason = null, ?CardSource $source = null, ?string $rule = null): Task
    {
        if ($task->isRemoved()) {
            return $task;
        }

        $at = $this->takeOff($task, $actor);

        $this->record($task, $actor, TaskChange::REMOVED, 'Removed from the board',
            reason: $reason, before: ['removed_at' => null], after: ['removed_at' => $at], source: $source, rule: $rule);

        return $task;
    }

    public function restore(Task $task, Actor $actor, ?string $reason = null, ?CardSource $source = null, ?string $rule = null): Task
    {
        if (! $task->isRemoved()) {
            return $task;
        }

        $at = self::iso($task->removed_at);
        $this->putBack($task);

        $this->record($task, $actor, TaskChange::RESTORED, 'Restored to the board',
            reason: $reason, before: ['removed_at' => $at], after: ['removed_at' => null], source: $source, rule: $rule);

        return $task;
    }

    private function takeOff(Task $task, Actor $actor): string
    {
        $at = CarbonImmutable::now()->startOfSecond();
        $task->forceFill(['removed_at' => $at, 'removed_by' => $actor->stamp()])->save();

        return (string) self::iso($at);
    }

    private function putBack(Task $task): void
    {
        $task->forceFill(['removed_at' => null, 'removed_by' => null])->save();
    }

    // ------------------------------------------------------------------
    // Responsible agents
    // ------------------------------------------------------------------

    /**
     * Make a property's agent responsible for a card. False when it already was.
     */
    public function attachAgent(Task $task, Property $agent, Actor $actor, ?string $reason = null, ?CardSource $source = null, ?string $rule = null): bool
    {
        $before = $this->agentIds($task);

        if (in_array($agent->getKey(), $before, true)) {
            return false;
        }

        if (! $this->linkAgent($task, $agent)) {
            return false;
        }

        $after = $this->agentIds($task);
        $summary = $actor->isAgent() && $actor->id === $agent->getKey()
            ? sprintf('%s took this card on', $actor->name)
            : sprintf('%s is now looking after this card', AgentRefs::actorName($agent));

        $this->record($task, $actor, TaskChange::UPDATED, $summary,
            reason: $reason, before: ['responsible_agents' => $before], after: ['responsible_agents' => $after], source: $source, rule: $rule);

        return true;
    }

    private function linkAgent(Task $task, Property $agent): bool
    {
        if (TaskAgent::query()->where('task_id', $task->getKey())->where('property_id', $agent->getKey())->exists()) {
            return false;
        }

        try {
            DB::transaction(fn () => TaskAgent::query()->create([
                'organization_id' => $task->organization_id,
                'task_id' => $task->getKey(),
                'property_id' => $agent->getKey(),
            ]));
        } catch (QueryException $exception) {
            if (in_array($exception->getCode(), ['23505', '23000'], true)) {
                return false;
            }

            throw $exception;
        }

        $task->unsetRelation('responsibleAgents');

        return true;
    }

    /**
     * @param  list<string>  $wanted
     */
    private function syncAgents(Task $task, array $wanted): void
    {
        TaskAgent::query()->where('task_id', $task->getKey())->whereNotIn('property_id', $wanted ?: [''])->delete();

        foreach ($wanted as $propertyId) {
            $property = Property::query()->withTrashed()->find($propertyId);

            if ($property !== null) {
                $this->linkAgent($task, $property);
            }
        }

        $task->unsetRelation('responsibleAgents');
    }

    /**
     * @return list<string>
     */
    public function agentIds(Task $task): array
    {
        $ids = TaskAgent::query()->where('task_id', $task->getKey())->pluck('property_id')->map(fn ($id): string => (string) $id)->all();
        sort($ids);

        return array_values($ids);
    }

    // ------------------------------------------------------------------
    // Undo
    // ------------------------------------------------------------------

    /**
     * Take one change back. Recorded as a change of its own ("undone").
     *
     * @throws ChangeCannotBeUndone
     */
    public function undo(TaskChange $change, User $user): Task
    {
        return DB::transaction(function () use ($change, $user): Task {
            /** @var TaskChange $change */
            $change = TaskChange::query()->lockForUpdate()->findOrFail($change->getKey());
            /** @var Task $task */
            $task = Task::includingRemoved()->lockForUpdate()->findOrFail($change->task_id);

            $blocker = $this->undoBlocker($change, $task);

            if ($blocker !== null) {
                throw new ChangeCannotBeUndone($blocker);
            }

            $actor = Actor::user($user);
            [$before, $after, $meta] = $this->reverse($change, $task, $actor);

            $change->forceFill(['undone_at' => now(), 'undone_by_id' => $user->getKey()])->save();

            $this->record($task, $actor, TaskChange::UNDONE, 'Undid: '.Str::limit($change->summary, 400, ''),
                reason: null, before: $before, after: $after, source: CardSource::fromArray([
                    'type' => $change->source_type,
                    'id' => $change->source_id,
                    'label' => $change->source_label,
                    'url' => $change->source_url,
                ]), rule: null, meta: $meta, undoes: $change->getKey());

            return $task;
        });
    }

    public function canUndo(TaskChange $change, Task $task): bool
    {
        return $this->undoBlocker($change, $task) === null;
    }

    /**
     * Why a change cannot be taken back now, or null when it can.
     */
    public function undoBlocker(TaskChange $change, Task $task): ?string
    {
        if ($change->isUndone()) {
            return 'This change was undone already.';
        }

        if ($change->action === TaskChange::UNDONE) {
            return 'An undo cannot itself be undone. Make the change again instead.';
        }

        if ($task->isRemoved() && $change->action !== TaskChange::REMOVED) {
            return 'This card has been removed. Restore it first.';
        }

        $after = $change->after ?? [];

        return match ($change->action) {
            TaskChange::CREATED, TaskChange::RESTORED => null,
            TaskChange::REMOVED => ! $task->isRemoved()
                ? 'The card is back on the board already.'
                : (self::sameInstant(self::iso($task->removed_at), $after['removed_at'] ?? null) ? null : 'The card was removed again since.'),
            TaskChange::MOVED => $task->status->value === ($after['status'] ?? null) ? null : 'The card has moved since.',
            TaskChange::LABELS_CHANGED => $this->labelsStillAsLeft($change, $task) ? null : 'Those labels have changed since.',
            TaskChange::DEADLINE_SET, TaskChange::DEADLINE_CHANGED, TaskChange::DEADLINE_CLEARED => self::sameInstant(self::iso($task->due_at), $after['due_at'] ?? null)
                ? null
                : 'The deadline has changed since.',
            TaskChange::UPDATED => $this->fieldsStillAsLeft($change, $task) ? null : 'This has been changed again since.',
            default => 'This change cannot be undone.',
        };
    }

    private function labelsStillAsLeft(TaskChange $change, Task $task): bool
    {
        $current = Labels::normalise($task->labelList());
        $meta = $change->meta ?? [];

        foreach ((array) ($meta['added'] ?? []) as $label) {
            if (! in_array($label, $current, true)) {
                return false;
            }
        }

        foreach ((array) ($meta['removed'] ?? []) as $label) {
            if (in_array($label, $current, true)) {
                return false;
            }
        }

        return true;
    }

    private function fieldsStillAsLeft(TaskChange $change, Task $task): bool
    {
        foreach (($change->after ?? []) as $field => $value) {
            if ($this->comparable($task, (string) $field) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Put the card back the way the change found it.
     *
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null, 2: array<string, mixed>|null}
     */
    private function reverse(TaskChange $change, Task $task, Actor $actor): array
    {
        $before = $change->before ?? [];

        switch ($change->action) {
            case TaskChange::CREATED:
            case TaskChange::RESTORED:
                $at = $this->takeOff($task, $actor);

                return [['removed_at' => null], ['removed_at' => $at], null];

            case TaskChange::REMOVED:
                $at = self::iso($task->removed_at);
                $this->putBack($task);

                return [['removed_at' => $at], ['removed_at' => null], null];

            case TaskChange::MOVED:
                $from = ['column' => BoardColumn::of($task->status)?->value, 'status' => $task->status->value];
                $this->restoreStatus($task, (string) $before['status'], (array) (($change->meta ?? [])['lifecycle'] ?? []), $actor);

                return [$from, ['column' => BoardColumn::of($task->status)?->value, 'status' => $task->status->value], null];

            case TaskChange::LABELS_CHANGED:
                $meta = $change->meta ?? [];
                $added = (array) ($meta['added'] ?? []);
                $removed = (array) ($meta['removed'] ?? []);
                $current = Labels::normalise($task->labelList());
                $next = Labels::normalise([
                    ...array_values(array_filter($current, static fn (string $label): bool => ! in_array($label, $added, true))),
                    ...$removed,
                ]);
                $task->labels = $next;
                $task->save();

                return [
                    ['labels' => Labels::sorted($current)],
                    ['labels' => Labels::sorted($next)],
                    ['added' => array_values(array_diff($next, $current)), 'removed' => array_values(array_diff($current, $next))],
                ];

            case TaskChange::DEADLINE_SET:
            case TaskChange::DEADLINE_CHANGED:
            case TaskChange::DEADLINE_CLEARED:
                $current = self::iso($task->due_at);
                $restored = $before['due_at'] ?? null;
                $task->due_at = $restored === null ? null : CarbonImmutable::parse((string) $restored);
                $task->save();

                return [['due_at' => $current], ['due_at' => self::iso($task->due_at)], null];

            case TaskChange::UPDATED:
                $now = [];

                foreach (array_keys($before) as $field) {
                    $now[$field] = $this->comparable($task, (string) $field);
                }

                $this->apply($task, $before);

                return [$now, $before, null];
        }

        throw new ChangeCannotBeUndone('This change cannot be undone.');
    }

    /**
     * @param  array<string, mixed>  $lifecycle
     */
    private function restoreStatus(Task $task, string $status, array $lifecycle, Actor $actor): void
    {
        $from = $task->status;
        $task->status = TaskStatus::from($status);

        foreach (self::LIFECYCLE as $field) {
            if (array_key_exists($field, $lifecycle)) {
                $task->setAttribute($field, $lifecycle[$field]);
            }
        }

        $task->save();

        $this->audit->record(
            action: 'task.status_changed',
            subject: $task,
            oldValues: ['status' => $from->value],
            newValues: ['status' => $status],
            description: sprintf('Move undone by %s on the Operations board.', $actor->name),
        );
    }

    // ------------------------------------------------------------------
    // Who decided last
    // ------------------------------------------------------------------

    /**
     * Whether the last word on a field of this card was a person's: they set
     * it, changed it, or undid a bot's change to it. The bots leave such a
     * field alone from then on.
     */
    public function personDecided(Task $task, string $field): bool
    {
        foreach ($this->standingChanges($task) as $change) {
            // Moving a card to another property takes the old property's bot
            // off it as a consequence; nobody decided about the bots.
            if ($field === 'responsible_agents' && array_key_exists('property_id', $change->after ?? [])) {
                continue;
            }

            if (array_key_exists($field, $change->before ?? []) || array_key_exists($field, $change->after ?? [])) {
                return $change->actor_type === TaskChange::ACTOR_USER;
            }
        }

        return false;
    }

    /** The same, for one label: a person who removed "overdue" is not overruled. */
    public function personDecidedLabel(Task $task, string $label): bool
    {
        foreach ($this->standingChanges($task) as $change) {
            $meta = $change->meta ?? [];

            if (in_array($label, (array) ($meta['added'] ?? []), true) || in_array($label, (array) ($meta['removed'] ?? []), true)) {
                return $change->actor_type === TaskChange::ACTOR_USER;
            }
        }

        return false;
    }

    /** Whether a person took back one of the bots' changes of this kind on this card. */
    public function botChangeUndone(Task $task, string $action): bool
    {
        return TaskChange::query()
            ->where('task_id', $task->getKey())
            ->where('actor_type', TaskChange::ACTOR_AGENT)
            ->where('action', $action)
            ->whereNotNull('undone_at')
            ->exists();
    }

    /**
     * @return Collection<int, TaskChange>
     */
    private function standingChanges(Task $task): Collection
    {
        return TaskChange::query()
            ->where('task_id', $task->getKey())
            ->whereNull('undone_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'actor_type', 'action', 'before', 'after', 'meta', 'created_at']);
    }

    // ------------------------------------------------------------------
    // Reading a card's fields the way changes record them
    // ------------------------------------------------------------------

    public function comparable(Task $task, string $field): mixed
    {
        return match ($field) {
            'title' => $task->title,
            'description' => $task->description,
            'priority' => $task->priority->value,
            'kind' => $task->kind->value,
            'property_id' => $task->property_id,
            'status' => $task->status->value,
            'column' => BoardColumn::of($task->status)?->value,
            'labels' => Labels::sorted($task->labelList()),
            'due_at' => self::iso($task->due_at),
            'removed_at' => self::iso($task->removed_at),
            'responsible_agents' => $this->agentIds($task),
            default => $task->getAttribute($field),
        };
    }

    private function normaliseField(string $field, mixed $value): mixed
    {
        return match ($field) {
            'title' => Str::limit(trim((string) $value), 250, ''),
            'description' => $value === null || trim((string) $value) === '' ? null : (string) $value,
            'priority' => $value instanceof TaskPriority ? $value->value : (string) $value,
            'kind' => $value instanceof TaskKind ? $value->value : (string) $value,
            'property_id' => $value === null ? null : (string) $value,
            default => $value,
        };
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function apply(Task $task, array $values): void
    {
        foreach ($values as $field => $value) {
            match ($field) {
                'title' => $task->title = (string) $value,
                'description' => $task->description = $value,
                'priority' => $task->priority = TaskPriority::from((string) $value),
                'kind' => $task->kind = TaskKind::from((string) $value),
                'property_id' => $task->property_id = $value,
                default => null,
            };
        }

        $task->save();

        if (array_key_exists('responsible_agents', $values)) {
            $this->syncAgents($task, array_values(array_map('strval', (array) $values['responsible_agents'])));
        }

        if (array_key_exists('property_id', $values)) {
            $task->unsetRelation('property');
        }
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function describeUpdate(Task $task, array $after): string
    {
        $parts = [];

        foreach ($after as $field => $value) {
            $parts[] = match ($field) {
                'title' => sprintf('Renamed to "%s"', Str::limit((string) $value, 80)),
                'description' => $value === null ? 'Notes cleared' : 'Notes changed',
                'priority' => sprintf('Priority set to %s', TaskPriority::from((string) $value)->label()),
                'kind' => sprintf('Kind set to %s', TaskKind::from((string) $value)->label()),
                'property_id' => sprintf('Moved to %s', $value === null ? 'no property' : (Property::query()->find($value)?->displayName() ?? 'another property')),
                default => null,
            };
        }

        $parts = array_values(array_filter($parts));

        return $parts === [] ? 'Card updated' : implode('; ', $parts);
    }

    // ------------------------------------------------------------------
    // Writing the record
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<string, mixed>|null  $meta
     */
    public function record(
        Task $task,
        Actor $actor,
        string $action,
        string $summary,
        ?string $reason = null,
        ?array $before = null,
        ?array $after = null,
        ?CardSource $source = null,
        ?string $rule = null,
        ?array $meta = null,
        ?string $undoes = null,
    ): TaskChange {
        return TaskChange::query()->create([
            'organization_id' => $task->organization_id,
            'task_id' => $task->getKey(),
            'actor_type' => $actor->type,
            'actor_id' => $actor->id,
            'actor_name' => Str::limit($actor->name, 250, ''),
            'action' => $action,
            'rule' => $actor->isAgent() ? $rule : null,
            'summary' => Str::limit($summary, 495),
            'reason' => $reason,
            'before' => $before,
            'after' => $after,
            'meta' => $meta,
            'source_type' => $source?->type,
            'source_id' => $source?->id,
            'source_label' => $source === null ? null : Str::limit($source->label, 250, ''),
            'source_url' => $source?->url,
            'undoes_change_id' => $undoes,
        ]);
    }

    // ------------------------------------------------------------------
    // Instants
    // ------------------------------------------------------------------

    /** The form a moment is stored in on a change: UTC, to the second. */
    public static function iso(?DateTimeInterface $at): ?string
    {
        if ($at === null) {
            return null;
        }

        return CarbonImmutable::instance($at)->utc()->startOfSecond()->format('Y-m-d\TH:i:sP');
    }

    public static function instant(?DateTimeInterface $at): ?CarbonImmutable
    {
        return $at === null ? null : CarbonImmutable::instance($at)->utc()->startOfSecond();
    }

    /** Two stored moments are the same when they are within a second of each other. */
    public static function sameInstant(?string $a, ?string $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return abs(CarbonImmutable::parse($a)->getTimestamp() - CarbonImmutable::parse($b)->getTimestamp()) <= 1;
    }

    private function local(Task $task, string $iso): string
    {
        $task->loadMissing('property');
        $zone = $task->property?->timezone ?: 'UTC';

        return CarbonImmutable::parse($iso)->setTimezone($zone)->format('D j M, H:i');
    }
}
