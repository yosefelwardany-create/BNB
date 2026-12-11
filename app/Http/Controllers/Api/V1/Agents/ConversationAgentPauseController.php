<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Agents;

use App\Domain\Agents\Services\ConversationPause;
use App\Domain\Messaging\Models\Conversation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pausing the agent for one guest, and letting it answer them again.
 *
 * The two are deliberately not symmetrical.
 *
 * Pausing only ever makes the agent more careful — it drafts and holds what
 * it would have sent — so anybody who may answer this guest themselves
 * (`messages.send`, on this thread's property) may take the guest over.
 *
 * Letting it answer again sends messages nobody reads first, to a guest who
 * was flagged for a reason. That is the same decision as switching automatic
 * replies on, scoped to one guest, so it takes what that takes: the right to
 * manage this property's agent (`properties.update`, on this property) and
 * the right to message guests.
 */
class ConversationAgentPauseController extends Controller
{
    public function __construct(private readonly ConversationPause $pauses) {}

    public function pause(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('send', $conversation);
        $this->mustApply($conversation);

        $data = $request->validate([
            'note' => ['sometimes', 'nullable', 'string', 'max:280'],
        ]);

        $conversation = $this->pauses->pause($conversation, $this->currentUser(), $data['note'] ?? null);

        return response()->json(['data' => $this->pauses->state($conversation)]);
    }

    public function resume(Conversation $conversation): JsonResponse
    {
        $this->authorize('send', $conversation);
        $this->mustApply($conversation);
        $conversation->loadMissing('property');
        $this->authorize('update', $conversation->property);

        $conversation = $this->pauses->resume($conversation, $this->currentUser());

        return response()->json(['data' => $this->pauses->state($conversation)]);
    }

    private function mustApply(Conversation $conversation): void
    {
        if (! $this->pauses->applies($conversation)) {
            abort(response()->json([
                'message' => 'Only a guest conversation on a property has an agent to pause.',
            ], 422));
        }
    }
}
