<?php

declare(strict_types=1);

namespace App\Domain\Operations\Board;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Properties\Models\Property;

/**
 * How a property's agent is shown on a card: its name, its face, its colour.
 *
 * An agent is identified by its property, the way the Agents screen identifies
 * it, and is named the way that screen names it: by the name its operator gave
 * it, or "Unnamed agent".
 */
final class AgentRefs
{
    public const UNNAMED = 'Unnamed agent';

    public static function brief(Property $property): AgentBrief
    {
        return AgentBrief::fromSettings(is_array($property->settings) ? $property->settings : null);
    }

    public static function name(Property $property): string
    {
        return self::brief($property)->botName ?? self::UNNAMED;
    }

    /**
     * The name history shows. "Unnamed agent" says nothing about which flat it
     * was, so a bot without a name is called after its property there.
     */
    public static function actorName(Property $property): string
    {
        return self::brief($property)->botName ?? sprintf('%s agent', $property->displayName());
    }

    /** Up to two letters, never empty: the bot's name, else its property's. */
    public static function initials(Property $property): string
    {
        $source = self::brief($property)->botName ?? $property->displayName();
        $words = preg_split('/[^\p{L}\p{N}]+/u', (string) $source, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $letters = '';

        foreach (array_slice($words, 0, 2) as $word) {
            $letters .= mb_strtoupper(mb_substr($word, 0, 1));
        }

        return $letters !== '' ? $letters : 'A';
    }

    /**
     * "name" is what the Agents screen calls the bot; "display_name" is what
     * its chat and history call it, so a chat with an unnamed bot is headed
     * with the name its answers use.
     *
     * @return array{id: string, name: string, display_name: string, property_id: string, property_name: string, avatar_url: string|null, avatar: string|null, initials: string, color: string|null, enabled: bool}
     */
    public static function ref(Property $property): array
    {
        $brief = self::brief($property);

        return [
            'id' => $property->getKey(),
            'name' => $brief->botName ?? self::UNNAMED,
            'display_name' => self::actorName($property),
            'property_id' => $property->getKey(),
            'property_name' => $property->displayName(),
            'avatar_url' => $brief->botAvatarUrl,
            'avatar' => $brief->botAvatar,
            'initials' => self::initials($property),
            'color' => is_string($property->color ?? null) && $property->color !== '' ? $property->color : null,
            'enabled' => $brief->enabled,
        ];
    }
}
