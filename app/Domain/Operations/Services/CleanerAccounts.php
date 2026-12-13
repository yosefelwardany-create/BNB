<?php

declare(strict_types=1);

namespace App\Domain\Operations\Services;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Operations\Models\CleanerProfile;
use App\Domain\Operations\Models\Task;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\OrganizationProvisioner;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\Invitation;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\Role;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Services\InvitationService;
use App\Domain\Users\Services\MembershipAccess;
use App\Domain\Users\Services\TeamAccess;
use App\Domain\Users\Support\PermissionRegistry;
use App\Domain\Users\Support\RoleRegistry;
use App\Support\FrontendUrl;
use App\Support\Money\Money;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A host's cleaners: adding them, their details, switching them off and on.
 *
 * Only ever the `cleaner` role. Everything else about a login (who may give
 * what, the account always keeping somebody who manages its team, nobody
 * changing their own seat) is {@see TeamAccess}'s, which this goes through
 * rather than around: an invitation is a team invitation with the cleaner
 * role, and switching a cleaner off is the team's own switch.
 *
 * Two ways in:
 *  - an invitation link (the default), shown once so the host can text it;
 *  - a password the host sets now, for somebody standing next to them. Never
 *    for an email that already has a Habitat login, whose owner keeps their
 *    own password.
 */
class CleanerAccounts
{
    public const BY_INVITATION = 'invite';

    public const BY_PASSWORD = 'password';

    public function __construct(
        private readonly CleanerDirectory $directory,
        private readonly CleanerAssignments $assignments,
        private readonly TeamAccess $team,
        private readonly InvitationService $invitations,
        private readonly MembershipAccess $memberships,
        private readonly OrganizationProvisioner $provisioner,
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenancy,
    ) {}

    /**
     * Every cleaner (active and switched off) and every invitation still
     * waiting, as the host's Cleaners screen shows them.
     *
     * A fixed number of queries whatever the size of the team.
     *
     * @return list<array<string, mixed>>
     */
    public function list(Organization $organization): array
    {
        $memberships = $this->directory->memberships($organization);
        $invitations = $this->directory->invitations($organization);
        $userIds = $memberships->pluck('user_id')->map(fn (mixed $id): string => (string) $id)->all();

        $profiles = CleanerProfile::query()
            ->where(fn ($query) => $query
                ->whereIn('user_id', $userIds)
                ->orWhere(fn ($pending) => $pending->whereNull('user_id')->whereIn('invitation_email', $invitations->pluck('email')->all())))
            ->get();

        $coverage = $this->directory->coverage($userIds);
        $upcoming = $this->upcomingCounts($userIds);

        // The properties invited cleaners will cover, named in one query.
        $pendingIds = $profiles
            ->whereNull('user_id')
            ->flatMap(fn (CleanerProfile $profile): array => array_column(is_array($profile->pending_assignments) ? $profile->pending_assignments : [], 'property_id'))
            ->unique()
            ->values()
            ->all();
        $pendingNames = $pendingIds === [] ? collect() : Property::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->whereIn('id', $pendingIds)
            ->get()
            ->keyBy('id');

        $rows = $memberships->toBase()
            ->map(fn (Membership $membership): array => $this->describeMember(
                $membership,
                $profiles->firstWhere('user_id', $membership->user_id),
                $coverage[(string) $membership->user_id] ?? [],
                $upcoming[(string) $membership->user_id] ?? 0,
            ))
            ->merge($invitations->toBase()
                // An invitation for somebody already here (a cleaner switched
                // back on by a fresh invite) is the member's row, not a second.
                ->reject(fn (Invitation $invitation): bool => $memberships->contains(fn (Membership $m): bool => mb_strtolower((string) $m->user?->email) === mb_strtolower($invitation->email)))
                ->map(fn (Invitation $invitation): array => $this->describeInvitation(
                    $invitation,
                    $profiles->first(fn (CleanerProfile $p): bool => $p->user_id === null && $p->invitation_email === mb_strtolower($invitation->email)),
                    $pendingNames,
                )));

        $order = ['active' => 0, 'invited' => 1, 'deactivated' => 2];

        return $rows
            ->sort(fn (array $a, array $b): int => [$order[$a['status']] ?? 3, mb_strtolower($a['name'])] <=> [$order[$b['status']] ?? 3, mb_strtolower($b['name'])])
            ->values()
            ->all();
    }

