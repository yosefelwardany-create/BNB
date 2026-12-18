<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Agents\Support\HeldDraft;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Http\Controllers\Controller;
use App\Http\Resources\ReservationAlterationRequestResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * What can be done about a notification from the bell, as things stand now.
 *
 * The notification is a record of what happened; the thing it is about may
 * have moved on since (a change request answered in the thread, a held reply
 * sent by a colleague). So the drawer asks here when it shows one, and acts
 * through the very endpoints the thread uses: the change request's resolve,
 * the conversation's send (with `held_draft_id`) and the held draft's
 * discard. Nothing is decided or sent from here.
 *
 * Scoped to the notification's own person, like every bell endpoint, and
 * then to what that person may see: someone restricted to other properties
 * is told only that they cannot see it.
 */
class NotificationActionController extends Controller
{
    public function show(Notification $notification): JsonResponse
    {
        abort_unless($notification->user_id === $this->currentUser()->getKey(), 404);

        $data = is_array($notification->data) ? $notification->data : [];

        return response()->json(['data' => match ($notification->type) {
            'reservation.alteration_request' => $this->changeRequest($notification, $data),
            'agent.held' => $this->heldDraft($data),
            default => ['kind' => 'none'],
        }]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function changeRequest(Notification $notification, array $data): array
    {
        $id = $data['alteration_request_id'] ?? null;

        if (! is_string($id) && $notification->subject_type === (new ReservationAlterationRequest)->getMorphClass()) {
            $id = $notification->subject_id;
        }

        $request = is_string($id)
            ? ReservationAlterationRequest::query()->with(['resolvedBy', 'createdBy', 'reservation.property', 'channelAccount', 'conversation'])->find($id)
            : null;

        if ($request === null) {
            return ['kind' => 'gone', 'message' => 'This change request is no longer here.'];
        }

        $reservation = $request->reservation;

        if ($reservation === null) {
            return ['kind' => 'gone', 'message' => 'The booking this change request is about could not be found. Answer it on Airbnb.'];
        }

        if (! Gate::allows('view', $reservation)) {
            return ['kind' => 'unavailable', 'message' => 'You cannot see this booking.'];
        }

        return [
            'kind' => 'change_request',
            'reservation_id' => $reservation->getKey(),
            'conversation_id' => $request->conversation_id,
            // Answering a request in a thread is answering the guest there.
            'can_answer' => Gate::allows('update', $reservation)
                && ($request->conversation === null || Gate::allows('send', $request->conversation)),
            'request' => (new ReservationAlterationRequestResource($request))->resolve(),
        ];
    }

    /**
     * The reply the agent held for the guest message this notification is
     * about, as it stands now.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function heldDraft(array $data): array
    {
        $conversationId = $data['conversation_id'] ?? null;
        $messageId = $data['message_id'] ?? null;
        $conversation = is_string($conversationId)
            ? Conversation::query()->with(['guest', 'property'])->find($conversationId)
            : null;

        if ($conversation === null) {
            return ['kind' => 'gone', 'message' => 'This conversation is no longer here.'];
        }

        if (! Gate::allows('view', $conversation)) {
            return ['kind' => 'unavailable', 'message' => 'You cannot see this conversation.'];
        }

        $note = is_string($messageId)
            ? Message::query()
                ->where('conversation_id', $conversation->getKey())
                ->where('is_internal_note', true)
                ->where('metadata->held_draft->for_message_id', $messageId)
                ->latest('created_at')
                ->first()
            : null;
        $draft = $note === null ? null : HeldDraft::of($note);
        // Put away because a reply went to the guest after it: nothing is
        // left to send from here, and the thread shows what went.
        $superseded = $draft?->state() === HeldDraft::SUPERSEDED;

        return [
            'kind' => 'held_draft',
            'conversation_id' => $conversation->getKey(),
            'guest' => $conversation->guest?->first_name ?: $conversation->guest?->display_name,
            'timezone' => $conversation->property?->timezone,
            'can_send' => Gate::allows('send', $conversation),
            'note_id' => $superseded ? null : $draft?->note->getKey(),
            'draft' => $superseded ? null : $draft?->toArray(),
            'message' => match (true) {
                $draft === null => 'No draft is waiting for this message. Open the thread to answer the guest.',
                $superseded => 'A reply went to the guest after this draft, so it was put away. Open the thread to see it.',
                default => null,
            },
        ];
    }
}
