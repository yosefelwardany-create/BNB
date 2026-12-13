<?php

declare(strict_types=1);

namespace App\Domain\Operations\Support;

use App\Domain\Operations\Models\Task;
use App\Domain\Properties\Models\PropertyHelper;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;

/**
 * The people running a turnover's day, who hear what its cleaner does:
 * whoever holds `tasks.view` and may see the property, and the property's own
 * manager where one is named on it. Never the person who did it, never a
 * guest.
 */
final class TurnoverStaff
{
    public function __construct(private readonly AccessControl $access) {}

    /**
     * @return list<User>
     */
    public function toTell(Task $task, User $except): array
    {
        $organizationId = (string) $task->organization_id;
        $propertyId = (string) $task->property_id;

        $memberships = Membership::query()
            ->withoutGlobalScope('organization')
            ->with('user')
            ->where('organization_id', $organizationId)
            ->where('status', 'active')
            ->get();

        $managers = PropertyHelper::query()
            ->where('property_id', $propertyId)
            ->where('role', PropertyHelper::ROLE_MANAGER)
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        $told = [];

        foreach ($memberships as $membership) {
            $user = $membership->user;

            if ($user === null || $user->getKey() === $except->getKey() || isset($told[$user->getKey()])) {
                continue;
            }

            $runsTheDay = $this->access->allows($user, 'tasks.view', $organizationId)
                && $this->mayReach($user, $organizationId, $propertyId);

            if (! $runsTheDay && ! in_array((string) $user->getKey(), $managers, true)) {
                continue;
            }

            $told[$user->getKey()] = $user;
        }

        return array_values($told);
    }

    private function mayReach(User $user, string $organizationId, string $propertyId): bool
    {
        $allowed = $this->access->restrictedPropertyIds($user, $organizationId);

        return $allowed === null || in_array($propertyId, $allowed, true);
    }
}
