<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Support;

use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;

/**
 * Who on the team should hear about something at one property.
 *
 * Everyone active in the organization holding a permission, less anyone whose
 * access is restricted to other properties, less whoever did the thing (they
 * know). The bell is per person, so a restricted member is never told about a
 * booking they cannot open.
 */
final class StaffRecipients
{
    public function __construct(private readonly AccessControl $access) {}

    /**
     * @param  list<string|null>  $except  user ids not to tell
     * @return list<User>
     */
    public function withPermission(string $organizationId, string $permission, ?string $propertyId, array $except = []): array
    {
        $users = [];

        $memberships = Membership::query()
            ->withoutGlobalScope('organization')
            ->with('user')
            ->where('organization_id', $organizationId)
            ->where('status', 'active')
            ->get();

        foreach ($memberships as $membership) {
            $user = $membership->user;

            if ($user === null || in_array($user->getKey(), $except, true) || isset($users[$user->getKey()])) {
                continue;
            }

            if (! $this->access->allows($user, $permission, $organizationId)) {
                continue;
            }

            $allowed = $this->access->restrictedPropertyIds($user, $organizationId);

            if ($allowed !== null && ($propertyId === null || ! in_array($propertyId, $allowed, true))) {
                continue;
            }

            $users[$user->getKey()] = $user;
        }

        return array_values($users);
    }

    /**
     * Whether one person may see the property at all.
     */
    public function canSeeProperty(User $user, string $organizationId, ?string $propertyId): bool
    {
        $allowed = $this->access->restrictedPropertyIds($user, $organizationId);

        return $allowed === null || ($propertyId !== null && in_array($propertyId, $allowed, true));
    }
}
