<?php

declare(strict_types=1);

namespace App\Domain\Operations\Board;

use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Enums\PropertyStatus;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;

/**
 * Whether the bots may change the Operations board.
 *
 * Two switches, both of which must be on: the organization's (one switch for
 * the whole board, on unless somebody turns it off) and the property's agent
 * (switched on in the agent's own settings). Turning either off stops the
 * bots from changing anything further; nothing they already did is reverted.
 */
final class BotSettings
{
    public const KEY = 'operations.bots_enabled';

    public function __construct(private readonly AccessControl $access) {}

    public function enabled(Organization $organization): bool
    {
        return (bool) $organization->setting(self::KEY, true);
    }

    public function set(Organization $organization, bool $enabled): void
    {
        $organization->putSetting(self::KEY, $enabled);
        $organization->save();
    }

    /**
     * Whether this property's agent may change the board now.
     */
    public function mayAct(Property $property, ?Organization $organization = null): bool
    {
        $organization ??= $property->relationLoaded('organization')
            ? $property->organization
            : Organization::query()->find($property->organization_id);

        if ($organization === null || ! $this->enabled($organization)) {
            return false;
        }

        if ($property->trashed() || $property->status === PropertyStatus::Archived) {
            return false;
        }

        return AgentRefs::brief($property)->enabled;
    }

    /**
     * Who may switch the bots on or off: somebody who runs the whole board, or
     * who may change the organization's settings.
     */
    public function canManage(User $user, Organization $organization): bool
    {
        if ($this->access->allows($user, 'organization.update', $organization)) {
            return true;
        }

        return $this->access->allows($user, 'tasks.view', $organization)
            && $this->access->allows($user, 'tasks.update', $organization)
            && $this->access->restrictedPropertyIds($user, $organization) === null;
    }
}