    /**
     * One cleaner, by user id (a member) or invitation id (invited).
     *
     * @return array<string, mixed>|null
     */
    public function find(Organization $organization, string $id): ?array
    {
        foreach ($this->list($organization) as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Add a cleaner.
     *
     * @param  array<string, mixed>  $data  validated: first_name, last_name, email, phone, notes, pay_rate, properties, access, password
     * @return array{cleaner: array<string, mixed>, accept_url: string|null}
     */
    public function create(Organization $organization, array $data, User $actor): array
    {
        $email = mb_strtolower(trim((string) $data['email']));
        $properties = $this->properties($organization, $actor, $data['properties'] ?? []);
        $scope = $this->scopeFor($organization, $actor, $properties);
        $role = $this->cleanerRole();
        $payRate = $this->payRate($data);

        if (($data['access'] ?? self::BY_INVITATION) === self::BY_PASSWORD) {
            $userId = $this->createWithPassword($organization, $data, $email, $role, $scope, $actor);

            $this->profileFor($organization, $userId, null)->forceFill([
                'phone' => $data['phone'] ?? null,
                'notes' => $data['notes'] ?? null,
                ...$payRate,
            ])->save();

            $this->assignments->setCoverage($organization, $userId, $properties, $actor);

            return ['cleaner' => $this->find($organization, $userId) ?? [], 'accept_url' => null];
        }

        $invitation = $this->team->invite($organization, [
            'email' => $email,
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'] ?? null,
            'role_ids' => [(string) $role->getKey()],
            'restricted_to_properties' => $scope !== null,
            'property_ids' => $scope ?? [],
        ], $actor);

        $this->profileFor($organization, null, $email)->forceFill([
            'phone' => $data['phone'] ?? null,
            'notes' => $data['notes'] ?? null,
            'pending_assignments' => $properties,
            ...$payRate,
        ])->save();

        return [
            'cleaner' => $this->find($organization, (string) $invitation->getKey()) ?? [],
            'accept_url' => $invitation->plainToken === null ? null : FrontendUrl::to('invitations/'.$invitation->plainToken),
        ];
    }

    /**
     * Change a cleaner's details.
     *
     * A member's name is changed only when this account is the only one they
     * work for: a login shared with another company is theirs to rename. The
     * email is the sign-in and is never changed here.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function update(Organization $organization, string $id, array $data, User $actor): array
    {
        $membership = $this->directory->membership($organization, $id);

        if ($membership !== null) {
            $user = $membership->user;
            $rename = array_filter(
                array_intersect_key($data, array_flip(['first_name', 'last_name'])),
                fn (mixed $value, string $field): bool => $user !== null && $value !== $user->{$field},
                ARRAY_FILTER_USE_BOTH,
            );

            if ($rename !== [] && $user !== null) {
                $elsewhere = Membership::query()
                    ->withoutGlobalScope('organization')
                    ->where('user_id', $user->getKey())
                    ->where('organization_id', '!=', $organization->getKey())
                    ->exists();

                if ($elsewhere) {
                    throw ValidationException::withMessages([
                        'first_name' => __('They also work with another account on Habitat, so they change their own name.'),
                    ]);
                }

                $user->forceFill($rename)->save();
            }

            $this->saveProfile($this->profileFor($organization, (string) $membership->user_id, null), $data);

            if (array_key_exists('properties', $data)) {
                $properties = $this->properties($organization, $actor, $data['properties']);
                $this->assignments->setCoverage($organization, (string) $membership->user_id, $properties, $actor, $this->access->restrictedPropertyIds($actor, $organization));
            }

            $this->audit->record(
                action: 'cleaner.updated',
                subject: $membership,
                newValues: array_keys(array_intersect_key($data, array_flip(['first_name', 'last_name', 'phone', 'notes', 'pay_rate', 'properties']))),
                description: sprintf('%s\'s details changed by %s', $user?->fullName() ?? 'A cleaner', $actor->fullName()),
            );

            return $this->find($organization, $id) ?? [];
        }

        $invitation = $this->invitationOrFail($organization, $id);

        if (array_key_exists('first_name', $data) || array_key_exists('last_name', $data)) {
            $invitation->forceFill(array_intersect_key($data, array_flip(['first_name', 'last_name'])))->save();
        }

        $profile = $this->profileFor($organization, null, mb_strtolower($invitation->email));
        $this->saveProfile($profile, $data);

        if (array_key_exists('properties', $data)) {
            $profile->forceFill(['pending_assignments' => $this->properties($organization, $actor, $data['properties'])])->save();
        }

        return $this->find($organization, $id) ?? [];
    }

    /**
     * Switch a cleaner off or back on, through the team's own switch.
     *
     * Switched off, they cannot sign in, are given no new turnovers, and
     * their upcoming ones go to the property's next cleaner or back to
     * nobody (see {@see CleanerAssignments::handOver()}, which runs whichever
     * screen switched them off).
     *
     * @return array{cleaner: array<string, mixed>, moved: int, unassigned: int}
     */
    public function setActive(Organization $organization, string $userId, bool $active, User $actor): array
    {
        $membership = $this->directory->membership($organization, $userId);

        if ($membership === null) {
            abort(404);
        }

        // The turnovers they hold now, to say afterwards where each went.
        $held = $active ? [] : CleanerAssignments::upcoming(Task::query())
            ->where('assigned_to_id', $userId)
            ->pluck('id')
            ->all();

        $this->team->setActive($membership, $active, $actor);

        $moved = $held === [] ? 0 : Task::query()->whereIn('id', $held)->whereNotNull('assigned_to_id')->where('assigned_to_id', '!=', $userId)->count();
        $left = $held === [] ? 0 : Task::query()->whereIn('id', $held)->whereNull('assigned_to_id')->count();

        return ['cleaner' => $this->find($organization, $userId) ?? [], 'moved' => $moved, 'unassigned' => $left];
    }

    /**
     * A new invitation link for somebody invited and not yet joined. The old
     * link stops working: only one is ever usable.
     *
     * @return array{cleaner: array<string, mixed>, accept_url: string|null}
     */
    public function renewInvitation(Organization $organization, string $id, User $actor): array
    {
        $invitation = $this->invitationOrFail($organization, $id);
        $access = is_array($invitation->access) ? $invitation->access : [];

        $renewed = $this->team->invite($organization, [
            'email' => $invitation->email,
            'first_name' => $invitation->first_name,
            'last_name' => $invitation->last_name,
            'role_ids' => [(string) $this->cleanerRole()->getKey()],
            'restricted_to_properties' => (bool) ($access['restricted_to_properties'] ?? false),
            'property_ids' => array_values($access['property_ids'] ?? []),
        ], $actor);

        return [
            'cleaner' => $this->find($organization, (string) $renewed->getKey()) ?? [],
            'accept_url' => $renewed->plainToken === null ? null : FrontendUrl::to('invitations/'.$renewed->plainToken),
        ];
    }

    public function withdraw(Organization $organization, string $id): void
    {
        $invitation = $this->invitationOrFail($organization, $id);

        $this->invitations->revoke($invitation);

        CleanerProfile::query()
            ->whereNull('user_id')
            ->where('invitation_email', mb_strtolower($invitation->email))
            ->delete();
    }

    /**
     * Somebody just joined an account: if a host was waiting for them as a
     * cleaner, their profile becomes theirs and they take up the properties
     * chosen for them.
     */
    public function claim(Membership $membership): void
    {
        $email = mb_strtolower((string) User::query()->whereKey($membership->user_id)->value('email'));

        if ($email === '') {
            return;
        }

        $organization = Organization::query()->withoutGlobalScopes()->find($membership->organization_id);

        $profile = CleanerProfile::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $membership->organization_id)
            ->whereNull('user_id')
            ->where('invitation_email', $email)
            ->first();

        if ($profile === null || $organization === null) {
            return;
        }

        $taken = CleanerProfile::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $membership->organization_id)
            ->where('user_id', $membership->user_id)
            ->exists();

        if ($taken) {
            $profile->delete();

            return;
        }

        $pending = is_array($profile->pending_assignments) ? $profile->pending_assignments : [];

        $profile->forceFill(['user_id' => $membership->user_id, 'invitation_email' => null, 'pending_assignments' => null])->save();

        if ($pending !== []) {
            $this->tenancy->runAs(
                $organization,
                fn () => $this->assignments->setCoverage($organization, (string) $membership->user_id, $pending),
            );
        }
    }

