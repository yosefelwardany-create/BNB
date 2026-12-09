<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Experience;

use App\Domain\Reviews\Exceptions\ReviewReplyRefused;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Models\ReviewPreference;
use App\Domain\Reviews\Services\ReviewService;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use App\Http\Resources\ReviewResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Reviews, and what we said back.
 *
 * There is no update endpoint, and that is the point of this controller. A
 * review is what a guest said; the public copy on the channel is the
 * authority, and editing ours would only make the two disagree while looking
 * official. The response is the only part that belongs to the operator.
 *
 * `hide` is named for what it does. It suppresses a review here and changes
 * nothing on the channel, where it remains public — calling it "delete" would
 * let an operator believe they had removed something they had not.
 *
 * The list and the summary cover the properties chosen under "Which
 * properties" on the Reviews screen ({@see ReviewPreference}) unless the
 * request names its own, and never more than a member restricted to some
 * properties may see.
 */
class ReviewController extends Controller
{
    public function __construct(private readonly ReviewService $reviews) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Review::class);

        $query = Review::query()->with(['property', 'guest', 'channelAccount', 'replyAction']);

        $properties = $this->propertyScope($request);

        if ($properties !== null) {
            $query->whereIn('property_id', $properties);
        }

        if ($request->filled('property_id')) {
            $query->where('property_id', $request->string('property_id')->toString());
        }

        if ($request->filled('reservation_id')) {
            $query->where('reservation_id', $request->string('reservation_id')->toString());
        }

        if ($request->filled('source')) {
            $query->whereIn('source', (array) $request->input('source'));
        }

        if ($request->filled('direction')) {
            $query->where('direction', $request->string('direction')->toString());
        }

        // The operational queue: a poor review answered within a day reads
        // very differently from the same review answered in a month.
        if ($request->boolean('awaiting_response')) {
            $query->awaitingResponse();
        }

        if ($request->boolean('negative_only')) {
            $query->negative();
        }

        if (! $request->boolean('include_hidden')) {
            $query->visible();
        }

        return ReviewResource::collection(
            $query->orderByDesc('submitted_at')->paginate($this->perPage()),
        );
    }

    public function show(Review $review): ReviewResource
    {
        $this->authorize('view', $review);

        return new ReviewResource($review->load(['property', 'guest', 'reservation', 'responder', 'channelAccount', 'replyAction']));
    }

    /**
     * Ratings and response rate.
     */
    public function summary(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Review::class);

        $data = $request->validate([
            'property_id' => ['sometimes', 'string', 'size:26'],
            'property_ids' => ['sometimes', 'array'],
            'property_ids.*' => ['string', 'size:26'],
            'since' => ['sometimes', 'date'],
        ]);

        $properties = $this->propertyScope($request);

        return response()->json([
            'data' => $this->reviews->summary(
                $data['property_id'] ?? null,
                isset($data['since']) ? CarbonImmutable::parse($data['since']) : null,
                $properties,
            ) + ['trend' => $this->reviews->trend($properties)],
            'meta' => [
                // Said explicitly, because an average across channels that
                // rate out of 5 and out of 10 is meaningless unless everybody
                // knows it was normalised first.
                'note' => 'Averages are computed on a normalised 0-100 scale, because channels rate on different scales.',
            ],
        ]);
    }

    /**
     * Record a review taken by hand — a direct guest who emailed one in.
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Review::class);

        $data = $request->validate([
            'property_id' => ['required', 'string', 'size:26'],
            'reservation_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'guest_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'direction' => ['sometimes', 'in:guest_to_host,host_to_guest'],
            'rating' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'rating_scale' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'public_comment' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'private_comment' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'category_ratings' => ['sometimes', 'nullable', 'array'],
            'submitted_at' => ['sometimes', 'date'],
            'stay_date' => ['sometimes', 'nullable', 'date'],
        ]);

        $review = $this->reviews->import($data + ['source' => 'direct']);

        return (new ReviewResource($review))->response()->setStatusCode(201);
    }

    /**
     * Reply to a guest.
     *
     * Posted to the channel the review is on where it takes replies, and the
     * answer says how that went: `reply_status` posted, or failed with the
     * channel's reason in `reply_error`. Refused with 422, before anything is
     * sent, for a review Airbnb is hiding or one already answered there.
     */
    public function respond(Request $request, Review $review): ReviewResource|JsonResponse
    {
        $this->authorize('respond', $review);

        $data = $request->validate([
            'response' => ['required', 'string', 'max:5000'],
        ]);

        try {
            $review = $this->reviews->respond($review, $data['response'], $this->currentUser());
        } catch (ReviewReplyRefused $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return new ReviewResource($review->load(['property', 'guest', 'channelAccount', 'replyAction']));
    }

    /**
     * Suppress a review in our own views.
     */
    public function hide(Request $request, Review $review): ReviewResource
    {
        $this->authorize('hide', $review);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        return new ReviewResource($this->reviews->hide($review, $data['reason']));
    }

    public function unhide(Review $review): ReviewResource
    {
        $this->authorize('hide', $review);

        return new ReviewResource($this->reviews->unhide($review));
    }

    /**
     * The properties a list or summary covers: those the request names, or
     * else those chosen on the Reviews screen; narrowed to what a restricted
     * member may see. Null is every property.
     *
     * @return list<string>|null
     */
    private function propertyScope(Request $request): ?array
    {
        $asked = $request->input('property_ids');
        $chosen = is_array($asked) && $asked !== []
            ? array_values(array_filter($asked, 'is_string'))
            : ReviewPreference::selectedPropertyIds();

        $restricted = app(AccessControl::class)->restrictedPropertyIds($this->currentUser());

        if ($restricted === null) {
            return $chosen;
        }

        return $chosen === null ? $restricted : array_values(array_intersect($chosen, $restricted));
    }
}
