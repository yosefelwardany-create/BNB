<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Http\Controllers\Controller;
use App\Http\Resources\ScheduledMessageResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Messages queued in a thread for a set date and time.
 *
 * Queuing one takes the same permission as sending, because it is sending,
 * later. It can be changed or cancelled while it waits; once it has gone, or
 * been cancelled, it is history and stays as it is.
 */
class ScheduledMessageController extends Controller
{
    public function index(Conversation $conversation): AnonymousResourceCollection
    {
        $this->authorize('view', $conversation);

        // Waiting ones first, soonest first; then what became of the rest.
        return ScheduledMessageResource::collection(
            $conversation->hasMany(ScheduledMessage::class)->getQuery()
                ->with('creator')
                ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
                ->orderBy('send_at')
                ->limit(100)
                ->get(),
        );
    }

    public function store(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('send', $conversation);

        $data = $this->validated($request, required: true);

        $scheduled = ScheduledMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->getKey(),
            'created_by_id' => $this->currentUser()->getKey(),
            'body' => $data['body'],
            'send_at' => $data['send_at'],
        ]);

        return (new ScheduledMessageResource($scheduled->load('creator')))->response()->setStatusCode(201);
    }

    public function update(Request $request, ScheduledMessage $scheduledMessage): JsonResponse|ScheduledMessageResource
    {
        $this->authorize('send', $scheduledMessage->conversation);

        if (! $scheduledMessage->isPending()) {
            return $this->tooLate($scheduledMessage);
        }

        $scheduledMessage->fill($this->validated($request, required: false))->save();

        return new ScheduledMessageResource($scheduledMessage->load('creator'));
    }

    public function cancel(ScheduledMessage $scheduledMessage): JsonResponse|ScheduledMessageResource
    {
        $this->authorize('send', $scheduledMessage->conversation);

        // Claimed in one statement, so a cancel and the scheduler picking it
        // up at the same moment cannot both win.
        $claimed = ScheduledMessage::query()
            ->whereKey($scheduledMessage->getKey())
            ->where('status', ScheduledMessage::STATUS_PENDING)
            ->update([
                'status' => ScheduledMessage::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by_id' => $this->currentUser()->getKey(),
            ]);

        if ($claimed === 0) {
            return $this->tooLate($scheduledMessage->fresh());
        }

        return new ScheduledMessageResource($scheduledMessage->fresh()->load('creator'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return $request->validate([
            'body' => [$presence, 'string', 'max:20000'],
            'send_at' => [$presence, 'date', 'after:now', 'before:'.now()->addYear()->toIso8601String()],
        ], [
            'send_at.after' => 'Choose a time in the future.',
            'send_at.before' => 'Choose a time within the next year.',
        ]);
    }

    private function tooLate(ScheduledMessage $scheduled): JsonResponse
    {
        return response()->json([
            'message' => match ($scheduled->status) {
                ScheduledMessage::STATUS_CANCELLED => 'This message was cancelled.',
                ScheduledMessage::STATUS_SENT => 'This message has already been sent.',
                default => 'This message is being sent or could not be sent, so it can no longer be changed.',
            },
            'data' => (new ScheduledMessageResource($scheduled))->resolve(),
        ], 409);
    }
}
