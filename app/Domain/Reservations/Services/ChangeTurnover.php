<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Services;

use App\Domain\Notifications\Services\Notifier;
use App\Domain\Operations\Enums\TaskPriority;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskComment;
use App\Domain\Operations\Services\TurnoverScheduler;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Reservations\Support\StaffRecipients;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;

/**
 * The cleaning, once a change to a booking has actually been made.
 *
 * Run when the booking became what was asked: at once for a booking Habitat
 * owns, when Airbnb's updated booking arrives for an Airbnb one. Never on a
 * preview, and never before the change is real.
 *
 * - The departure clean is rescheduled when the departure moved, and the
 *   clean before the stay when the arrival moved ({@see TurnoverScheduler}).
 * - A clean is flagged when its window is now shorter than it needs, or when
 *   somebody already has it (assigned, accepted or started), since the
 *   scheduler leaves started work where it is: its priority goes up, it
 *   carries `metadata.window_changed`, a comment says what changed, and its
 *   assignee and whoever assigns cleaning at the property are told.
 */
final class ChangeTurnover
{
    public function __construct(
        private readonly TurnoverScheduler $scheduler,
        private readonly ChangeConflicts $conflicts,
        private readonly Notifier $notifier,
        private readonly StaffRecipients $recipients,
    ) {}

