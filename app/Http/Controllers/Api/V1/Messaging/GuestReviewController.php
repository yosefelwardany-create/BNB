<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Reviews\Exceptions\GuestReviewRefused;
use App\Domain\Reviews\Services\GuestReviewDrafter;
use App\Domain\Reviews\Services\GuestReviews;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The host's review of an Airbnb guest, from the guest's chat.
 *
 * Every answer is the review as the server now has it, so the screen shows
 * Posted, or Failed with Channex's reason, from what was recorded rather than
 * from what it hoped. Refused with 422, before anything reaches a channel,
 * where posting would be wrong or cannot be done from here; the message says
 * why in words a person can act on.
 *
 * Restricted members reach only their own properties' chats: the
 * conversation is authorized like the thread itself.
 */
class GuestReviewController extends Controller
{
    public function __construct(
        private readonly GuestReviews $reviews,
        private readonly GuestReviewDrafter $drafter,
    ) {}

    public function show(Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        return response()->json(['data' => $this->reviews->stateFor($conversation, $this->currentUser())]);
    }

    public function save(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        $data = $this->validated($request, required: false);

        return $this->answer(fn (): array => $this->reviews->saveDraft($conversation, $data, $this->currentUser()));
    }

    /**
     * The property's agent drafts it; the draft is kept and returned for the
     * person to read and change. Nothing is posted.
     */
    public function draft(Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        return $this->answer(function () use ($conversation): array {
            $reservation = $this->reviews->stayOf($conversation);

            if ($reservation === null) {
                throw new GuestReviewRefused('This guest\'s stay is not waiting for a review on Airbnb.');
            }

            $draft = $this->drafter->draft($conversation, $reservation);

            return $this->reviews->saveDraft($conversation, $draft, $this->currentUser(), byAgent: true);
        });
    }

    /**
     * Post it to Airbnb through Channex. The screen asks the person to
     * confirm first; nothing calls this on its own.
     */
    public function post(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        $data = $this->validated($request, required: true);

        return $this->answer(fn (): array => $this->reviews->post($conversation, $data, $this->currentUser()));
    }

    /**
     * The person posted it on Airbnb themselves.
     */
    public function postedByHand(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        $data = $this->validated($request, required: false);

        return $this->answer(fn (): array => $this->reviews->markPostedByHand($conversation, $data, $this->currentUser()));
    }

    /**
     * @param  callable(): array<string, mixed>  $work
     */
    private function answer(callable $work): JsonResponse
    {
        try {
            return response()->json(['data' => $work()]);
        } catch (GuestReviewRefused $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $required): array
    {
        $data = $request->validate($this->rules($required));

        if (isset($data['recommend'])) {
            $data['recommend'] = filter_var($data['recommend'], FILTER_VALIDATE_BOOLEAN);
        }

        return $data;
    }

    /**
     * @return array<string, list<string>>
     */
    private function rules(bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';
        $score = [$presence, ...($required ? [] : ['nullable']), 'integer', 'between:1,5'];

        return [
            'scores' => [$presence, ...($required ? [] : ['nullable']), 'array'],
            'scores.cleanliness' => $score,
            'scores.communication' => $score,
            'scores.respect_house_rules' => $score,
            'public_review' => [$presence, ...($required ? [] : ['nullable']), 'string', 'max:1000'],
            'private_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'recommend' => [$presence, ...($required ? [] : ['nullable']), 'boolean'],
        ];
    }
}
