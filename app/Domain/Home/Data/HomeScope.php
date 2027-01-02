<?php

declare(strict_types=1);

namespace App\Domain\Home\Data;

use App\Domain\Home\Services\HomeScopes;
use App\Domain\Properties\Models\Property;
use Illuminate\Support\Collection;

/**
 * Who a message is for: everything the person may see, one agent, or a group
 * they chose. Made only by {@see HomeScopes}, which
 * checks every property in it against what the person may see right now.
 */
final readonly class HomeScope
{
    public const HABITAT = 'habitat';

    public const AGENT = 'agent';

    public const GROUP = 'group';

    public const MODES = [self::HABITAT, self::AGENT, self::GROUP];

    /** @param  Collection<int, Property>  $properties */
    public function __construct(public string $mode, public Collection $properties, public ?HomeRecord $record = null) {}

    public function isHabitat(): bool
    {
        return $this->mode === self::HABITAT;
    }

    public function isGroup(): bool
    {
        return $this->mode === self::GROUP;
    }

    /** The one agent being spoken to, when it is one. */
    public function agent(): ?Property
    {
        return $this->mode === self::AGENT ? $this->properties->first() : null;
    }

    /** @return list<string> */
    public function ids(): array
    {
        return $this->properties->pluck('id')->values()->all();
    }

    /**
     * The focus as it is stored and sent: Habitat's properties are left out,
     * because "everything I may see" is worked out each time.
     *
     * @return array{mode: string, property_ids: list<string>, record: array<string, string>|null}
     */
    public function focus(): array
    {
        return [
            'mode' => $this->mode,
            'property_ids' => $this->isHabitat() ? [] : $this->ids(),
            'record' => $this->record?->toArray(),
        ];
    }
}
