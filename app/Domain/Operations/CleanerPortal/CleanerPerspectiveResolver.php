<?php

declare(strict_types=1);

namespace App\Domain\Operations\CleanerPortal;

use App\Domain\Organization\Models\Organization;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use App\Http\Middleware\RefuseCleanerPreviewWrites;

/**
 * Who the portal answers as, from the caller and `?view_as=`.
 *
 * Without `view_as`, the caller's own work. With it, only somebody who
 * assigns cleans (`tasks.assign`), and never a cleaner, may look: as a named
 * cleaner of this organisation (an active member holding the cleaner role),
 * or as `sample`. The preview then runs the very same scoped queries as that
 * cleaner, limited further to the host's own properties when the host is
 * limited to some. Writes carrying `view_as` never get this far: they are
 * refused by {@see RefuseCleanerPreviewWrites}.
 */
final class CleanerPerspectiveResolver
{
    public const PREVIEW_ONLY = 'Preview only: nothing is changed while viewing as a cleaner.';

    public function __construct(private readonly AccessControl $access) {}

    public function resolve(User $caller, Organization $organization, ?string $viewAs): CleanerPerspective
    {
        $viewAs = $viewAs === null ? null : trim($viewAs);

        if ($viewAs === null || $viewAs === '') {
            return CleanerPerspective::own(
                $caller,
                $this->teamIds($caller, $organization),
                $this->access->restrictedPropertyIds($caller, $organization),
            );
        }

        if (! $this->access->allows($caller, 'tasks.assign', $organization) || $this->isCleaner($caller, $organization)) {
            abort(403, 'Only somebody who assigns cleans can view the portal as a cleaner.');
        }

        if ($viewAs === CleanerPerspective::SAMPLE) {
            return CleanerPerspective::sample($caller);
        }

        $membership = $this->cleanerMembership($viewAs, $organization);

        abort_if($membership === null || $membership->user === null, 404, 'There is no cleaner with that id in this organisation.');

        $cleaner = $membership->user;

        return CleanerPerspective::previewOf(
            $cleaner,
            $caller,
            $this->teamIds($cleaner, $organization),
            self::intersect(
                $this->access->restrictedPropertyIds($cleaner, $organization),
                $this->access->restrictedPropertyIds($caller, $organization),
            ),
        );
    }

    private function cleanerMembership(string $userId, Organization $organization): ?Membership
    {
        if (strlen($userId) > 64) {
            return null;
        }

        return Membership::query()
            ->withoutGlobalScope('organization')
            ->with('user')
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->whereHas('roles', fn ($query) => $query->where('slug', RoleRegistry::CLEANER))
            ->first();
    }

    private function isCleaner(User $user, Organization $organization): bool
    {
        $membership = $this->access->membership($user, $organization);

        return $membership !== null
            && $membership->roles->contains(fn ($role): bool => $role->slug === RoleRegistry::CLEANER);
    }

    /** @return list<string> */
    private function teamIds(User $user, Organization $organization): array
    {
        return $user->memberships()
            ->where('organization_id', $organization->getKey())
            ->with('teams:id')
            ->get()
            ->flatMap(fn ($membership): array => $membership->teams->pluck('id')->all())
            ->map(fn (mixed $id): string => (string) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Both limits at once: null only when neither is limited.
     *
     * @param  list<string>|null  $a
     * @param  list<string>|null  $b
     * @return list<string>|null
     */
    private static function intersect(?array $a, ?array $b): ?array
    {
        if ($a === null) {
            return $b;
        }

        if ($b === null) {
            return $a;
        }

        return array_values(array_intersect($a, $b));
    }
}
