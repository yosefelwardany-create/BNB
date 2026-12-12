<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Agents\Models\ReplySuggestion;
use App\Domain\Agents\Services\ReplySuggestions;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Services\AttachmentReadings;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * The three replies the agent offered for a conversation's latest guest message.
 *
 * Reading them is reading the inbox. Asking again and putting them away need
 * `messages.send`, because they are the first step of answering a guest —
 * though neither sends anything: a suggestion reaches a guest only through the
 * conversation's own send endpoint, after a person clicks it.
 */
class ReplySuggestionController extends Controller
{
    public function __construct(private readonly ReplySuggestions $suggestions) {}

    public function show(Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        return response()->json(['data' => $this->present($this->suggestions->current($conversation))]);
    }

    /**
     * Ask again. Refused with the reason when it is too soon or too often.
     */
    public function regenerate(Conversation $conversation): JsonResponse
    {
        $this->authorize('send', $conversation);

        return response()->json(['data' => $this->present($this->suggestions->regenerate($conversation))], 202);
    }

    public function dismiss(Conversation $conversation, string $suggestion): JsonResponse
    {
        $this->authorize('send', $conversation);

        $row = ReplySuggestion::query()
            ->where('conversation_id', $conversation->getKey())
            ->whereKey($suggestion)
            ->firstOrFail();

        return response()->json(['data' => $this->present($this->suggestions->dismiss($row, $this->currentUser()))]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function present(?ReplySuggestion $suggestion): ?array
    {
        if ($suggestion === null) {
            return null;
        }

        return [
            'id' => $suggestion->getKey(),
            'conversation_id' => $suggestion->conversation_id,
            'guest_message_id' => $suggestion->guest_message_id,
            'status' => $suggestion->status,
            'trigger' => $suggestion->trigger,
            'options' => $suggestion->status === ReplySuggestion::STATUS_READY ? $suggestion->texts() : [],
            'error' => $suggestion->error,
            // Composed locally, not by a model: said on the cards, the way a
            // simulated delivery is said on a message.
            'is_simulated' => $suggestion->is_simulated,
            'generated_at' => $suggestion->generated_at?->toIso8601String(),
            // A person already replied to the guest, so the cards would only
            // be offering to answer a question twice.
            'answered' => $this->suggestions->answered($suggestion),
            'attempts' => $suggestion->attempts,
            // Which photo the guest sent, and which how-to from the knowledge
            // base, these were written from; null when none.
            'basis' => app(AttachmentReadings::class)->basisFor($suggestion),
            'can_regenerate' => $suggestion->attempts < ReplySuggestions::MAX_ATTEMPTS
                && $suggestion->status !== ReplySuggestion::STATUS_USED,
        ];
    }
}
