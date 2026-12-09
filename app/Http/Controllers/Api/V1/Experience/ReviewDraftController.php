<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Experience;

use App\Domain\Agents\Exceptions\AgentNotConfiguredException;
use App\Domain\Reviews\Exceptions\ReviewReplyRefused;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Services\ReviewAutoReplies;
use App\Http\Controllers\Controller;
use App\Http\Resources\ReviewResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The bot's draft reply to a review, decided by a person.
 *
 * Approve sends the text the person is looking at — edited or not — and
 * that exact text is what is posted. The answer is the review as it now
 * stands, so the screen shows Posted, or Failed with the channel's reason,
 * from what the server recorded rather than what it hoped.
 */
class ReviewDraftController extends Controller
{
    public function __construct(private readonly ReviewAutoReplies $replies) {}

    public function approve(Request $request, Review $review): ReviewResource|JsonResponse
    {
        $this->authorize('respond', $review);

        $data = $request->validate([
            'reply' => ['required', 'string', 'max:5000'],
        ]);

        $action = $review->replyAction;

        if ($action === null) {
            return response()->json(['message' => 'There is no draft waiting for this review.'], 422);
        }

        try {
            $this->replies->approve($review, $action, $data['reply'], $this->currentUser());
        } catch (ReviewReplyRefused|AgentNotConfiguredException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return new ReviewResource($review->fresh()->load(['property', 'guest', 'channelAccount', 'replyAction']));
    }

    public function reject(Request $request, Review $review): ReviewResource|JsonResponse
    {
        $this->authorize('respond', $review);

        $data = $request->validate([
            'because' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $action = $review->replyAction;

        if ($action === null) {
            return response()->json(['message' => 'There is no draft waiting for this review.'], 422);
        }

        try {
            $this->replies->reject($review, $action, $this->currentUser(), $data['because'] ?? null);
        } catch (ReviewReplyRefused|AgentNotConfiguredException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return new ReviewResource($review->fresh()->load(['property', 'guest', 'channelAccount', 'replyAction']));
    }
}
