<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Agents;

use App\Domain\Agents\Models\AgentGroup;
use App\Domain\Agents\Services\AgentGroups;
use App\Domain\Properties\Models\Property;
use App\Http\Controllers\Controller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The account's named groups of agents: "the Lisbon flats".
 *
 * Reading needs sight of the properties; making, renaming, changing members
 * and deleting need `properties.update`, checked by the route. Somebody
 * limited to some properties sees, and changes, only those members
 * ({@see AgentGroups}). A group changes nothing by existing.
 */
class AgentGroupController extends Controller
{
    public function __construct(private readonly AgentGroups $groups) {}

    public function index(): JsonResponse
    {
        $this->authorize('viewAny', Property::class);

        return response()->json(['data' => $this->groups->list($this->currentUser())]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:'.AgentGroup::MAX_NAME],
            'property_ids' => ['required', 'array', 'min:1', 'max:200'],
            'property_ids.*' => ['required', 'string', 'distinct', 'max:64'],
        ]);

        return response()->json(['data' => $this->groups->create($this->currentUser(), $data['name'], $data['property_ids'])], 201);
    }

    public function update(Request $request, string $group): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:'.AgentGroup::MAX_NAME],
            'property_ids' => ['sometimes', 'array', 'min:1', 'max:200'],
            'property_ids.*' => ['required', 'string', 'distinct', 'max:64'],
        ]);

        return response()->json(['data' => $this->groups->update(
            $this->currentUser(),
            $this->find($group),
            $data['name'] ?? null,
            $data['property_ids'] ?? null,
        )]);
    }

    public function destroy(string $group): JsonResponse
    {
        try {
            $this->groups->delete($this->currentUser(), $this->find($group));
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['data' => ['deleted' => true]]);
    }

    private function find(string $id): AgentGroup
    {
        // Tenant-scoped: another account's group is simply not found.
        return AgentGroup::query()->whereKey($id)->firstOrFail();
    }
}
