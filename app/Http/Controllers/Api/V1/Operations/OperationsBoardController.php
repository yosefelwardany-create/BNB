<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Operations;

use App\Domain\Operations\Board\Actor;
use App\Domain\Operations\Board\BoardColumn;
use App\Domain\Operations\Board\BotSettings;
use App\Domain\Operations\Board\CardActions;
use App\Domain\Operations\Board\CardMoveRefused;
use App\Domain\Operations\Board\ChangeCannotBeUndone;
use App\Domain\Operations\Board\Labels;
use App\Domain\Operations\Board\OperationsBoard;
use App\Domain\Operations\Bots\OperationsBot;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskPriority;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskChange;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use App\Http\Resources\CardChangeResource;
use App\Http\Resources\CardResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The Operations board: cards in four columns, a person's edits to them
 * (each one recorded, as the bots' are), the record of what changed and why,
 * undo, the cards taken off the board, and the switch for the bots.
 *
 * A person's move goes through the task lifecycle, so finishing a card here
 * checks its checklist and tells the rest of Habitat it is done, exactly as
 * the complete button does. Nothing here sends anything to a guest.
 */
class OperationsBoardController extends Controller
{
    public function __construct(
        private readonly OperationsBoard $board,
        private readonly CardActions $cards,
        private readonly BotSettings $bots,
        private readonly OperationsBot $bot,
        private readonly AccessControl $access,
    ) {}

    public function board(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Task::class);

        $filters = $request->validate([
            'property_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'label' => ['sometimes', 'nullable', 'string', 'max:'.Labels::MAX_LENGTH],
            'agent_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'q' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        $board = $this->board->board($this->currentUser(), $this->organization(), $filters);

        return response()->json(['data' => [
            'columns' => array_map(static fn (array $column): array => [
                'key' => $column['column']->value,
                'label' => $column['column']->label(),
                'count' => $column['count'],
                'truncated' => $column['truncated'],
                'cards' => CardResource::collection($column['cards'])->resolve($request),
            ], $board['columns']),
            'labels' => $board['labels'],
            'agents' => $board['agents'],
            'bots_enabled' => $board['bots_enabled'],
            'removed_count' => $board['removed_count'],
        ]]);
    }

    /** A person adds a card. */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Task::class);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'column' => ['sometimes', 'nullable', Rule::in([BoardColumn::Todo->value, BoardColumn::InProgress->value, BoardColumn::Blocked->value])],
            'labels' => ['sometimes', 'nullable', 'array', 'max:'.Labels::MAX_PER_CARD],
            'labels.*' => ['string', 'max:'.Labels::MAX_LENGTH],
            'due_at' => ['sometimes', 'nullable', 'date'],
            'property_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'priority' => ['sometimes', 'nullable', Rule::enum(TaskPriority::class)],
            'kind' => ['sometimes', 'nullable', Rule::enum(TaskKind::class)],
        ], [
            'column.in' => 'A new card goes in To do, In progress or Blocked.',
        ]);

        if (trim((string) $data['title']) === '') {
            throw ValidationException::withMessages(['title' => 'Give the card a title.']);
        }

        $user = $this->currentUser();
        $property = $this->propertyFor($data['property_id'] ?? null, $user);

        $card = DB::transaction(fn (): Task => $this->cards->create([
            'title' => (string) $data['title'],
            'property' => $property,
            'kind' => $data['kind'] ?? TaskKind::Custom->value,
            'description' => isset($data['description']) && trim((string) $data['description']) !== '' ? (string) $data['description'] : null,
            'priority' => $data['priority'] ?? null,
            'due_at' => isset($data['due_at']) ? CarbonImmutable::parse((string) $data['due_at']) : null,
            'labels' => $data['labels'] ?? [],
            'column' => BoardColumn::tryFrom((string) ($data['column'] ?? '')) ?? BoardColumn::Todo,
        ], Actor::user($user)));

        $this->bot->lookAfter($card);

        return $this->card($card, $request, 201);
    }

    /** A person edits a card: any of its column, labels, deadline and fields. */
    public function update(Request $request, string $card): JsonResponse
    {
        $task = $this->findCard($card);
        $user = $this->currentUser();

        // Somebody who sees only their own work moves it along; what it is,
        // where and by when is for whoever runs the operation.
        if ($this->board->ownWorkOnly($user)) {
            abort_if(
                array_diff(array_keys($request->all()), ['column', 'reason']) !== [],
                403,
                'Only somebody who runs the operation can change more than which column a card is in.',
            );
        }

        $data = $request->validate([
            'column' => ['sometimes', Rule::enum(BoardColumn::class)],
            'labels' => ['sometimes', 'nullable', 'array', 'max:'.Labels::MAX_PER_CARD],
            'labels.*' => ['string', 'max:'.Labels::MAX_LENGTH],
            'due_at' => ['sometimes', 'nullable', 'date'],
            'title' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'priority' => ['sometimes', Rule::enum(TaskPriority::class)],
            'kind' => ['sometimes', Rule::enum(TaskKind::class)],
            'property_id' => ['sometimes', 'present', 'nullable', 'string', 'max:64'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $column = isset($data['column']) ? BoardColumn::from((string) $data['column']) : null;
        $editsFields = array_diff(array_keys($data), ['column', 'reason']) !== [];

        if ($editsFields || ($column !== null && $column !== BoardColumn::Done)) {
            $this->authorize('update', $task);
        }

        if ($column === BoardColumn::Done && $column !== BoardColumn::of($task->status)) {
            $this->authorize('complete', $task);
        }

        if (array_key_exists('title', $data) && trim((string) $data['title']) === '') {
            throw ValidationException::withMessages(['title' => 'A card needs a title.']);
        }

        if (array_key_exists('property_id', $data)) {
            if ($data['property_id'] === null || $data['property_id'] === '') {
                throw ValidationException::withMessages(['property_id' => 'Every card belongs to a property.']);
            }

            $data['property_id'] = (string) $this->propertyFor((string) $data['property_id'], $user)->getKey();
        }

        $actor = Actor::user($user);
        $reason = isset($data['reason']) && trim((string) $data['reason']) !== '' ? trim((string) $data['reason']) : null;
        $movedProperty = array_key_exists('property_id', $data) && $data['property_id'] !== $task->property_id;

        try {
            $task = DB::transaction(function () use ($task, $data, $column, $actor, $reason): Task {
                $fields = array_intersect_key($data, array_flip(CardActions::EDITABLE));

                if ($fields !== []) {
                    $task = $this->cards->update($task, $fields, $actor, $reason);
                }

                if (array_key_exists('labels', $data)) {
                    $task = $this->cards->setLabels($task, (array) ($data['labels'] ?? []), $actor, $reason);
                }

                if (array_key_exists('due_at', $data)) {
                    $task = $this->cards->setDeadline($task, $data['due_at'] === null ? null : CarbonImmutable::parse((string) $data['due_at']), $actor, $reason);
                }

                if ($column !== null) {
                    $task = $this->cards->move($task, $column, $actor, $reason);
                }

                return $task;
            });
        } catch (CardMoveRefused $refused) {
            return response()->json(array_filter([
                'message' => $refused->getMessage(),
                'blockers' => $refused->blockers === [] ? null : $refused->blockers,
            ], static fn ($value): bool => $value !== null), 422);
        }

        if ($movedProperty) {
            $this->bot->lookAfter($task);
        }

        return $this->card($task, $request);
    }

    /** A person takes a card off the board. Restorable from the removed list. */
    public function destroy(Request $request, string $card): JsonResponse
    {
        $task = $this->findCard($card, includingRemoved: true);
        $this->authorize('update', $task);

        if ($task->isRemoved()) {
            return response()->json(['message' => 'This card has been removed already.'], 409);
        }

        $reason = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']])['reason'] ?? null;

        $this->cards->remove($task, Actor::user($this->currentUser()), $reason !== null && trim($reason) !== '' ? trim($reason) : null);

        return $this->card($task, $request);
    }

    /** What changed on a card, newest first. */
    public function history(Request $request, string $card): JsonResponse
    {
        $task = $this->findCard($card, includingRemoved: true);
        $this->authorize('view', $task);

        $user = $this->currentUser();
        $mayUndo = $this->access->allows($user, 'tasks.view') && $user->can('update', $task);

        $changes = TaskChange::query()
            ->where('task_id', $task->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        $agents = Property::query()->withTrashed()
            ->whereIn('id', $changes->where('actor_type', TaskChange::ACTOR_AGENT)->pluck('actor_id')->filter()->unique()->all())
            ->get()
            ->keyBy('id');

        return response()->json([
            'data' => $changes->map(function (TaskChange $change) use ($agents, $task, $mayUndo, $request): array {
                $change->setRelation('agentProperty', $change->actor_type === TaskChange::ACTOR_AGENT ? $agents->get($change->actor_id) : null);

                return (new CardChangeResource($change, $mayUndo && $this->cards->canUndo($change, $task)))->resolve($request);
            })->values()->all(),
        ]);
    }

    /** Take one change back. */
    public function undo(Request $request, string $change): JsonResponse
    {
        $record = TaskChange::query()->find($change);
        abort_if($record === null, 404);

        $task = Task::includingRemoved()->find($record->task_id);
        abort_if($task === null, 404);

        $this->authorize('update', $task);

        try {
            $task = $this->cards->undo($record, $this->currentUser());
        } catch (ChangeCannotBeUndone $refused) {
            return response()->json(['message' => $refused->getMessage()], 409);
        }

        return $this->card($task->fresh() ?? $task, $request);
    }

    /** Cards taken off the board in the last month, newest first. */
    public function removed(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Task::class);

        return response()->json([
            'data' => CardResource::collection($this->board->removed($this->currentUser(), $this->organization()))->resolve($request),
        ]);
    }

    /** Put a removed card back on the board. */
    public function restore(Request $request, string $card): JsonResponse
    {
        $task = $this->findCard($card, includingRemoved: true);
        $this->authorize('update', $task);

        if (! $task->isRemoved()) {
            return response()->json(['message' => 'This card is on the board already.'], 409);
        }

        $reason = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']])['reason'] ?? null;

        $this->cards->restore($task, Actor::user($this->currentUser()), $reason !== null && trim($reason) !== '' ? trim($reason) : null);

        return $this->card($task, $request);
    }

    public function settings(): JsonResponse
    {
        return $this->settingsResponse();
    }

    /** Turn the bots on or off for the whole account. Nothing they did is reverted. */
    public function updateSettings(Request $request): JsonResponse
    {
        abort_unless(
            $this->bots->canManage($this->currentUser(), $this->organization()),
            403,
            'Only somebody who runs the whole operation can switch the bots on or off.',
        );

        $data = $request->validate(['bots_enabled' => ['required', 'boolean']]);

        $this->bots->set($this->organization(), (bool) $data['bots_enabled']);

        return $this->settingsResponse();
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    private function settingsResponse(): JsonResponse
    {
        $organization = $this->organization();

        return response()->json(['data' => [
            'bots_enabled' => $this->bots->enabled($organization),
            'can_manage' => $this->bots->canManage($this->currentUser(), $organization),
        ]]);
    }

    /**
     * A card by id within this account: 404 when there is none, or when it
     * was taken off the board and the caller wants it on the board.
     */
    private function findCard(string $id, bool $includingRemoved = false): Task
    {
        $query = $includingRemoved ? Task::includingRemoved() : Task::query();
        $task = $query->where('is_recurring_template', false)->find($id);

        abort_if(! $task instanceof Task, 404);

        return $task;
    }

    /**
     * The property a card is for: the one named, which the person must be
     * able to see, or the only one they can.
     */
    private function propertyFor(?string $id, User $user): Property
    {
        $allowed = $this->access->restrictedPropertyIds($user);

        if ($id === null || trim($id) === '') {
            $candidates = Property::query()
                ->when($allowed !== null, fn ($query) => $query->whereIn('id', $allowed))
                ->limit(2)
                ->get();

            if ($candidates->count() !== 1) {
                throw ValidationException::withMessages(['property_id' => 'Choose the property this card is for.']);
            }

            return $candidates->first();
        }

        $property = Property::query()->find($id);

        if (! $property instanceof Property || ($allowed !== null && ! in_array((string) $property->getKey(), array_map('strval', $allowed), true))) {
            throw ValidationException::withMessages(['property_id' => 'That property is not one you can add cards for.']);
        }

        return $property;
    }

    private function card(Task $task, Request $request, int $status = 200): JsonResponse
    {
        $task->unsetRelation('lastChange');
        $task->unsetRelation('responsibleAgents');
        $this->board->prepare(collect([$task]), $this->currentUser());

        return CardResource::make($task)->response($request)->setStatusCode($status);
    }
}
