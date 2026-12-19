<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Operations;

use App\Domain\Operations\Board\AgentRefs;
use App\Domain\Operations\Board\CardChat;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskAgent;
use App\Domain\Operations\Models\TaskBotMessage;
use App\Domain\Properties\Models\Property;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The mini chat on a card: ask the bot looking after it about it.
 *
 * Only the person asking sees the exchange, and the bot answers them alone:
 * nothing is sent to a guest or anybody else, and nothing on the board
 * changes because of a question.
 */
class CardChatController extends Controller
{
    public function __construct(private readonly CardChat $chat) {}

    /** This person's recent exchange with one of the card's bots. */
    public function index(Request $request, string $card): JsonResponse
    {
        $task = $this->findCard($card);
        $this->authorize('view', $task);

        $data = $request->validate(['agent_id' => ['required', 'string', 'max:64']]);
        $agent = $this->agentOf($task, (string) $data['agent_id']);

        return response()->json(['data' => [
            'agent' => AgentRefs::ref($agent),
            'messages' => $this->chat->thread($task, $this->currentUser(), $agent)
                ->map(static fn (TaskBotMessage $message): array => array_filter([
                    'role' => $message->role,
                    'content' => $message->content,
                    'at' => $message->created_at?->toIso8601String(),
                    'answered_from' => $message->answered_from,
                ], static fn ($value): bool => $value !== null))
                ->values()
                ->all(),
        ]]);
    }

    /** Ask the bot something about the card. */
    public function store(Request $request, string $card): JsonResponse
    {
        $task = $this->findCard($card);
        $this->authorize('view', $task);

        $data = $request->validate([
            'message' => ['required', 'string', 'max:'.CardChat::MAX_QUESTION],
            'agent_id' => ['required', 'string', 'max:64'],
        ]);

        if (trim((string) $data['message']) === '') {
            throw ValidationException::withMessages(['message' => 'Ask the bot something.']);
        }

        $agent = $this->agentOf($task, (string) $data['agent_id']);
        $answer = $this->chat->ask($task, $this->currentUser(), $agent, (string) $data['message']);

        return response()->json(['data' => [
            'reply' => $answer['reply'],
            'agent' => AgentRefs::ref($agent),
            'at' => $answer['at']->toIso8601String(),
            'answered_from' => $answer['answered_from'],
        ]]);
    }

    /** A card on the board; a removed card must be restored before chatting about it. */
    private function findCard(string $id): Task
    {
        $task = Task::query()->where('is_recurring_template', false)->find($id);

        abort_if(! $task instanceof Task, 404);

        return $task;
    }

    /** One of the bots responsible for the card, or a 422. */
    private function agentOf(Task $task, string $agentId): Property
    {
        $responsible = TaskAgent::query()
            ->where('task_id', $task->getKey())
            ->where('property_id', $agentId)
            ->exists();

        $agent = $responsible ? Property::query()->withTrashed()->find($agentId) : null;

        if (! $agent instanceof Property) {
            throw ValidationException::withMessages(['agent_id' => 'That bot is not looking after this card.']);
        }

        return $agent;
    }
}
