<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Agents;

use App\Domain\Agents\Services\AgentRoster;
use App\Domain\Agents\Services\AgentSettings;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Every agent at once: the cards at the top of the Agents page, and the
 * switches that flip one common setting on several of them.
 *
 * Reading follows the property list's rules — a member limited to some
 * properties sees only their agents. Changing goes through
 * {@see AgentSettings}, the road a single property's settings form takes, so
 * one switch flipped here is checked, stamped and audited exactly as if it had
 * been flipped there. Nothing here sends a message.
 */
class AgentHubController extends Controller
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly AgentSettings $settings,
    ) {}

    public function index(AgentRoster $roster): JsonResponse
    {
        $this->authorize('viewAny', Property::class);

        $user = $this->currentUser();

        // The counts say an agent needs somebody; who the guest is and what was
        // said is the inbox's to show, so it is named only for those who may
        // read the inbox.
        $inbox = Gate::forUser($user)->allows('viewAny', Conversation::class);

        return response()->json([
            'data' => $roster->list($this->access->restrictedPropertyIds($user), $inbox),
            'meta' => [
                'inbox_items_visible' => $inbox,
                'switches' => array_map(
                    static fn (string $key, string $label): array => ['key' => $key, 'label' => $label],
                    array_keys(AgentSettings::SWITCHES),
                    array_values(AgentSettings::SWITCHES),
                ),
            ],
        ]);
    }

    /**
     * Flip one switch on several agents, and report each one separately.
     *
     * Each agent is authorised and checked on its own, so a batch where one
     * property is out of reach or not ready changes the rest and says which
     * was left alone and why. That is the honest shape for a batch: all or
     * nothing would make one unfinished agent block the switch on twenty.
     */
    public function bulk(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'property_ids' => ['required', 'array', 'min:1', 'max:200'],
            'property_ids.*' => ['required', 'string', 'distinct', 'max:64'],
            'setting' => ['required', 'string', Rule::in(array_keys(AgentSettings::SWITCHES))],
            'value' => ['required', 'boolean'],
        ]);

        $user = $this->currentUser();
        $value = filter_var($validated['value'], FILTER_VALIDATE_BOOLEAN);

        // Tenant-scoped, so a property from another account is simply not
        // found, as it would be on the single settings route.
        $properties = Property::query()
            ->whereIn('id', $validated['property_ids'])
            ->get()
            ->keyBy(fn (Property $property): string => $property->getKey());

        $results = array_map(function (string $id) use ($properties, $user, $validated, $value): array {
            $property = $properties->get($id);

            if ($property === null) {
                return ['property_id' => $id, 'name' => null, 'ok' => false, 'changed' => false, 'reason' => 'This property was not found.'];
            }

            return [
                'property_id' => $id,
                'name' => $property->name,
                ...$this->settings->switch($user, $property, $validated['setting'], $value),
            ];
        }, array_values($validated['property_ids']));

        return response()->json([
            'data' => $results,
            'meta' => [
                'setting' => $validated['setting'],
                'value' => $value,
                'changed' => count(array_filter($results, static fn (array $result): bool => $result['changed'])),
                'refused' => count(array_filter($results, static fn (array $result): bool => ! $result['ok'])),
            ],
        ]);
    }
}