    // ------------------------------------------------------------------

    /**
     * @param  array<int, array{property_id: string, rank: string}>  $coverage
     * @return array<string, mixed>
     */
    private function describeMember(Membership $membership, ?CleanerProfile $profile, array $coverage, int $upcoming): array
    {
        $user = $membership->user;
        $name = $user?->fullName() ?: (string) $user?->email;

        return [
            'id' => (string) $membership->user_id,
            'kind' => 'member',
            'membership_id' => (string) $membership->getKey(),
            'invitation_id' => null,
            'name' => $name,
            'first_name' => $user?->first_name,
            'last_name' => $user?->last_name,
            'initials' => CleanerDirectory::initials($name),
            'email' => $user?->email,
            'phone' => $profile?->phone ?? $user?->phone,
            'notes' => $profile?->notes,
            'pay_rate' => $profile?->describePayRate(),
            'status' => $this->directory->isActive($membership) ? 'active' : 'deactivated',
            'properties' => $coverage,
            'upcoming_turnovers' => $upcoming,
            'last_login_at' => $user?->last_login_at?->toIso8601String(),
            'joined_at' => $membership->joined_at?->toIso8601String(),
            'invitation_expires_at' => null,
        ];
    }

    /**
     * @param  Collection<string, Property>  $names  the properties invited cleaners will cover, by id
     * @return array<string, mixed>
     */
    private function describeInvitation(Invitation $invitation, ?CleanerProfile $profile, Collection $names): array
    {
        $name = trim(($invitation->first_name ?? '').' '.($invitation->last_name ?? '')) ?: $invitation->email;
        $pending = is_array($profile?->pending_assignments) ? $profile->pending_assignments : [];

        return [
            'id' => (string) $invitation->getKey(),
            'kind' => 'invitation',
            'membership_id' => null,
            'invitation_id' => (string) $invitation->getKey(),
            'name' => $name,
            'first_name' => $invitation->first_name,
            'last_name' => $invitation->last_name,
            'initials' => CleanerDirectory::initials($name),
            'email' => $invitation->email,
            'phone' => $profile?->phone,
            'notes' => $profile?->notes,
            'pay_rate' => $profile?->describePayRate(),
            'status' => 'invited',
            'properties' => collect($pending)
                ->filter(fn (array $item): bool => $names->has($item['property_id']))
                ->map(fn (array $item): array => [
                    'id' => (string) $item['property_id'],
                    'name' => $names->get($item['property_id'])->displayName(),
                    'rank' => $item['rank'],
                ])->values()->all(),
            'upcoming_turnovers' => 0,
            'last_login_at' => null,
            'joined_at' => null,
            'invitation_expires_at' => $invitation->expires_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>|null  $scope
     */
    private function createWithPassword(Organization $organization, array $data, string $email, Role $role, ?array $scope, User $actor): string
    {
        if (User::query()->withTrashed()->where('email', $email)->exists()) {
            throw ValidationException::withMessages([
                'email' => __('That email already has a Habitat login. Send them an invitation instead, so they keep their own password.'),
            ]);
        }

        $this->refuseMoreThanHeld($organization, $actor, $role);

        return DB::transaction(function () use ($organization, $data, $email, $scope, $actor): string {
            $user = User::query()->create([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'] ?? null,
                'email' => $email,
                'password' => $data['password'],
                'phone' => $data['phone'] ?? null,
                'status' => 'active',
            ]);

            $membership = $this->provisioner->attachUser($organization, $user, [RoleRegistry::CLEANER], null, $actor);

            if ($scope !== null) {
                $this->memberships->write($membership, null, [], [], true, $scope);
            }

            $this->access->forget($membership);

            // Who set it and when, never what it is.
            $this->audit->record(
                action: 'cleaner.password_set',
                subject: $membership,
                newValues: ['email' => $email, 'role' => RoleRegistry::CLEANER],
                description: sprintf('Password set by %s for the cleaner login %s', $actor->fullName() ?: $actor->email, $email),
            );

            return (string) $user->getKey();
        });
    }

    /**
     * The same rule the team screen keeps: nobody gives access they do not
     * hold themselves.
     */
    private function refuseMoreThanHeld(Organization $organization, User $actor, Role $role): void
    {
        if ($actor->isPlatformAdmin()) {
            return;
        }

        $missing = array_values(array_diff(
            $role->permissions()->pluck('name')->all(),
            $this->access->permissionsFor($actor, $organization),
        ));

        if ($missing !== []) {
            $labels = PermissionRegistry::flat();

            throw ValidationException::withMessages([
                'access' => __('You cannot give access you do not have yourself: :list.', [
                    'list' => implode(', ', array_map(fn (string $name): string => $labels[$name] ?? $name, $missing)),
                ]),
            ]);
        }
    }

    /**
     * The properties asked for, checked against what the host may see.
     *
     * @param  array<int, mixed>  $wanted
     * @return list<array{property_id: string, rank: string}>
     */
    private function properties(Organization $organization, User $actor, array $wanted): array
    {
        $chosen = [];

        foreach ($wanted as $item) {
            if (! is_array($item) || ! isset($item['property_id'])) {
                continue;
            }

            $chosen[(string) $item['property_id']] = ($item['rank'] ?? null) === CleanerDirectory::PRIMARY
                ? CleanerDirectory::PRIMARY
                : CleanerDirectory::BACKUP;
        }

        if ($chosen === []) {
            return [];
        }

        $visible = Property::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->whereIn('id', array_keys($chosen))
            ->visibleTo($actor->isPlatformAdmin() ? null : $this->access->restrictedPropertyIds($actor, $organization))
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        if (count($visible) !== count($chosen)) {
            throw ValidationException::withMessages([
                'properties' => __('One of those properties is not one you can see.'),
            ]);
        }

        return array_map(
            fn (string $id, string $rank): array => ['property_id' => $id, 'rank' => $rank],
            array_keys($chosen),
            array_values($chosen),
        );
    }

    /**
     * Which properties the cleaner's login is limited to: none for a host who
     * sees them all, and the cleaner's own properties for a host who is
     * limited themselves (who cannot let anybody see more than they do).
     *
     * @param  list<array{property_id: string, rank: string}>  $properties
     * @return list<string>|null
     */
    private function scopeFor(Organization $organization, User $actor, array $properties): ?array
    {
        $own = $actor->isPlatformAdmin() ? null : $this->access->restrictedPropertyIds($actor, $organization);

        if ($own === null) {
            return null;
        }

        $ids = array_column($properties, 'property_id');

        if ($ids === []) {
            throw ValidationException::withMessages([
                'properties' => __('Choose at least one property for them: you can only add cleaners to the properties you look after.'),
            ]);
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{pay_rate_amount?: int|null, pay_rate_currency?: string|null, pay_rate_unit?: string|null}
     */
    private function payRate(array $data): array
    {
        if (! array_key_exists('pay_rate', $data)) {
            return [];
        }

        $rate = $data['pay_rate'];

        if (! is_array($rate) || ($rate['amount'] ?? null) === null || $rate['amount'] === '') {
            return ['pay_rate_amount' => null, 'pay_rate_currency' => null, 'pay_rate_unit' => null];
        }

        $money = Money::fromDecimal((string) $rate['amount'], (string) $rate['currency']);

        return [
            'pay_rate_amount' => $money->minorUnits,
            'pay_rate_currency' => $money->currency,
            'pay_rate_unit' => (string) ($rate['unit'] ?? CleanerProfile::PER_TURNOVER),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function saveProfile(CleanerProfile $profile, array $data): void
    {
        $profile->forceFill(array_merge(
            array_intersect_key($data, array_flip(['phone', 'notes'])),
            $this->payRate($data),
        ))->save();
    }

    private function profileFor(Organization $organization, ?string $userId, ?string $email): CleanerProfile
    {
        $query = CleanerProfile::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey());

        $existing = $userId !== null
            ? $query->where('user_id', $userId)->first()
            : $query->whereNull('user_id')->where('invitation_email', $email)->first();

        return $existing ?? new CleanerProfile([
            'organization_id' => $organization->getKey(),
            'user_id' => $userId,
            'invitation_email' => $userId === null ? $email : null,
        ]);
    }

    private function invitationOrFail(Organization $organization, string $id): Invitation
    {
        $invitation = $this->directory->invitation($organization, $id);

        if ($invitation === null) {
            abort(404);
        }

        return $invitation;
    }

    private function cleanerRole(): Role
    {
        return Role::query()->system()->where('slug', RoleRegistry::CLEANER)->firstOrFail();
    }

    /**
     * Upcoming turnovers each cleaner holds, in one grouped query.
     *
     * @param  list<string>  $userIds
     * @return array<string, int>
     */
    private function upcomingCounts(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return CleanerAssignments::upcoming(Task::query())
            ->whereIn('assigned_to_id', $userIds)
            ->selectRaw('assigned_to_id, count(*) as aggregate')
            ->groupBy('assigned_to_id')
            ->pluck('aggregate', 'assigned_to_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }
}
