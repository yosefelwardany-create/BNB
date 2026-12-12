<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Agents;

use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Agents\Services\KnowledgeSharing;
use App\Domain\Properties\Models\Property;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Also add to other agents": one knowledge entry, copied to the agents a
 * person chose, after they have seen the text and the list.
 *
 * `preview` writes nothing and says, per agent, what sharing would do;
 * `store` does it. Both name the source by its entry, so what is shared is
 * exactly what that knowledge base holds, and each target is checked like a
 * manual save to it ({@see KnowledgeSharing}). Nothing here sends a message.
 */
class KnowledgeShareController extends Controller
{
    public function __construct(private readonly KnowledgeSharing $sharing) {}

    public function preview(Request $request): JsonResponse
    {
        [$source, $targets] = $this->source($request);

        return response()->json([
            'data' => $this->sharing->preview($this->currentUser(), $source, $targets),
            'meta' => $this->describe($source),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        [$source, $targets] = $this->source($request);
        $guestSafe = $request->validate(['guest_safe' => ['sometimes', 'boolean']])['guest_safe'] ?? null;

        $results = $this->sharing->share($this->currentUser(), $source, $targets, $guestSafe === null ? null : (bool) $guestSafe);

        return response()->json([
            'data' => $results,
            'meta' => [
                ...$this->describe($source),
                'added' => count(array_filter($results, static fn (array $row): bool => $row['status'] === KnowledgeSharing::ADDED)),
                'already_knew' => count(array_filter($results, static fn (array $row): bool => $row['status'] === KnowledgeSharing::ALREADY_KNOWS)),
                'refused' => count(array_filter($results, static fn (array $row): bool => ! $row['ok'])),
            ],
        ]);
    }

    /**
     * @return array{0: PropertyKnowledgeEntry, 1: list<string>}
     */
    private function source(Request $request): array
    {
        $data = $request->validate([
            'property_id' => ['required', 'string', 'max:64'],
            'entry_id' => ['required', 'string', 'max:64'],
            'target_property_ids' => ['required', 'array', 'min:1', 'max:200'],
            'target_property_ids.*' => ['required', 'string', 'distinct', 'max:64'],
        ]);

        // Tenant-scoped, and the person must be able to see where it is shared from.
        $property = Property::query()->whereKey($data['property_id'])->firstOrFail();
        $this->authorize('view', $property);

        $entry = PropertyKnowledgeEntry::query()
            ->where('property_id', $property->getKey())
            ->whereKey($data['entry_id'])
            ->firstOrFail();

        return [$entry->setRelation('property', $property), array_values($data['target_property_ids'])];
    }

    /**
     * @return array{entry_id: string, topic: string, content: string, guest_safe: bool, from_property_id: string}
     */
    private function describe(PropertyKnowledgeEntry $source): array
    {
        return [
            'entry_id' => $source->getKey(),
            // Exactly the text that is written: shown before, echoed after.
            'topic' => $source->topic,
            'content' => $source->content,
            'guest_safe' => (bool) $source->guest_safe,
            'from_property_id' => $source->property_id,
        ];
    }
}
