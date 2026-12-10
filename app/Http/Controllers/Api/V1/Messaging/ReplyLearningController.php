<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Agents\Services\ReplyLearning;
use App\Domain\Agents\Services\TeamKnowledge;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * "Anything new the agent should learn from this?", asked of the server
 * after a person sends a reply the agent drafted.
 *
 * Answers with one suggested knowledge entry, or `null`, which the screen
 * reads as "ask nothing". Writes nothing and sends nothing: the entry is saved
 * through the knowledge base's own endpoint when somebody clicks Save. Only
 * for people who could save it — reading the thread, and changing the
 * property — so nobody is offered a form they would be refused.
 */
class ReplyLearningController extends Controller
{
    public function __construct(
        private readonly ReplyLearning $learning,
        private readonly TeamKnowledge $knowledge,
    ) {}

    public function suggest(Conversation $conversation, string $message): JsonResponse
    {
        $this->authorize('view', $conversation);

        $sent = Message::query()
            ->where('conversation_id', $conversation->getKey())
            ->whereKey($message)
            ->firstOrFail();

        abort_unless(
            $sent->direction === Message::OUTBOUND && ! $sent->is_internal_note,
            422,
            'Only a reply sent to the guest can teach the agent.',
        );

        $property = $conversation->property;

        if ($property === null) {
            return response()->json(['data' => null]);
        }

        abort_unless(
            $this->knowledge->mayWrite($property, $this->currentUser()),
            403,
            'Adding to the knowledge base needs permission to edit this property.',
        );

        return response()->json(['data' => $this->learning->suggest($sent)]);
    }
}
