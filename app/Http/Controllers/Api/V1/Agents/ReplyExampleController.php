<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Agents;

use App\Domain\Agents\Models\AgentReplyExample;
use App\Domain\Properties\Models\Property;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * What a property's agent has learned from how staff answered guests.
 *
 * Readable by anybody who may see the property, like its activity; deleting
 * one is changing how the agent answers, so it takes `properties.update`.
 */
class ReplyExampleController extends Controller
{
    public function index(Property $property): JsonResponse
    {
        $this->authorize('view', $property);

        $examples = AgentReplyExample::query()
            ->where('property_id', $property->getKey())
            ->with('createdBy:id,first_name,last_name,email')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json([
            'data' => $examples->map(fn (AgentReplyExample $example): array => [
                'id' => $example->getKey(),
                'guest_text' => $example->guest_text,
                'staff_text' => $example->staff_text,
                'topics' => $example->topics ?? [],
                'conversation_id' => $example->conversation_id,
                'created_by' => $example->createdBy?->fullName(),
                'created_at' => $example->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    public function destroy(Property $property, string $example): JsonResponse
    {
        $this->authorize('update', $property);

        AgentReplyExample::query()
            ->where('property_id', $property->getKey())
            ->whereKey($example)
            ->firstOrFail()
            ->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }
}
