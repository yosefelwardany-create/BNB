<?php

declare(strict_types=1);

namespace App\Domain\Operations\PhotoChecks;

use App\Domain\Notifications\Jobs\SendPhoneAlert;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\PhotoFinding;
use App\Domain\Operations\Models\Task;
use App\Domain\Reservations\Models\Reservation;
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

    public const ARRIVAL = 'photo_check.arrival';

    /** Also shown on phones with the app: what somebody on site has to go and do. */
    private const ON_PHONES = [self::WANTED, self::ARRIVAL];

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

    /** A guest is close, or may already come in, and the apartment has not passed. */
    public function arrivalNotReady(Reservation $arrival, ?PhotoCheck $check, string $problem, bool $due): void
    {
        $time = $arrival->arrivalMoment()->format('H:i');
        $title = $due ? 'Guest may be here, not checked: ' : sprintf('Guest arrives at %s, not checked: ', $time);

        // Supervisors too: they are the ones who can go and check it. No guest name, they may not see it.
        $this->toHolders(['inspections.manage', 'inspections.perform'], self::ARRIVAL, $title.self::place($arrival),
            $problem.($due ? sprintf(' Arrival was from %s.', $time) : ''), $arrival,
            $check === null ? '/turnovers/photo-checks' : self::url($check), 'high');
    }

    public static function place(Task|Reservation $subject): string
    {
        $property = $subject->property?->displayName() ?? 'an apartment';
        $unit = trim((string) $subject->unit?->name);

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

    /** @param string|list<string> $permissions any one of them */
    private function toHolders(string|array $permissions, string $type, string $title, string $body, Task|Reservation $subject, string $url, string $priority, ?User $except = null): void
    {
        $organizationId = (string) $subject->organization_id;

        foreach ($this->members($subject) as $membership) {
            $user = $membership->user;
            $allowed = $this->access->restrictedPropertyIds($user, $organizationId);

            if ($user->is($except) || ! collect((array) $permissions)->contains(fn (string $permission): bool => $this->access->allows($user, $permission, $organizationId))
                || ($allowed !== null && ! in_array($subject->property_id, $allowed, true))) {
                continue;
            }

            $this->send($user, $type, $title, $body, $subject, $url, $priority);
        }
    }

    /** @return Collection<int, Membership> */
    private function members(Task|Reservation $subject): Collection
    {
        return Membership::query()->with('user')
            ->where('organization_id', $subject->organization_id)
            ->where('status', 'active')
            ->get()
            ->filter(fn (Membership $membership): bool => $membership->user !== null)
            ->unique('user_id');
    }

    private function send(User $user, string $type, string $title, string $body, Task|Reservation $subject, string $url, string $priority): void
    {
        $notification = $this->notifier->notify(
            recipient: $user,
            type: $type,
            title: Str::limit($title, 250),
            body: $body,
            subject: $subject,
            url: $url,
            priority: $priority,
            icon: 'camera',
            data: [$subject instanceof Task ? 'task_id' : 'reservation_id' => $subject->getKey(), 'property_id' => $subject->property_id],
            organizationId: (string) $subject->organization_id,
        );

        // Nothing for somebody who turned this notification off.
        if ($notification !== null && in_array($type, self::ON_PHONES, true)) {
            SendPhoneAlert::dispatch($notification->getKey(), (string) $subject->organization_id, ['property_id' => $subject->property_id, 'unit_id' => $subject->unit_id]);
        }
    }
}
