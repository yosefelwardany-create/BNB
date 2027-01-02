<?php

declare(strict_types=1);

namespace App\Domain\Home\Support;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Properties\Models\Property;
use Illuminate\Support\Collection;

/** What to call an agent and its property, the same way everywhere on Home. */
final class AgentNames
{
    public static function bot(Property $property): ?string
    {
        $name = AgentBrief::fromSettings($property->settings)->botName;

        return $name === null || trim($name) === '' ? null : trim($name);
    }

    /** "Ada", or "The agent at Loft" when nobody has named it. */
    public static function speaker(Property $property): string
    {
        return self::bot($property) ?? 'The agent at '.$property->displayName();
    }

    /** @return array{id: string, name: string, agent_name: string|null} */
    public static function reference(Property $property): array
    {
        return ['id' => (string) $property->getKey(), 'name' => $property->displayName(), 'agent_name' => self::bot($property)];
    }

    /**
     * "Loft", "Loft and Studio", "Loft, Studio and 3 more".
     *
     * @param  Collection<int, Property>  $properties
     */
    public static function some(Collection $properties, int $most = 3): string
    {
        return Words::list($properties->map(fn (Property $property): string => $property->displayName())->values()->all(), $most);
    }
}
