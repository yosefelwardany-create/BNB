<?php

declare(strict_types=1);

namespace App\Domain\Operations\PhotoChecks;

use App\Domain\Notifications\Services\Notifier;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\PhotoFinding;
use App\Domain\Operations\Models\Task;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Who is told what about a photo check, in Habitat. Never a guest or an owner.
 */
final class PhotoCheckNotifications
{
    public const FIX = 'photo_check.fix';

    public const REVIEW = 'photo_check.review';

    public const DAMAGE = 'photo_check.damage';

    public const WANTED = 'photo_check.wanted';

    public function __construct(
        private readonly Notifier $notifier,
        private readonly AccessControl $access,
    ) {}

    /**
     * What to put right, to whoever cleaned. Nobody assigned: to the managers,
     * who can send somebody.
     *
     * @param  Collection<int, PhotoFinding>  $findings
     */
    public function fixNotes(PhotoCheck $check, Collection $findings): void
    {
        $task = $check->task;
        $cleaners = $this->cleaners($task);
        $lines = $findings->map(fn (PhotoFinding $finding): string => sprintf('%s: %s', $finding->angle->room, $finding->fix ?? $finding->note));
        $body = Str::limit($lines->implode("\n"), 1500);
        $title = sprintf('%d %s to put right: %s', $findings->count(), $findings->count() === 1 ? 'thing' : 'things', self::place($task));

        foreach ($cleaners as $user) {
            $this->send($user, self::FIX, $title, $body, $task, '/turnovers', 'high');
        }

        if ($cleaners === []) {
            $this->toHolders('inspections.manage', self::FIX, $title, "Nobody is assigned to this clean.\n".$body, $task, self::url($check), 'high');
        }
    }

    public function needsReview(PhotoCheck $check): void
    {
        $this->toHolders('inspections.manage', self::REVIEW, 'Photo check needs you: '.self::place($check->task),
            'Some photos could not be checked by the AI. Look at them and approve the clean, or ask for them again.', $check->task, self::url($check), 'high');
    }

    /** @param Collection<int, PhotoFinding> $findings */
    public function damage(PhotoCheck $check, Collection $findings): void
    {
        $this->toHolders('inspections.manage', self::DAMAGE, 'Possible damage: '.self::place($check->task),
            Str::limit($findings->map(fn (PhotoFinding $finding): string => sprintf('%s: %s', $finding->angle->room, $finding->note))->implode("\n"), 1500),
            $check->task, self::url($check), 'high');
    }

    /** A cleaner is done and waiting for a supervisor. */
    public function wanted(Task $task, User $by): void
    {
        $this->toHolders('inspections.perform', self::WANTED, 'Ready for its photo check: '.self::place($task),
            sprintf('%s has finished cleaning. Open the supervisor app to check it.', $by->fullName()), $task, '/turnovers/photo-checks', 'high', $by);
    }

    public static function place(Task $task): string
    {
        $property = $task->property?->displayName() ?? 'an apartment';
        $unit = trim((string) $task->unit?->name);

        return $unit === '' ? $property : $property.', '.$unit;
    }

    public static function url(PhotoCheck $check): string
    {
        return '/turnovers/photo-checks?check='.$check->getKey();
    }

    /** @return list<User> */
    private function cleaners(Task $task): array
    {
        if ($task->assigned_to_id !== null) {
            return array_values(array_filter([$task->assignee]));
        }

        if ($task->team_id === null) {
            return [];
        }

        return $this->members($task)
            ->filter(fn (Membership $membership): bool => $membership->teams()->whereKey($task->team_id)->exists())
            ->map(fn (Membership $membership): User => $membership->user)
            ->values()->all();
    }

    private function toHolders(string $permission, string $type, string $title, string $body, Task $task, string $url, string $priority, ?User $except = null): void
    {
        $organizationId = (string) $task->organization_id;

        foreach ($this->members($task) as $membership) {
            $user = $membership->user;
            $allowed = $this->access->restrictedPropertyIds($user, $organizationId);

            if ($user->is($except) || ! $this->access->allows($user, $permission, $organizationId)
                || ($allowed !== null && ! in_array($task->property_id, $allowed, true))) {
                continue;
            }

            $this->send($user, $type, $title, $body, $task, $url, $priority);
        }
    }

    /** @return Collection<int, Membership> */
    private function members(Task $task): Collection
    {
        return Membership::query()->with('user')
            ->where('organization_id', $task->organization_id)
            ->where('status', 'active')
            ->get()
            ->filter(fn (Membership $membership): bool => $membership->user !== null)
            ->unique('user_id');
    }

    private function send(User $user, string $type, string $title, string $body, Task $task, string $url, string $priority): void
    {
        $this->notifier->notify(
            recipient: $user,
            type: $type,
            title: Str::limit($title, 250),
            body: $body,
            subject: $task,
            url: $url,
            priority: $priority,
            icon: 'camera',
            data: ['task_id' => $task->getKey(), 'property_id' => $task->property_id],
            organizationId: (string) $task->organization_id,
        );
    }
}
