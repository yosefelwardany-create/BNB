<?php

declare(strict_types=1);

namespace App\Domain\Operations\Services;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Models\Task;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\PropertyHelper;
use App\Domain\Users\Enums\MembershipStatus;
use App\Domain\Users\Enums\UserStatus;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who cleans which property, and which cleaner each turnover goes to.
 *
 * A property has one primary cleaner and ordered backups, kept as its
 * cleaner helpers (`property_helpers`, role `cleaner`). That is the list the
 * guest agent already escalates to, so "the cleaner for Casa Azul" is one
 * record whichever screen asks.
 *
 * The rule for a new turnover is the same everywhere it applies (the
 * scheduler, the "assign unassigned turnovers" button and command, and a
 * cleaner being switched off): the primary if they can take work, else the
 * first backup who can, else nobody, and the host sees it as Unassigned. A
 * helper with no login is never given work. Nothing here ever takes a
 * turnover from somebody who already has it, except a cleaner who has been
 * switched off.
 */
class CleanerAssignments
{
    public function __construct(
        private readonly CleanerDirectory $directory,
        private readonly TaskService $tasks,
        private readonly AccessControl $access,
        private readonly Notifier $notifier,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenancy,
    ) {}

    /**
     * Who a new turnover at this property goes to, or null for nobody.
     */
    public function cleanerFor(Property $property, ?string $except = null): ?User
    {
        $helpers = $this->directory->rankedHelpers([(string) $property->getKey()])->get((string) $property->getKey(), collect());

        foreach ($helpers as $helper) {
            if ($helper->user_id === null || $helper->user_id === $except) {
                continue;
            }

            if ($this->canTakeWork($helper->user, (string) $property->organization_id, (string) $property->getKey())) {
                return $helper->user;
            }
        }

        return null;
    }

    /**
     * Open turnovers nobody has started that are still to come: a clean tied
     * to a booking, not finished or cancelled, whose deadline has not passed.
     *
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    public static function upcoming(Builder $query): Builder
    {
        return $query
            ->where('kind', TaskKind::Cleaning->value)
            ->whereNotNull('reservation_id')
            ->where('is_recurring_template', false)
            ->open()
            ->whereNull('started_at')
            ->where(function (Builder $when): void {
                $when->where('due_at', '>=', now())
                    ->orWhere(fn (Builder $undated) => $undated->whereNull('due_at')->where('scheduled_start', '>=', now()));
            });
    }

    /**
     * The cleaner panel for these properties: primary, backups, contacts with
     * no login, and the cleaner-only access notes.
     *
     * @param  Collection<int, Property>  $properties
     * @return list<array<string, mixed>>
     */
    public function describe(Collection $properties): array
    {
        $helpers = $this->directory->rankedHelpers($properties->map(fn (Property $p): string => (string) $p->getKey())->all());
        $memberships = Membership::query()
            ->whereIn('user_id', $helpers->flatten()->pluck('user_id')->filter()->unique()->values()->all())
            ->get()
            ->keyBy('user_id');

        return $properties->map(function (Property $property) use ($helpers, $memberships): array {
            $rows = $helpers->get((string) $property->getKey(), collect());
            $ranks = $this->directory->ranks($rows);
            $primary = null;
            $backups = [];
            $contacts = [];

            foreach ($rows as $helper) {
                if ($helper->user_id === null) {
                    $contacts[] = [
                        'id' => (string) $helper->getKey(),
                        'name' => $helper->displayName(),
                        'phone' => $helper->contactNumber(),
                        'is_primary' => (bool) $helper->is_primary,
                    ];

                    continue;
                }

                if (! isset($ranks[$helper->user_id]) || $helper->user === null) {
                    continue;
                }

                $membership = $memberships->get($helper->user_id);
                $person = [
                    'id' => (string) $helper->user_id,
                    'name' => $helper->user->fullName() ?: $helper->user->email,
                    'initials' => CleanerDirectory::initials($helper->user->fullName() ?: (string) $helper->user->email),
                    'active' => $membership !== null
                        && $membership->status === MembershipStatus::Active
                        && $helper->user->status === UserStatus::Active,
                ];

                if ($ranks[$helper->user_id]['rank'] === CleanerDirectory::PRIMARY) {
                    $primary = $person;
                } elseif (! in_array($person['id'], array_column($backups, 'id'), true)) {
                    $backups[] = $person;
                }
            }

            return [
                'id' => (string) $property->getKey(),
                'name' => $property->displayName(),
                'cleaner_access_notes' => $property->cleaner_access_notes,
                'primary' => $primary,
                'backups' => $backups,
                'contacts' => $contacts,
            ];
        })->values()->all();
    }

