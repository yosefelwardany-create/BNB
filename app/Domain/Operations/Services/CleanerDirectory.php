<?php

declare(strict_types=1);

namespace App\Domain\Operations\Services;

use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\PropertyHelper;
use App\Domain\Users\Enums\MembershipStatus;
use App\Domain\Users\Enums\UserStatus;
use App\Domain\Users\Models\Invitation;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who the account's cleaners are, and who cleans where.
 *
 * "A cleaner" is a member of the account holding the system `cleaner` role.
 * "Who cleans where" is the property's cleaner helpers (`property_helpers`
 * with role `cleaner`), ranked: the primary first, then the backups in
 * order. A helper with no login (a phone number somebody keeps) is kept and
 * shown, but nothing can be assigned to it.
 *
 * Everything here reads; {@see CleanerAssignments} and {@see CleanerAccounts}
 * write.
 */
class CleanerDirectory
{
    public const PRIMARY = 'primary';

    public const BACKUP = 'backup';

    /**
     * Every membership in the account holding the cleaner role, whatever its
     * status, with its user.
     *
     * @return Collection<int, Membership>
     */
    public function memberships(Organization $organization): Collection
    {
        return $this->cleanerMemberships($organization)->with('user')->get();
    }

    /**
     * The cleaners who can work today: an active membership and an active
     * login.
     *
     * @return Collection<int, Membership>
     */
    public function active(Organization $organization): Collection
    {
        return $this->memberships($organization)
            ->filter(fn (Membership $membership): bool => $this->isActive($membership))
            ->values();
    }

    /** One cleaner of the account, by their user id, whatever their status. */
    public function membership(Organization $organization, string $userId): ?Membership
    {
        return $this->cleanerMemberships($organization)
            ->with('user')
            ->where('user_id', $userId)
            ->first();
    }

    /**
     * Invitations to join as a cleaner that can still be accepted.
     *
     * @return Collection<int, Invitation>
     */
    public function invitations(Organization $organization): Collection
    {
        return Invitation::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->pending()
            ->whereHas('roles', fn (Builder $query) => $this->cleanerRole($query))
            ->latest()
            ->get();
    }

    public function invitation(Organization $organization, string $id): ?Invitation
    {
        return $this->invitations($organization)->firstWhere('id', $id);
    }

    public function isActive(Membership $membership): bool
    {
        return $membership->status === MembershipStatus::Active
            && $membership->user !== null
            && $membership->user->status === UserStatus::Active;
    }

    /**
     * A property's cleaner helpers in rank order: the primary first, then the
     * backups by position. Rows with no login are included; callers decide
     * whether they count.
     *
     * @param  list<string>  $propertyIds
     * @return Collection<string, Collection<int, PropertyHelper>> keyed by property id
     */
    public function rankedHelpers(array $propertyIds): Collection
    {
        if ($propertyIds === []) {
            return collect();
        }

        return PropertyHelper::query()
            ->whereIn('property_id', $propertyIds)
            ->where('role', PropertyHelper::ROLE_CLEANER)
            ->with('user')
            ->orderByDesc('is_primary')
            ->orderBy('position')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->groupBy('property_id');
    }

    /**
     * The rank each login holds at one property, from its ranked helpers.
     *
     * Only the first row can be the primary, and only when it says so: a
     * second row marked primary (an old list edited by hand) reads as the
     * first backup rather than as a second primary.
     *
     * @param  Collection<int, PropertyHelper>  $helpers  in rank order
     * @return array<string, array{rank: string, order: int}> keyed by user id
     */
    public function ranks(Collection $helpers): array
    {
        $ranks = [];
        $order = 0;

        foreach ($helpers->values() as $index => $helper) {
            if ($helper->user_id === null || isset($ranks[$helper->user_id])) {
                continue;
            }

            $ranks[(string) $helper->user_id] = [
                'rank' => $index === 0 && $helper->is_primary ? self::PRIMARY : self::BACKUP,
                'order' => $order++,
            ];
        }

        return $ranks;
    }

