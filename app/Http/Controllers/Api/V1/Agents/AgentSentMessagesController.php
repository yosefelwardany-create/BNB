<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Agents;

use App\Domain\Agents\Services\AgentSentMessages;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The agents' activity log: how many messages each agent sent, day by day,
 * and each message with what it was answering.
 *
 * It quotes guests and replies, so it needs sight of the inbox
 * (`messages.view`, checked by the route and by the conversation policy here)
 * as well as of the properties; a member limited to some properties sees only
 * their agents, as the inbox and the hub do. One property's agent is asked for
 * with `property_id`; one the person may not see is not found.
 *
 * The period is calendar days on the account's clock, `from` and `to`
 * inclusive (or `days` up to `to`), the last 14 days unless asked; at most 92
 * days at once.
 */
class AgentSentMessagesController extends Controller
{
    private const DEFAULT_DAYS = 14;

    private const MAX_DAYS = 92;

    public function __construct(
        private readonly AgentSentMessages $sent,
        private readonly AccessControl $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Conversation::class);
        $this->authorize('viewAny', Property::class);

        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            // Instead of `from`: this many days up to and including `to`.
            'days' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_DAYS],
            'property_id' => ['sometimes', 'string', 'max:64'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $timezone = $this->timezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'], $timezone)->startOfDay() : $today;
        $from = isset($data['from'])
            ? CarbonImmutable::parse($data['from'], $timezone)->startOfDay()
            : $to->subDays((int) ($data['days'] ?? self::DEFAULT_DAYS) - 1);

        abort_if($from->diffInDays($to) + 1 > self::MAX_DAYS, 422, 'Ask for at most '.self::MAX_DAYS.' days at once.');

        $restricted = $this->access->restrictedPropertyIds($this->currentUser());
        $propertyId = $data['property_id'] ?? null;

        if ($propertyId !== null) {
            // Not this account's, or not one this person may see: not found,
            // the same answer either way.
            $property = Property::query()->whereKey($propertyId)->firstOrFail();
            abort_if($restricted !== null && ! in_array($property->getKey(), $restricted, true), 404);
            $this->authorize('view', $property);
        }

        $until = $to->addDay();
        $query = $this->sent->query($from, $until, $restricted, $propertyId);
        $counts = $this->sent->counts($query, $from, $until, $timezone);
        $page = $this->sent->page($query, (int) ($data['per_page'] ?? 25), (int) ($data['page'] ?? 1));

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'timezone' => $timezone,
                'total' => $page->total(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'days' => $counts['days'],
                'agents' => $counts['agents'],
            ],
        ]);
    }

    /** The account's own clock, which the days are counted on. */
    private function timezone(): string
    {
        $zone = $this->organization()->timezone ?? 'UTC';

        return in_array($zone, timezone_identifiers_list(), true) ? $zone : 'UTC';
    }
}
