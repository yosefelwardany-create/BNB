<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\Models\AgentGroup;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Named groups of agents, per account, as each person may see them.
 *
 * A group is a shortcut for choosing: it grants nothing, and whatever is done
 * to its agents is checked per property. Somebody limited to some properties
 * sees only those members, and a group with none of theirs not at all. When
 * they change a group's members, the ones they cannot see stay as they were —
 * a colleague's group is not theirs to empty by accident — and a group holding
 * agents they cannot see is not theirs to delete.
 */
class AgentGroups
{
    public const MAX_GROUPS = 100;

    public function __construct(private readonly AccessControl $access) {}

    /**
     * The account's groups, each narrowed to the members this person may see.
     *
     * @return list<array{id: string, name: string, property_ids: list<string>, created_by: string|null, updated_at: string|null}>
     */
    public function list(User $user): array
    {
        $visible = $this->visibleIds($user);

        return AgentGroup::query()
            ->with('createdBy:id,first_name,last_name')
            ->orderBy('name')
            ->limit(self::MAX_GROUPS)
            ->get()
            ->map(fn (AgentGroup $group): ?array => $this->present($group, $visible))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $propertyIds
     * @return array{id: string, name: string, property_ids: list<string>, created_by: string|null, updated_at: string|null}
     */
    public function create(User $user, string $name, array $propertyIds): array
    {
        $name = $this->cleanName($name);
        $this->assertUniqueName($name);

        if (AgentGroup::query()->count() >= self::MAX_GROUPS) {
            throw ValidationException::withMessages(['name' => 'This account already has '.self::MAX_GROUPS.' groups. Delete one first.']);
        }

        $members = $this->checkedMembers($user, $propertyIds);

        $group = AgentGroup::query()->create([
            'name' => $name,
            'property_ids' => $members,
            'created_by_id' => $user->getKey(),
            'updated_by_id' => $user->getKey(),
        ]);

        return (array) $this->present($group->load('createdBy'), $this->visibleIds($user));
    }

    /**
     * Rename it, change its members, or both. Members this person cannot see
     * are kept.
     *
     * @param  list<string>|null  $propertyIds
     * @return array{id: string, name: string, property_ids: list<string>, created_by: string|null, updated_at: string|null}
     */
    public function update(User $user, AgentGroup $group, ?string $name, ?array $propertyIds): array
    {
        $visible = $this->visibleIds($user);
        $this->assertCanSee($group, $visible);

        if ($name !== null) {
            $name = $this->cleanName($name);
            $this->assertUniqueName($name, $group);
            $group->name = $name;
        }

        if ($propertyIds !== null) {
            $chosen = $this->checkedMembers($user, $propertyIds);
            $hidden = $visible === null ? [] : array_values(array_diff($group->members(), $visible));
            $group->property_ids = array_values(array_unique([...$hidden, ...$chosen]));
        }

        $group->updated_by_id = $user->getKey();
        $group->save();

        return (array) $this->present($group->load('createdBy'), $visible);
    }

    /**
     * @throws AuthorizationException
     */
    public function delete(User $user, AgentGroup $group): void
    {
        $visible = $this->visibleIds($user);
        $this->assertCanSee($group, $visible);

        if ($visible !== null && array_diff($group->members(), $visible) !== []) {
            throw new AuthorizationException(
                'This group includes agents you cannot see, so only somebody who can see them all may delete it.',
            );
        }

        $group->delete();
    }

    /**
     * Property ids this person may see, or null for every one.
     *
     * @return list<string>|null
     */
    private function visibleIds(User $user): ?array
    {
        return $this->access->restrictedPropertyIds($user);
    }

    /**
     * @param  list<string>|null  $visible
     * @return array{id: string, name: string, property_ids: list<string>, created_by: string|null, updated_at: string|null}|null
     */
    private function present(AgentGroup $group, ?array $visible): ?array
    {
        $members = $group->members();

        if ($visible !== null) {
            $members = array_values(array_intersect($members, $visible));

            // A group with none of theirs is not one of theirs.
            if ($members === []) {
                return null;
            }
        }

        $by = $group->createdBy;

        return [
            'id' => $group->getKey(),
            'name' => $group->name,
            'property_ids' => $members,
            'created_by' => $by === null ? null : (trim($by->first_name.' '.$by->last_name) ?: null),
            'updated_at' => $group->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  list<string>|null  $visible
     */
    private function assertCanSee(AgentGroup $group, ?array $visible): void
    {
        if ($visible !== null && array_intersect($group->members(), $visible) === []) {
            // Not theirs to see, so not theirs to know about.
            abort(404);
        }
    }

    /**
     * The chosen properties, each one in this account and visible to this
     * person, or a validation error naming the problem.
     *
     * @param  list<string>  $propertyIds
     * @return list<string>
     */
    private function checkedMembers(User $user, array $propertyIds): array
    {
        $ids = array_values(array_unique(array_filter($propertyIds, 'is_string')));

        if ($ids === []) {
            throw ValidationException::withMessages(['property_ids' => 'Choose at least one agent for the group.']);
        }

        /** @var Collection<int, string> $found */
        $found = Property::query()
            ->visibleTo($this->visibleIds($user))
            ->whereIn('id', $ids)
            ->pluck('id');

        if ($found->count() !== count($ids)) {
            throw ValidationException::withMessages(['property_ids' => 'Some of those agents are not ones you can choose.']);
        }

        return $ids;
    }

    private function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Give the group a name.']);
        }

        return mb_substr($name, 0, AgentGroup::MAX_NAME);
    }

    private function assertUniqueName(string $name, ?AgentGroup $except = null): void
    {
        $taken = AgentGroup::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except->getKey()))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => 'There is already a group with that name.']);
        }
    }
}
