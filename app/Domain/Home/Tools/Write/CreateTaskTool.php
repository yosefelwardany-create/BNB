<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Write;

use App\Domain\Home\Data\ActionDraft;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\TargetDraft;
use App\Domain\Home\Data\TargetOutcome;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskPriority;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** One task, or the same task at each property that was picked. */
class CreateTaskTool extends Changes
{
    public function __construct(private readonly TaskService $tasks) {}

    public static function key(): string
    {
        return 'create_task';
    }

    public function describe(): string
    {
        return 'Create a task, such as a repair or a clean';
    }

    public function permissions(): array
    {
        return ['tasks.create'];
    }

    public function arguments(): array
    {
        return [
            'title' => ['required', 'string', 'min:2', 'max:255'],
            'kind' => ['sometimes', Rule::in(array_column(TaskKind::cases(), 'value'))],
            'priority' => ['sometimes', Rule::in(array_column(TaskPriority::cases(), 'value'))],
            'due' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    public function prepare(HomeContext $context, array $arguments): ActionDraft
    {
        if ($context->properties->isEmpty()) {
            $this->refuse('Say which property the task is for.');
        }

        $kind = TaskKind::from($arguments['kind'] ?? TaskKind::Custom->value);
        $due = isset($arguments['due']) ? CarbonImmutable::parse($arguments['due']) : null;
        $many = $context->properties->count() > 1;

        return new ActionDraft(
            title: 'New task: '.$arguments['title'],
            effect: sprintf(
                'Creates %s: “%s”%s%s. Nobody is assigned yet, and no guest hears about it.',
                $many ? 'one task at each of '.$context->properties->count().' properties' : 'one task at '.$context->properties->first()->displayName(),
                $arguments['title'],
                $kind === TaskKind::Custom ? '' : ', as '.lcfirst($kind->label()),
                $due === null ? '' : ', due '.Words::date($due),
            ),
            consequence: HomeAction::RECORD,
            targets: $context->properties->map(fn (Property $property): TargetDraft => new TargetDraft(
                $property,
                HomeActionTarget::READY,
                null,
                $this->state('task', 'One new task'),
            ))->values()->all(),
            confirmLabel: $many ? 'Create '.$context->properties->count().' tasks' : 'Create the task',
            arguments: $arguments,
        );
    }

    public function run(HomeAction $action, HomeActionTarget $target, User $user): TargetOutcome
    {
        $property = Property::query()->findOrFail($target->property_id);

        if (! Gate::forUser($user)->allows('create', Task::class)) {
            return TargetOutcome::failed('You are not allowed to create tasks.', again: false);
        }

        $due = isset($action->arguments['due']) ? CarbonImmutable::parse($action->arguments['due'].' 17:00', $property->localNow()->getTimezone())->utc() : null;
        $task = $this->tasks->create([
            'property' => $property,
            'title' => $action->arguments['title'],
            'kind' => $action->arguments['kind'] ?? TaskKind::Custom->value,
            'due_at' => $due,
        ] + array_filter(['priority' => $action->arguments['priority'] ?? null]));

        return TargetOutcome::done('Created as '.$task->reference.'.', ['task_id' => $task->getKey(), 'kind' => $task->kind->value]);
    }

    public function undoNote(HomeAction $action): ?string
    {
        return 'A task can be cancelled on its own page.';
    }

    public function after(HomeAction $action): array
    {
        $links = $action->targets
            ->filter(fn (HomeActionTarget $target): bool => isset($target->result['task_id']))
            ->take(4)
            ->map(fn (HomeActionTarget $target): array => Blocks::link(
                'Open the task at '.$target->property_name,
                ($target->result['kind'] ?? null) === TaskKind::Cleaning->value ? '/turnovers?task='.$target->result['task_id'] : '/operations?card='.$target->result['task_id'],
            ))->values()->all();

        return $links === [] ? [] : [Blocks::buttons($links)];
    }
}
