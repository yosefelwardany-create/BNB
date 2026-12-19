<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Revenue;

use App\Domain\Pricing\Assistant\Data\PropertyInsight;
use App\Domain\Pricing\Assistant\Data\Suggestion;
use App\Domain\Pricing\Assistant\PricingAlgorithm;
use App\Domain\Pricing\Assistant\PricingAssistant;
use App\Domain\Pricing\Assistant\PricingBot;
use App\Domain\Pricing\Assistant\SuggestionBatches;
use App\Domain\Pricing\Models\PricingAssistantBatch;
use App\Domain\Pricing\Models\PricingAssistantRun;
use App\Domain\Pricing\Models\PricingAssistantThread;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pricing\AcceptSuggestionsRequest;
use App\Http\Requests\Pricing\AskPricingBotRequest;
use App\Http\Requests\Pricing\SuggestPricingRequest;
use App\Http\Requests\Pricing\UndoSuggestionBatchRequest;
use App\Http\Resources\Pricing\PricingAssistantBatchResource;
use App\Http\Resources\Pricing\PricingAssistantMessageResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The pricing bot: insights, suggestions, accepted batches with their undo,
 * and the chat. See routes/api/pricing-assistant.php for who may do what.
 */
class PricingAssistantController extends Controller
{
    /** Batches the history shows. */
    private const HISTORY = 50;

    public function __construct(
        private readonly PricingAssistant $assistant,
        private readonly SuggestionBatches $batches,
        private readonly PricingBot $bot,
        private readonly AccessControl $access,
    ) {}

    public function insights(Request $request): JsonResponse
    {
        $data = $request->validate(['property_id' => ['sometimes', 'nullable', 'string', 'max:64']]);
        $property = $this->property($data['property_id'] ?? null);
        $properties = $property !== null ? collect([$property]) : $this->assistant->properties($this->currentUser());

        return response()->json([
            'data' => array_map(fn (PropertyInsight $insight): array => $insight->toArray(), $this->assistant->insights($properties)),
        ]);
    }

    public function suggestions(SuggestPricingRequest $request): JsonResponse
    {
        $user = $this->currentUser();
        $ids = $request->validated('property_ids');
        $properties = $this->assistant->properties($user, $ids === null ? null : array_values($ids));

        if ($ids !== null && $properties->count() !== count(array_unique($ids))) {
            abort(404, 'Property not found.');
        }

        $result = $this->assistant->suggest($user, $properties, (int) ($request->validated('horizon_days') ?? PricingAlgorithm::DEFAULT_HORIZON));

        return response()->json(['data' => [
            'run_id' => $result['run']->getKey(),
            'generated_at' => $result['run']->generated_at?->toIso8601String(),
            'expires_at' => $result['run']->expires_at?->toIso8601String(),
            'suggestions' => array_map(fn (Suggestion $suggestion): array => $suggestion->toArray(), $result['suggestions']),
            'notes' => $result['notes'],
        ]]);
    }

    public function batches(): JsonResponse
    {
        $user = $this->currentUser();
        $restricted = $this->access->restrictedPropertyIds($user);

        $batches = PricingAssistantBatch::query()
            ->with(['createdBy', 'undoneBy', 'entries'])
            ->orderByDesc('id')
            ->limit(self::HISTORY * 2)
            ->get()
            ->filter(fn (PricingAssistantBatch $batch): bool => $restricted === null || array_diff((array) $batch->property_ids, $restricted) === [])
            ->take(self::HISTORY)
            ->values();

        $oldest = $batches->last();
        $applied = $oldest === null ? collect() : PricingAssistantBatch::query()
            ->where('status', PricingAssistantBatch::STATUS_APPLIED)
            ->where('id', '>', $oldest->getKey())
            ->with('entries')
            ->get();

        return response()->json([
            'data' => $batches->map(fn (PricingAssistantBatch $batch): array => (new PricingAssistantBatchResource($batch))
                ->blockedBy($this->batches->undoBlockedReason($batch, $applied))
                ->resolve(request()))->all(),
        ]);
    }

    public function accept(AcceptSuggestionsRequest $request): JsonResponse
    {
        $user = $this->currentUser();
        $run = PricingAssistantRun::query()->find($request->validated('run_id'));

        if ($run === null) {
            throw ValidationException::withMessages(['run_id' => 'These suggestions are no longer available. Ask the pricing bot for fresh ones.']);
        }

        $batch = $this->batches->apply($run, array_values($request->validated('suggestion_ids')), $user);

        return (new PricingAssistantBatchResource($batch))
            ->blockedBy(null)
            ->response()
            ->setStatusCode(201);
    }

    public function undo(UndoSuggestionBatchRequest $request, PricingAssistantBatch $batch): JsonResponse
    {
        $this->authorize('undo', $batch);

        $batch = $this->batches->undo($batch, $this->currentUser(), (bool) ($request->validated('force') ?? false));

        return (new PricingAssistantBatchResource($batch))->response();
    }

    public function chat(Request $request): JsonResponse
    {
        $data = $request->validate(['property_id' => ['sometimes', 'nullable', 'string', 'max:64']]);
        $thread = $this->existingThread($this->property($data['property_id'] ?? null));

        return response()->json(['data' => [
            'messages' => $thread === null ? [] : PricingAssistantMessageResource::collection($this->bot->messages($thread))->resolve($request),
        ]]);
    }

    public function ask(AskPricingBotRequest $request): JsonResponse
    {
        $property = $this->property($request->validated('property_id'));
        $messages = $this->bot->ask($this->currentUser(), $property, (string) $request->validated('message'));

        return response()->json(['data' => [
            'messages' => PricingAssistantMessageResource::collection(collect($messages))->resolve($request),
        ]]);
    }

    public function clear(Request $request): JsonResponse
    {
        $data = $request->validate(['property_id' => ['sometimes', 'nullable', 'string', 'max:64']]);
        $thread = $this->existingThread($this->property($data['property_id'] ?? null));

        if ($thread !== null) {
            $this->bot->clear($thread);
        }

        return response()->json(['data' => ['messages' => []]]);
    }

    /**
     * A property the person may see, or null for "all of them". Another
     * organization's property, or one outside the person's restriction,
     * reads as not found.
     */
    private function property(?string $id): ?Property
    {
        if ($id === null || $id === '') {
            return null;
        }

        $property = $this->assistant->properties($this->currentUser(), [$id])->first();

        abort_if($property === null, 404, 'Property not found.');

        return $property;
    }

    private function existingThread(?Property $property): ?PricingAssistantThread
    {
        return PricingAssistantThread::query()
            ->where('user_id', $this->currentUser()->getKey())
            ->where('scope_key', $property?->getKey() ?? PricingAssistantThread::ALL)
            ->first();
    }
}
