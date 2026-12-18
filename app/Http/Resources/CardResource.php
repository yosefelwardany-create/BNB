<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Operations\Board\AgentRefs;
use App\Domain\Operations\Board\BoardColumn;
use App\Domain\Operations\Board\CardActions;
use App\Domain\Operations\Board\CardSource;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskAgent;
use App\Domain\Operations\Models\TaskChange;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Http\Request;

/**
 * A task as a card on the Operations board: the task as the tasks API sends
 * it, plus its column, labels, the bots looking after it, whether it was
 * taken off the board, the last change, and links to the booking and guest
 * thread it belongs to.
 *
 * The booking and the guest thread are sent only to somebody who may open
 * them; a cleaner sees the job, as in the tasks API.
 *
 * OperationsBoard::prepare() loads what this reads for a whole board at once;
 * anything not loaded is fetched for the one card.
 *
 * @mixin Task
 */
class CardResource extends TaskResource
{
    public function toArray(Request $request): array
    {
        /** @var Task $task */
        $task = $this->resource;
        $agents = $this->agents($task);

        return array_merge(parent::toArray($request), [
            'column' => BoardColumn::of($task->status)?->value,
            'labels' => $task->labelList(),
            'responsible_agents' => $agents,
            'managed_by_agents' => $task->generated_by === CardActions::GENERATED_BY || $agents !== [],
            'removed_at' => $task->removed_at?->toIso8601String(),
            'removed_by' => $this->removedBy($task),
            'last_change' => $this->lastChange($task),
            'reservation' => self::allows($request, 'reservations.view') ? $this->booking($task) : null,
            'conversation' => self::allows($request, 'messages.view') ? $this->conversation($task) : null,
            'source' => $this->source($task, $request),
        ]);
    }

    /**
     * Whether the person asking holds a permission, counting somebody who
     * sees only their own work as holding none beyond it.
     */
    public static function allows(Request $request, string $permission): bool
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return false;
        }

        $access = app(AccessControl::class);

        if ($access->allows($user, 'tasks.view_own') && ! $access->allows($user, 'tasks.view')) {
            return false;
        }

        return $access->allows($user, $permission);
    }

    /** Whether a source of this kind is one the person asking may open. */
    public static function mayOpenSource(string $type, Request $request): bool
    {
        return match ($type) {
            CardSource::MESSAGE, CardSource::CONVERSATION => self::allows($request, 'messages.view'),
            CardSource::RESERVATION => self::allows($request, 'reservations.view'),
            CardSource::TASK => self::allows($request, 'tasks.view'),
            default => false,
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function agents(Task $task): array
    {
        $links = $task->relationLoaded('responsibleAgents')
            ? $task->getRelation('responsibleAgents')
            : $task->responsibleAgents()->with('property')->get();

        $refs = [];

        foreach ($links as $link) {
            /** @var TaskAgent $link */
            if ($link->property !== null) {
                $refs[] = AgentRefs::ref($link->property);
            }
        }

        return $refs;
    }

    /**
     * @return array{type: string, name: string}|null
     */
    private function removedBy(Task $task): ?array
    {
        if (! $task->isRemoved()) {
            return null;
        }

        $stamp = (array) ($task->removed_by ?? []);

        return [
            'type' => (string) ($stamp['type'] ?? TaskChange::ACTOR_USER),
            'name' => (string) ($stamp['name'] ?? 'Somebody'),
        ];
    }

    /**
     * @return array{at: string|null, actor: array<string, mixed>, summary: string}|null
     */
    private function lastChange(Task $task): ?array
    {
        $change = $task->relationLoaded('lastChange')
            ? $task->getRelation('lastChange')
            : TaskChange::query()->where('task_id', $task->getKey())->latest('created_at')->orderByDesc('id')->first();

        if (! $change instanceof TaskChange) {
            return null;
        }

        return [
            'at' => $change->created_at?->toIso8601String(),
            'actor' => CardChangeResource::actor($change),
            'summary' => $change->summary,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function booking(Task $task): ?array
    {
        if ($task->reservation_id === null) {
            return null;
        }

        $reservation = $task->relationLoaded('reservation') ? $task->getRelation('reservation') : $task->reservation()->with('guest')->first();

        if (! $reservation instanceof Reservation) {
            return null;
        }

        return [
            'id' => $reservation->getKey(),
            'confirmation_code' => $reservation->confirmation_code,
            'guest_name' => $reservation->guest?->fullName(),
            'check_in_date' => $reservation->check_in_date?->toDateString(),
            'check_out_date' => $reservation->check_out_date?->toDateString(),
            'status' => $reservation->status->value,
            'url' => CardSource::reservationUrl((string) ($reservation->confirmation_code ?? $reservation->getKey())),
        ];
    }

    /**
     * @return array{id: string, url: string}|null
     */
    private function conversation(Task $task): ?array
    {
        if ($task->relationLoaded('boardConversation')) {
            $conversation = $task->getRelation('boardConversation');
        } else {
            $id = data_get($task->metadata, 'ops_bot.conversation_id');

            $conversation = match (true) {
                is_string($id) && $id !== '' => Conversation::query()->find($id),
                $task->reservation_id !== null => Conversation::query()
                    ->where('reservation_id', $task->reservation_id)
                    ->where('participant_type', 'guest')
                    ->orderByRaw('last_message_at DESC NULLS LAST')
                    ->first(),
                default => null,
            };
        }

        if (! $conversation instanceof Conversation) {
            return null;
        }

        return [
            'id' => (string) $conversation->getKey(),
            'url' => CardSource::conversationUrl((string) $conversation->getKey()),
        ];
    }

    /**
     * Where the card came from: what a bot read it from, or else its booking.
     *
     * @return array{type: string, id: string, label: string, url: string}|null
     */
    private function source(Task $task, Request $request): ?array
    {
        $stored = data_get($task->metadata, 'ops_bot.source');
        $source = CardSource::fromArray(is_array($stored) ? $stored : null);

        if ($source === null && $task->reservation_id !== null) {
            $reservation = $task->relationLoaded('reservation') ? $task->getRelation('reservation') : null;

            if ($reservation === null && self::allows($request, 'reservations.view')) {
                $reservation = $task->reservation()->first();
            }

            $source = $reservation instanceof Reservation ? CardSource::reservation($reservation) : null;
        }

        if ($source === null || ! self::mayOpenSource($source->type, $request)) {
            return null;
        }

        return $source->toArray();
    }
}
