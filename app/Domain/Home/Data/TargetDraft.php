<?php

declare(strict_types=1);

namespace App\Domain\Home\Data;

use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Support\AgentNames;
use App\Domain\Properties\Models\Property;

/** One target of a change, as its preview will show it. */
final readonly class TargetDraft
{
    /**
     * @param  array{value: mixed, label: string|null}|null  $before
     * @param  array{value: mixed, label: string|null}|null  $after
     */
    public function __construct(
        public ?Property $property,
        public string $status,
        public ?array $before = null,
        public ?array $after = null,
        public ?string $reason = null,
        public ?string $recordType = null,
        public ?string $recordId = null,
        public ?string $recordLabel = null,
        public ?string $name = null,
    ) {}

    /** @return array<string, mixed> */
    public function attributes(): array
    {
        return [
            'property_id' => $this->property?->getKey(),
            'property_name' => $this->name ?? $this->property?->displayName() ?? 'This account',
            'agent_name' => $this->property === null ? null : AgentNames::bot($this->property),
            'record_type' => $this->recordType,
            'record_id' => $this->recordId,
            'record_label' => $this->recordLabel === null ? null : mb_substr($this->recordLabel, 0, 255),
            'status' => $this->status,
            'before' => $this->before,
            'after' => $this->after,
            'reason' => $this->reason,
        ];
    }

    public function isReady(): bool
    {
        return $this->status === HomeActionTarget::READY;
    }
}
