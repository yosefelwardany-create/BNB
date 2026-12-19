<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Operations\Board\AgentRefs;
use App\Domain\Operations\Models\TaskChange;
use App\Domain\Properties\Models\Property;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One change to a card on the Operations board: who made it (a bot, a person
 * or Habitat), what it touched before and after, why, and where it came from.
 *
 * Whether it can be undone is worked out by the caller, who knows the card
 * and the person asking, and handed in.
 *
 * @mixin TaskChange
 */
class CardChangeResource extends JsonResource
{
    public function __construct(TaskChange $resource, private readonly bool $canUndo = false)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        /** @var TaskChange $change */
        $change = $this->resource;

        return [
            'id' => $change->getKey(),
            'task_id' => $change->task_id,
            'at' => $change->created_at?->toIso8601String(),
            'actor' => self::actor($change),
            'action' => $change->action,
            'rule' => $change->rule,
            'summary' => $change->summary,
            'reason' => $change->reason,
            'before' => $change->before,
            'after' => $change->after,
            'source' => self::source($change, $request),
            'can_undo' => $this->canUndo,
            'undone_at' => $change->undone_at?->toIso8601String(),
            'undoes_change_id' => $change->undoes_change_id,
        ];
    }

    /**
     * @return array{type: string, id: string|null, name: string, agent: array<string, mixed>|null}
     */
    public static function actor(TaskChange $change): array
    {
        $agent = null;

        if ($change->actor_type === TaskChange::ACTOR_AGENT && $change->actor_id !== null) {
            $property = $change->relationLoaded('agentProperty')
                ? $change->getRelation('agentProperty')
                : Property::query()->withTrashed()->find($change->actor_id);

            $agent = $property instanceof Property ? AgentRefs::ref($property) : null;
        }

        return [
            'type' => $change->actor_type,
            'id' => $change->actor_id,
            'name' => $change->actor_name,
            'agent' => $agent,
        ];
    }

    /**
     * Where the change came from, when the person reading may open it: a
     * guest thread needs the inbox, a booking needs the reservations.
     *
     * @return array{type: string, id: string, label: string, url: string}|null
     */
    public static function source(TaskChange $change, Request $request): ?array
    {
        if ($change->source_type === null || $change->source_id === null
            || ! CardResource::mayOpenSource($change->source_type, $request)) {
            return null;
        }

        return [
            'type' => $change->source_type,
            'id' => $change->source_id,
            'label' => (string) $change->source_label,
            'url' => (string) $change->source_url,
        ];
    }
}
