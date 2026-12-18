<?php

declare(strict_types=1);

namespace App\Domain\Operations\Board;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskAgent;
use App\Domain\Operations\Models\TaskChange;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Reading the Operations board: which cards a person may see, in which
 * column, filtered and sorted, with what each card needs to be drawn (its
 * bots, its booking and guest thread, the last thing that changed on it)
 * fetched in a handful of queries rather than one per card.
 *
 * Who sees what is the tasks API's rule: somebody with `tasks.view` sees the
 * properties they may see; somebody with only `tasks.view_own` (a cleaner)
 * sees the work given to them or their crew.
 */
final class OperationsBoard
{
    /** Cards sent per column; the count says how many there are in all. */
    public const COLUMN_LIMIT = 300;

    /** Done shows what was finished in the last month. */
    public const DONE_DAYS = 30;

    /** Removed cards are listed (and counted) for a month. */
    public const REMOVED_DAYS = 30;

    public function __construct(
        private readonly AccessControl $access,
        private readonly BotSettings $settings,
    ) {}

    /**
     * The arguments the task visibility scope needs for this person, as the
     * tasks API works them out.
     *
     * @return array{0: string, 1: bool, 2: list<string>, 3: list<string>|null}
     */
    public function visibility(User $user, Organization $organization): array
    {
        return [
            (string) $user->getKey(),
            $this->access->allows($user, 'tasks.view', $organization),
            $user->memberships()
                ->where('organization_id', $organization->getKey())
                ->with('teams:id')
                ->get()
                ->flatMap(fn ($membership): array => $membership->teams->pluck('id')->all())
                ->unique()
                ->values()
                ->all(),
            $this->access->restrictedPropertyIds($user, $organization),
        ];
    }

    /** Somebody who sees only their own work: a cleaner's view of the board. */
    public function ownWorkOnly(User $user, ?Organization $organization = null): bool
    {
        return $this->access->allows($user, 'tasks.view_own', $organization)
            && ! $this->access->allows($user, 'tasks.view', $organization);
    }

    /**
     * The cards this person may see. Recurring templates are not cards, and
     * nor is work at a property that has been deleted.
     */
    public function visible(User $user, Organization $organization, bool $includingRemoved = false): Builder
    {
        $query = $includingRemoved ? Task::includingRemoved() : Task::query();

        return $query
            ->visibleTo(...$this->visibility($user, $organization))
            ->where('is_recurring_template', false)
            ->whereHas('property');
    }

    /**
     * The whole board.
     *
     * @param  array{property_id?: string|null, label?: string|null, agent_id?: string|null, q?: string|null}  $filters
     * @return array{columns: list<array{column: BoardColumn, count: int, truncated: bool, cards: EloquentCollection<int, Task>}>, labels: list<string>, agents: list<array<string, mixed>>, bots_enabled: bool, removed_count: int}
     */
    public function board(User $user, Organization $organization, array $filters): array
    {
        $columns = [];
        $all = new EloquentCollection;

        foreach (BoardColumn::cases() as $column) {
            $query = $this->visible($user, $organization)->whereIn('status', $column->statuses());

            if ($column === BoardColumn::Done) {
                $query->where('completed_at', '>=', now()->subDays(self::DONE_DAYS));
            }

            $this->filter($query, $filters);

            $count = (clone $query)->count();
            $cards = $this->sort($query, $column)->limit(self::COLUMN_LIMIT)->get();

            foreach ($cards as $card) {
                $all->push($card);
            }

            $columns[] = [
                'column' => $column,
                'count' => $count,
                'truncated' => $count > self::COLUMN_LIMIT,
                'cards' => $cards,
            ];
        }

        $this->prepare($all, $user);

        return [
            'columns' => $columns,
            'labels' => $this->labelsInUse($user, $organization),
            'agents' => $this->agentsOnCards($user, $organization),
            'bots_enabled' => $this->settings->enabled($organization),
            'removed_count' => $this->ownWorkOnly($user, $organization)
                ? 0
                : $this->removedQuery($user, $organization)->count(),
        ];
    }

    /**
     * Cards taken off the board in the last month, newest first.
     *
     * @return EloquentCollection<int, Task>
     */
    public function removed(User $user, Organization $organization): EloquentCollection
    {
        $cards = $this->removedQuery($user, $organization)
            ->orderByDesc('removed_at')
            ->limit(self::COLUMN_LIMIT)
            ->get();

        $this->prepare($cards, $user);

        return $cards;
    }