    /**
     * @return array{rescheduled: list<string>, flagged: list<array<string, mixed>>}
     */
    public function afterApplied(Reservation $reservation, ReservationAlterationRequest $request, ?User $by): array
    {
        $reservation->refresh()->loadMissing('property');
        $result = ['rescheduled' => [], 'flagged' => []];

        if ($reservation->status->isCancelled()) {
            return $result;
        }

        $label = ChangeRequestSummary::kindLabel(ChangeRequestSummary::kindOf($request));

        if (ChangeRequestSummary::departureMoved($request)) {
            $task = $this->scheduler->rescheduleFor($reservation);

            if ($task !== null) {
                $result['rescheduled'][] = $task->getKey();
                $task->refresh();
                $next = $this->conflicts->nextArrival($reservation);
                $needed = $this->conflicts->minutesNeeded($task, $reservation->property);
                $window = $next === null ? null : (int) floor($reservation->departureMoment()->diffInMinutes($next->arrivalMoment(), false));

                $what = sprintf(
                    '%s accepted: the guest now leaves %s (was %s).',
                    $label,
                    $reservation->departureMoment()->format('D j M, H:i'),
                    $this->wasDeparture($reservation, $request),
                );

                $flag = $this->flagIfNeeded($task, $what, $window, $needed, $request, $by, $reservation);

                if ($flag !== null) {
                    $result['flagged'][] = $flag;
                }
            }
        }

        if (ChangeRequestSummary::arrivalMoved($request)) {
            $before = $this->scheduler->refreshTurnoverBefore($reservation);

            if ($before !== null) {
                $result['rescheduled'][] = $before->getKey();
                $before->refresh();
                $previous = $this->conflicts->previousDeparture($reservation);
                $needed = $this->conflicts->minutesNeeded($before, $reservation->property);
                $window = $previous === null ? null : (int) floor($previous->departureMoment()->diffInMinutes($reservation->arrivalMoment(), false));

                $what = sprintf(
                    '%s accepted: the next guest now arrives %s (was %s).',
                    $label,
                    $reservation->arrivalMoment()->format('D j M, H:i'),
                    $this->wasArrival($reservation, $request),
                );

                $flag = $this->flagIfNeeded($before, $what, $window, $needed, $request, $by, $reservation);

                if ($flag !== null) {
                    $result['flagged'][] = $flag;
                }
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|null what was flagged, or null when the clean is fine as it is
     */
    private function flagIfNeeded(Task $task, string $what, ?int $window, int $needed, ReservationAlterationRequest $request, ?User $by, Reservation $reservation): ?array
    {
        if (! $task->status->isOpen()) {
            return null;
        }

        $short = $window !== null && $window < $needed;
        $taken = $task->assigned_to_id !== null || $task->started_at !== null || $task->status !== TaskStatus::Pending;

        if (! $short && ! $taken) {
            return null;
        }

        $priority = $short
            ? TaskPriority::Urgent
            : ($task->priority->weight() < TaskPriority::High->weight() ? TaskPriority::High : $task->priority);

        $windowText = $window === null
            ? 'Nobody arrives after it the same day.'
            : sprintf('The cleaning window is now %s; the clean needs %s.', $window > 0 ? ChangeConflicts::duration($window) : 'none', ChangeConflicts::duration($needed));

        $body = trim(implode(' ', array_filter([
            $what,
            $windowText,
            $task->started_at !== null ? 'This clean had already started, so its times were left as they were: check with the cleaner.' : null,
            $short ? 'Raised to urgent.' : null,
        ])));

        $task->forceFill([
            'priority' => $priority,
            'metadata' => array_merge($task->metadata ?? [], [
                'window_changed' => [
                    'at' => CarbonImmutable::now()->toIso8601String(),
                    'change_request_id' => $request->getKey(),
                    'reason' => $what,
                    'window_minutes' => $window,
                    'needed_minutes' => $needed,
                    'too_short' => $short,
                    'priority' => $priority->value,
                ],
            ]),
        ])->save();

        TaskComment::query()->create([
            'organization_id' => $task->organization_id,
            'task_id' => $task->getKey(),
            'user_id' => $by?->getKey(),
            'body' => $body,
            'is_internal' => true,
        ]);

        $people = $this->recipients->withPermission(
            (string) $task->organization_id,
            'tasks.assign',
            $task->property_id,
            except: [$by?->getKey()],
        );

        if ($task->assignee !== null && $task->assignee->getKey() !== $by?->getKey()) {
            array_unshift($people, $task->assignee);
        }

        $told = [];

        foreach ($people as $person) {
            if (isset($told[$person->getKey()])) {
                continue;
            }

            $told[$person->getKey()] = true;

            $this->notifier->notify(
                recipient: $person,
                type: 'task.window_changed',
                title: sprintf('The cleaning window changed%s', $reservation->property === null ? '' : ' at '.$reservation->property->name),
                body: $body,
                subject: $task,
                url: '/operations',
                priority: $short ? 'high' : 'normal',
                icon: 'calendar-clock',
                data: [
                    'task_id' => $task->getKey(),
                    'reservation_id' => $reservation->getKey(),
                    'alteration_request_id' => $request->getKey(),
                ],
                organizationId: (string) $task->organization_id,
            );
        }

        return [
            'task_id' => $task->getKey(),
            'reference' => $task->reference,
            'too_short' => $short,
            'window_minutes' => $window,
            'needed_minutes' => $needed,
            'priority' => $priority->value,
            'told' => count($told),
        ];
    }

    private function wasDeparture(Reservation $reservation, ReservationAlterationRequest $request): string
    {
        $date = $request->current_check_out ?? $reservation->check_out_date;

        // The time it was: the booking's own then, or the property's usual
        // one; never the booking's new time.
        $time = ChangeConflicts::time($request->current_check_out_time) ?? ChangeConflicts::time($reservation->property?->check_out_time) ?? '11:00';

        return $this->conflicts->departureAt($reservation, $date, $time)->format('D j M, H:i');
    }

    private function wasArrival(Reservation $reservation, ReservationAlterationRequest $request): string
    {
        $date = $request->current_check_in ?? $reservation->check_in_date;

        $time = ChangeConflicts::time($request->current_check_in_time) ?? ChangeConflicts::time($reservation->property?->check_in_time) ?? '15:00';

        return $this->conflicts->arrivalAt($reservation, $date, $time)->format('D j M, H:i');
    }
}