    /**
     * Which properties each of these cleaners covers, and as what.
     *
     * Two queries whatever the number of cleaners: the rows naming them, then
     * every cleaner row at those properties so each rank is read in context.
     *
     * @param  list<string>  $userIds
     * @return array<string, list<array{id: string, name: string, rank: string}>> keyed by user id
     */
    public function coverage(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $propertyIds = PropertyHelper::query()
            ->where('role', PropertyHelper::ROLE_CLEANER)
            ->whereIn('user_id', $userIds)
            ->distinct()
            ->pluck('property_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        $covered = [];
        $helpers = $this->rankedHelpers($propertyIds);
        $properties = $helpers->isEmpty() ? collect() : Property::query()
            ->whereIn('id', $propertyIds)
            ->get(['id', 'name', 'internal_name', 'status'])
            ->keyBy('id');

        foreach ($helpers as $propertyId => $rows) {
            $property = $properties->get($propertyId);

            if ($property === null) {
                continue;
            }

            foreach ($this->ranks($rows) as $userId => $rank) {
                if (! in_array($userId, $userIds, true)) {
                    continue;
                }

                $covered[$userId][] = [
                    'id' => (string) $property->getKey(),
                    'name' => $property->displayName(),
                    'rank' => $rank['rank'],
                ];
            }
        }

        foreach ($covered as $userId => $list) {
            usort($list, fn (array $a, array $b): int => [$a['rank'] === self::PRIMARY ? 0 : 1, mb_strtolower($a['name'])]
                <=> [$b['rank'] === self::PRIMARY ? 0 : 1, mb_strtolower($b['name'])]);
            $covered[$userId] = $list;
        }

        return $covered;
    }

    /**
     * The options list every turnover picker reads (the cross-builder
     * contract): active cleaners only, the property's primary first, then its
     * backups in order, then everybody else by name. Without a property every
     * rank is null.
     *
     * @return list<array{id: string, name: string, initials: string, rank: string|null, active: bool}>
     */
    public function options(Organization $organization, ?string $propertyId = null): array
    {
        $ranks = $propertyId === null
            ? []
            : $this->ranks($this->rankedHelpers([$propertyId])->get($propertyId, collect()));

        return $this->active($organization)
            ->map(function (Membership $membership) use ($ranks): array {
                $userId = (string) $membership->user_id;
                $name = $membership->user->fullName() ?: $membership->user->email;

                return [
                    'id' => $userId,
                    'name' => $name,
                    'initials' => self::initials($name),
                    'rank' => $ranks[$userId]['rank'] ?? null,
                    'active' => true,
                    '_order' => $ranks[$userId]['order'] ?? PHP_INT_MAX,
                ];
            })
            ->sort(fn (array $a, array $b): int => [$a['_order'], mb_strtolower($a['name'])] <=> [$b['_order'], mb_strtolower($b['name'])])
            ->map(fn (array $row): array => array_diff_key($row, ['_order' => true]))
            ->values()
            ->all();
    }

    /** First letter of the first and the last word, as the avatars show. */
    public static function initials(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return '?';
        }

        $first = mb_substr($words[0], 0, 1);
        $last = count($words) > 1 ? mb_substr($words[count($words) - 1], 0, 1) : '';

        return mb_strtoupper($first.$last);
    }

    // ------------------------------------------------------------------

    /**
     * @return Builder<Membership>
     */
    private function cleanerMemberships(Organization $organization): Builder
    {
        return Membership::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->whereHas('user')
            ->whereHas('roles', fn (Builder $query) => $this->cleanerRole($query));
    }

    private function cleanerRole(Builder $query): Builder
    {
        return $query->where('roles.slug', RoleRegistry::CLEANER)->whereNull('roles.organization_id');
    }
}