    /**
     * Replace a property's primary cleaner and backups.
     *
     * Rows for logins not named are removed; contacts with no login stay,
     * after the logins. Naming a primary makes them the only primary.
     *
     * @param  list<string>  $backupIds
     */
    public function replace(Property $property, ?string $primaryId, array $backupIds, ?User $actor = null): void
    {
        $wanted = array_values(array_unique(array_filter(
            array_merge([$primaryId], $backupIds),
            fn (mixed $id): bool => is_string($id) && $id !== '',
        )));

        $before = $this->summary($property);

        DB::transaction(function () use ($property, $primaryId, $wanted): void {
            $rows = PropertyHelper::query()
                ->where('property_id', $property->getKey())
                ->where('role', PropertyHelper::ROLE_CLEANER)
                ->orderByDesc('is_primary')
                ->orderBy('position')
                ->orderBy('created_at')
                ->lockForUpdate()
                ->get();

            $kept = [];

            foreach ($rows as $row) {
                if ($row->user_id === null) {
                    continue;
                }

                // A login listed twice, or not wanted at all, loses the row.
                if (! in_array($row->user_id, $wanted, true) || isset($kept[$row->user_id])) {
                    $row->delete();

                    continue;
                }

                $kept[$row->user_id] = $row;
            }

            $position = 0;

            foreach ($wanted as $userId) {
                $row = $kept[$userId] ?? new PropertyHelper([
                    'organization_id' => $property->organization_id,
                    'property_id' => $property->getKey(),
                    'role' => PropertyHelper::ROLE_CLEANER,
                    'user_id' => $userId,
                ]);

                $row->forceFill(['is_primary' => $userId === $primaryId, 'position' => $position++])->save();
            }

            foreach ($rows->whereNull('user_id') as $contact) {
                $contact->forceFill([
                    'position' => $position++,
                    'is_primary' => $primaryId === null ? (bool) $contact->is_primary : false,
                ])->save();
            }
        });

        $after = $this->summary($property);

        if ($before !== $after) {
            $this->audit->record(
                action: 'property.cleaners_changed',
                subject: $property,
                oldValues: $before,
                newValues: $after,
                description: sprintf('Cleaners for %s changed%s', $property->displayName(), $actor !== null ? ' by '.$actor->fullName() : ''),
            );
        }
    }

