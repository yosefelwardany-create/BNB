<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Models\Task;
use Illuminate\Validation\Rule;

/** Open work, overdue first: everything, or one kind such as cleaning. */
class TasksTool extends Looks
{
    public static function key(): string
    {
        return 'open_tasks';
    }

    public function describe(): string
    {
        return 'Open tasks and cleans, overdue first';
    }

    public function permissions(): array
    {
        return ['tasks.view|tasks.view_own'];
    }

    public function arguments(): array
    {
        return ['kind' => ['sometimes', 'nullable', Rule::in(array_column(TaskKind::cases(), 'value'))]];
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $teams = $context->user->memberships()->where('organization_id', $context->organization->getKey())
            ->with('teams:id')->get()
            ->flatMap(fn ($membership): array => $membership->teams->pluck('id')->all())->unique()->values()->all();

        $query = Task::query()
            ->visibleTo($context->user->getKey(), $context->can('tasks.view'), $teams, $context->ids())
            ->open()
            ->when($arguments['kind'] ?? null, fn ($tasks, string $kind) => $tasks->where('kind', $kind));

        $total = (clone $query)->count();
        $overdue = (clone $query)->overdue()->count();
        $tasks = $query->with('assignee')->orderByRaw('due_at ASC NULLS LAST')->orderBy('id')->limit(15)->get();
        $noun = ($arguments['kind'] ?? null) === TaskKind::Cleaning->value ? ['clean', 'cleans'] : ['task', 'tasks'];

        return new HomeAnswer(
            $total === 0
                ? "There are no open {$noun[1]}."
                : Words::count($total, $noun[0], $noun[1]).' open'.($overdue === 0 ? ', none overdue.' : ", {$overdue} overdue."),
            [
                ...($tasks->isEmpty() ? [] : [Blocks::records($total > $tasks->count() ? 'The first '.$tasks->count() : null, $tasks->map(fn (Task $task): array => Blocks::record(
                    title: $task->title,
                    subtitle: $this->line($task->status->label(), $task->assignee?->fullName() ?? 'Nobody assigned'),
                    meta: $this->line(
                        $task->reference,
                        $this->place($context, $task->property_id),
                        $task->due_at === null ? null : 'due '.Words::until($task->due_at),
                    ),
                    tone: $task->due_at?->isPast() ? 'warning' : 'neutral',
                    propertyId: $task->property_id,
                    buttons: [Blocks::link('Open', $task->kind === TaskKind::Cleaning ? '/turnovers?task='.$task->getKey() : '/operations?card='.$task->getKey())],
                ))->all())]),
                Blocks::coverage($context),
            ],
            open: $overdue > 0,
        );
    }
}
