<?php

declare(strict_types=1);

namespace App\Domain\Home\Data;

use App\Domain\Home\Support\AgentNames;
use App\Domain\Home\Support\Words;
use App\Domain\Properties\Models\Property;
use Carbon\CarbonImmutable;

/**
 * One thing that needs a person, from a live record.
 *
 * It has no "read" state on purpose: it stays while the record does, and goes
 * when the record clears, whoever looked at it in between.
 */
final readonly class Attention
{
    public const GUEST_WAITING = 'guest_waiting';

    public const UNCHECKED_ARRIVAL = 'unchecked_arrival';

    public const CHANGE_REQUEST = 'change_request';

    public const AGENT_APPROVAL = 'agent_approval';

    public const LEARNING = 'learning';

    public const CHANNEL_ERROR = 'channel_error';

    public const REVIEWS = 'reviews';

    /** Comes forward in the room. */
    public const INTERRUPT = 'interrupt';

    /** Waits in the list. */
    public const QUIET = 'quiet';

    /** @param  list<string>  $records  The rows behind it, most urgent first. */
    public function __construct(
        public string $kind,
        public string $severity,
        public ?Property $property,
        public string $title,
        public string $explanation,
        public string $href,
        public array $records = [],
        public int $count = 1,
        public ?CarbonImmutable $deadline = null,
        public ?CarbonImmutable $since = null,
    ) {}

    /**
     * The same while the same kind of thing waits at the same property, so a
     * notification somebody waved away does not come back as a new one.
     */
    public function key(): string
    {
        return $this->kind.':'.($this->property?->getKey() ?? 'account');
    }

    public function interrupts(): bool
    {
        return $this->severity === self::INTERRUPT;
    }

    /** A guest without an answer, or a door about to open on a place nobody checked. */
    public function urgent(): bool
    {
        return in_array($this->kind, [self::GUEST_WAITING, self::UNCHECKED_ARRIVAL], true);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key(),
            'kind' => $this->kind,
            'severity' => $this->severity,
            'urgent' => $this->urgent(),
            'property_id' => $this->property?->getKey(),
            'property_name' => $this->property?->displayName(),
            'agent_name' => $this->property === null ? null : AgentNames::bot($this->property),
            'photo_url' => $this->property?->relationLoaded('coverPhoto') ? $this->property->coverPhoto?->url() : null,
            'title' => $this->title,
            'explanation' => $this->explanation,
            'deadline_at' => $this->deadline?->toIso8601String(),
            'deadline_local' => $this->deadline === null || $this->property === null ? null : Words::localTime($this->deadline, $this->property),
            'since' => $this->since?->toIso8601String(),
            'count' => $this->count,
            'href' => $this->href,
        ];
    }
}