    private function removedQuery(User $user, Organization $organization): Builder
    {
        return $this->visible($user, $organization, includingRemoved: true)
            ->whereNotNull('removed_at')
            ->where('removed_at', '>=', now()->subDays(self::REMOVED_DAYS));
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function filter(Builder $query, array $filters): void
    {
        $property = trim((string) ($filters['property_id'] ?? ''));
        $label = Labels::normalise([(string) ($filters['label'] ?? '')])[0] ?? null;
        $agent = trim((string) ($filters['agent_id'] ?? ''));
        $search = trim((string) ($filters['q'] ?? ''));

        if ($property !== '') {
            $query->where('property_id', $property);
        }

        if ($label !== null) {
            $query->whereJsonContains('labels', $label);
        }

        if ($agent !== '') {
            $query->whereHas('responsibleAgents', fn (Builder $agents) => $agents->where('property_id', $agent));
        }

        if ($search !== '') {
            $term = '%'.addcslashes($search, '\\%_').'%';

            $query->where(function (Builder $q) use ($term): void {
                $q->where('title', 'ilike', $term)
                    ->orWhere('reference', 'ilike', $term)
                    ->orWhere('description', 'ilike', $term);
            });
        }
    }

    /**
     * Open columns: soonest deadline first (none last), then the most urgent,
     * then the oldest. Done: the most recently finished first.
     */
    private function sort(Builder $query, BoardColumn $column): Builder
    {
        if ($column === BoardColumn::Done) {
            return $query->orderByDesc('completed_at')->orderByDesc('id');
        }

        return $query
            ->orderByRaw('due_at ASC NULLS LAST')
            ->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 WHEN 'low' THEN 3 ELSE 4 END")
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * Labels on the cards this person can see, for the filter.
     *
     * @return list<string>
     */
    private function labelsInUse(User $user, Organization $organization): array
    {
        $labels = $this->visible($user, $organization)
            ->whereNotNull('labels')
            ->where(function (Builder $query): void {
                $query->whereNotIn('status', [TaskStatus::Completed->value, TaskStatus::Cancelled->value])
                    ->orWhere(fn (Builder $done) => $done->where('status', TaskStatus::Completed->value)
                        ->where('completed_at', '>=', now()->subDays(self::DONE_DAYS)));
            })
            ->latest('updated_at')
            ->limit(2000)
            ->pluck('labels')
            ->flatMap(static fn ($list): array => is_array($list) ? $list : [])
            ->all();

        return Labels::sorted($labels, cap: false);
    }

    /**
     * The bots on the cards this person can see, for the filter and the key.
     *
     * @return list<array<string, mixed>>
     */
    private function agentsOnCards(User $user, Organization $organization): array
    {
        $ids = TaskAgent::query()
            ->whereIn('task_id', $this->visible($user, $organization)->select('tasks.id'))
            ->distinct()
            ->pluck('property_id')
            ->all();

        return Property::query()
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(fn (Property $property): string => mb_strtolower(AgentRefs::actorName($property)))
            ->map(fn (Property $property): array => AgentRefs::ref($property))
            ->values()
            ->all();
    }

    // ------------------------------------------------------------------
    // What a card needs to be drawn
    // ------------------------------------------------------------------

    /**
     * Load, for a set of cards, everything CardResource reads.
     *
     * @param  EloquentCollection<int, Task>|Collection<int, Task>  $cards
     */
    public function prepare(EloquentCollection|Collection $cards, ?User $viewer): void
    {
        $cards = $cards instanceof EloquentCollection ? $cards : new EloquentCollection($cards->all());

        if ($cards->isEmpty()) {
            return;
        }

        $cards->loadMissing(['property', 'unit', 'assignee', 'team', 'responsibleAgents.property']);

        $seesBookings = $viewer !== null && ! $this->ownWorkOnly($viewer) && $this->access->allows($viewer, 'reservations.view');
        $readsInbox = $viewer !== null && ! $this->ownWorkOnly($viewer) && $this->access->allows($viewer, 'messages.view');

        if ($seesBookings) {
            $cards->loadMissing('reservation.guest');
        }

        $this->attachLastChanges($cards);

        if ($readsInbox) {
            $this->attachConversations($cards);
        }
    }

    /**
     * @param  EloquentCollection<int, Task>  $cards
     */
    private function attachLastChanges(EloquentCollection $cards): void
    {
        $latest = TaskChange::query()
            ->selectRaw('DISTINCT ON (task_id) task_changes.*')
            ->whereIn('task_id', $cards->modelKeys())
            ->orderBy('task_id')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->keyBy('task_id');

        $agentIds = $latest
            ->filter(fn (TaskChange $change): bool => $change->actor_type === TaskChange::ACTOR_AGENT && $change->actor_id !== null)
            ->pluck('actor_id')
            ->unique()
            ->all();

        $agents = $agentIds === []
            ? collect()
            : Property::query()->withTrashed()->whereIn('id', $agentIds)->get()->keyBy('id');

        foreach ($cards as $card) {
            $change = $latest->get($card->getKey());

            if ($change !== null) {
                $change->setRelation('agentProperty', $change->actor_type === TaskChange::ACTOR_AGENT ? $agents->get($change->actor_id) : null);
            }

            $card->setRelation('lastChange', $change);
        }
    }

    /**
     * The guest thread behind each card: the one a bot read it from, or else
     * the booking's own guest thread.
     *
     * @param  EloquentCollection<int, Task>  $cards
     */
    private function attachConversations(EloquentCollection $cards): void
    {
        $named = [];
        $byBooking = [];

        foreach ($cards as $card) {
            $id = data_get($card->metadata, 'ops_bot.conversation_id');

            if (is_string($id) && $id !== '') {
                $named[$card->getKey()] = $id;
            } elseif ($card->reservation_id !== null) {
                $byBooking[$card->getKey()] = (string) $card->reservation_id;
            }
        }

        $threads = $named === []
            ? collect()
            : Conversation::query()->whereIn('id', array_values(array_unique($named)))->get(['id', 'reservation_id', 'property_id'])->keyBy('id');

        $forBookings = $byBooking === []
            ? collect()
            : Conversation::query()
                ->whereIn('reservation_id', array_values(array_unique($byBooking)))
                ->where('participant_type', 'guest')
                ->orderByRaw('last_message_at DESC NULLS LAST')
                ->get(['id', 'reservation_id', 'property_id'])
                ->unique('reservation_id')
                ->keyBy('reservation_id');

        foreach ($cards as $card) {
            $conversation = isset($named[$card->getKey()])
                ? $threads->get($named[$card->getKey()])
                : (isset($byBooking[$card->getKey()]) ? $forBookings->get($byBooking[$card->getKey()]) : null);

            $card->setRelation('boardConversation', $conversation);
        }
    }
}
