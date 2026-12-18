<?php

declare(strict_types=1);

namespace App\Domain\Operations\Board;

use App\Domain\Operations\Models\TaskChange;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;

/**
 * Who made a change to a card: a property's agent, a person, or Habitat itself.
 */
final class Actor
{
    private function __construct(
        public readonly string $type,
        public readonly ?string $id,
        public readonly string $name,
        public readonly ?Property $agent = null,
        public readonly ?User $user = null,
    ) {}

    public static function user(User $user): self
    {
        $name = trim(sprintf('%s %s', (string) $user->first_name, (string) $user->last_name));

        return new self(TaskChange::ACTOR_USER, $user->getKey(), $name !== '' ? $name : 'A team member', user: $user);
    }

    /** A property's agent, named as people know it. */
    public static function agent(Property $property): self
    {
        return new self(TaskChange::ACTOR_AGENT, $property->getKey(), AgentRefs::actorName($property), agent: $property);
    }

    public static function system(): self
    {
        return new self(TaskChange::ACTOR_SYSTEM, null, 'Habitat');
    }

    public function isAgent(): bool
    {
        return $this->type === TaskChange::ACTOR_AGENT;
    }

    public function isUser(): bool
    {
        return $this->type === TaskChange::ACTOR_USER;
    }

    /**
     * @return array{type: string, id: string|null, name: string}
     */
    public function stamp(): array
    {
        return ['type' => $this->type, 'id' => $this->id, 'name' => $this->name];
    }
}