    /**
     * Put one cleaner on exactly these properties, as primary or backup,
     * leaving everybody else's place as it is (a new primary moves the old
     * one to first backup).
     *
     * @param  list<array{property_id: string, rank: string}>  $wanted
     * @param  list<string>|null  $within  only properties among these are touched (a limited host)
     */
    public function setCoverage(Organization $organization, string $userId, array $wanted, ?User $actor = null, ?array $within = null): void
    {
        $wantedRanks = [];

        foreach ($wanted as $item) {
            $wantedRanks[(string) $item['property_id']] = $item['rank'] === CleanerDirectory::PRIMARY
                ? CleanerDirectory::PRIMARY
                : CleanerDirectory::BACKUP;
        }

        $current = PropertyHelper::query()
            ->where('role', PropertyHelper::ROLE_CLEANER)
            ->where('user_id', $userId)
            ->pluck('property_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        $propertyIds = array_values(array_unique(array_merge($current, array_keys($wantedRanks))));

        if ($within !== null) {
            $propertyIds = array_values(array_intersect($propertyIds, $within));
        }

        $properties = Property::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->whereIn('id', $propertyIds)
            ->get();

        $helpers = $this->directory->rankedHelpers($properties->map(fn (Property $p): string => (string) $p->getKey())->all());

        foreach ($properties as $property) {
            $rows = $helpers->get((string) $property->getKey(), collect());
            $ranks = $this->directory->ranks($rows);
            $primary = null;
            $backups = [];

            foreach ($ranks as $id => $rank) {
                if ($rank['rank'] === CleanerDirectory::PRIMARY) {
                    $primary = (string) $id;
                } else {
                    $backups[] = (string) $id;
                }
            }

            $want = $wantedRanks[(string) $property->getKey()] ?? null;
            $previous = $ranks[$userId]['rank'] ?? null;

            if ($want === CleanerDirectory::PRIMARY) {
                $backups = array_values(array_diff($backups, [$userId]));

                if ($primary !== null && $primary !== $userId) {
                    array_unshift($backups, $primary);
                }

                $primary = $userId;
            } elseif ($want === CleanerDirectory::BACKUP) {
                if ($previous === CleanerDirectory::PRIMARY) {
                    // Stepping down: first in line behind whoever replaces them.
                    $primary = null;
                    array_unshift($backups, $userId);
                } elseif ($previous === null) {
                    $backups[] = $userId;
                }
                // Already a backup: they keep their place.
            } else {
                if ($primary === $userId) {
                    $primary = null;
                }

                $backups = array_values(array_diff($backups, [$userId]));
            }

            $this->replace($property, $primary, $backups, $actor);
        }
    }

    /**
     * Give every open, unassigned, upcoming turnover its property's cleaner.
     *
     * Safe to run again and again: only turnovers nobody holds are touched,
     * and one given a cleaner is no longer one nobody holds.
     *
     * @param  list<string>|null  $propertyIds  null means every property
     * @return array{assigned: int, unassigned: int}
     */
    public function assignUnassigned(?array $propertyIds = null): array
    {
        $assigned = 0;
        $left = 0;
        $chosen = [];

        $query = self::upcoming(Task::query())->unassigned()->with('property');

        if ($propertyIds !== null) {
            $query->whereIn('property_id', $propertyIds);
        }

        $query->chunkById(200, function (Collection $tasks) use (&$assigned, &$left, &$chosen): void {
            foreach ($tasks as $task) {
                if ($task->property === null) {
                    $left++;

                    continue;
                }

                $key = (string) $task->property_id;

                if (! array_key_exists($key, $chosen)) {
                    $chosen[$key] = $this->cleanerFor($task->property)?->getKey();
                }

                if ($chosen[$key] === null) {
                    $left++;

                    continue;
                }

                $this->tasks->assign($task, (string) $chosen[$key]);
                $assigned++;
            }
        });

        return ['assigned' => $assigned, 'unassigned' => $left];
    }

    /**
     * Somebody stopped working here: their upcoming turnovers go to the
     * property's next cleaner who can take them, or back to nobody, and the
     * people who assign work are told.
     *
     * Work already started, finished or past is left as it is.
     *
     * @return array{moved: int, unassigned: int}
     */
    public function handOver(Membership $membership): array
    {
        $organization = Organization::query()->withoutGlobalScopes()->find($membership->organization_id);

        if ($organization === null || $membership->user_id === null) {
            return ['moved' => 0, 'unassigned' => 0];
        }

        return $this->tenancy->runAs($organization, function () use ($membership, $organization): array {
            $userId = (string) $membership->user_id;
            $moved = 0;
            $left = 0;

            $tasks = self::upcoming(Task::query())
                ->where('assigned_to_id', $userId)
                ->with('property')
                ->orderBy('scheduled_start')
                ->get();

            foreach ($tasks as $task) {
                $next = $task->property === null ? null : $this->cleanerFor($task->property, $userId);

                $this->tasks->assign($task, $next?->getKey());
                $next === null ? $left++ : $moved++;
            }

            if ($moved + $left > 0) {
                $name = $membership->user?->fullName() ?: 'A cleaner';
                $count = $moved + $left;

                $this->notifier->notifyPermissionHolders(
                    organizationId: (string) $organization->getKey(),
                    permission: 'tasks.assign',
                    type: 'task.cleaner_handover',
                    title: sprintf('%s switched off: %d upcoming %s handed over', $name, $count, $count === 1 ? 'turnover' : 'turnovers'),
                    body: self::handOverSummary($moved, $left),
                    url: '/turnovers',
                    priority: $left > 0 ? 'high' : 'normal',
                    data: ['user_id' => $userId, 'moved' => $moved, 'unassigned' => $left],
                );
            }

            return ['moved' => $moved, 'unassigned' => $left];
        });
    }

    /** Called when a membership changes: a switched-off member hands their work on. */
    public function whenMembershipChanged(Membership $membership): void
    {
        if (! $membership->wasChanged('status')) {
            return;
        }

        $was = (string) $membership->getRawOriginal('status');
        $now = $membership->status instanceof MembershipStatus ? $membership->status->value : (string) $membership->status;

        if ($was === MembershipStatus::Active->value && $now !== MembershipStatus::Active->value) {
            $this->access->forget($membership);
            $this->handOver($membership);
        }
    }

    public static function handOverSummary(int $moved, int $left): string
    {
        $parts = [];

        if ($moved > 0) {
            $parts[] = sprintf('%d went to %s', $moved, $moved === 1 ? 'the next cleaner on the property' : 'the next cleaners on their properties');
        }

        if ($left > 0) {
            $parts[] = sprintf('%d %s a cleaner: nobody else is set up for %s', $left, $left === 1 ? 'needs' : 'need', $left === 1 ? 'that property' : 'those properties');
        }

        return ucfirst(implode('; ', $parts)).'.';
    }

    // ------------------------------------------------------------------

    private function canTakeWork(?User $user, string $organizationId, string $propertyId): bool
    {
        if ($user === null || $user->status !== UserStatus::Active) {
            return false;
        }

        // An inactive membership holds no permissions, so this also answers
        // "are they still on the team".
        if (! $this->access->allowsAny($user, ['tasks.view', 'tasks.view_own'], $organizationId)) {
            return false;
        }

        // A login limited to some properties would never see a clean
        // elsewhere, so it is not given one.
        $allowed = $this->access->restrictedPropertyIds($user, $organizationId);

        return $allowed === null || in_array($propertyId, $allowed, true);
    }

    /**
     * @return array{primary: string|null, backups: list<string>}
     */
    private function summary(Property $property): array
    {
        $rows = $this->directory->rankedHelpers([(string) $property->getKey()])->get((string) $property->getKey(), collect());
        $primary = null;
        $backups = [];

        foreach ($this->directory->ranks($rows) as $userId => $rank) {
            $rank['rank'] === CleanerDirectory::PRIMARY ? $primary = (string) $userId : $backups[] = (string) $userId;
        }

        return ['primary' => $primary, 'backups' => $backups];
    }
}
