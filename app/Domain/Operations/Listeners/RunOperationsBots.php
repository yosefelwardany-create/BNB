<?php

declare(strict_types=1);

namespace App\Domain\Operations\Listeners;

use App\Domain\Messaging\Events\MessageReceived;
use App\Domain\Operations\Bots\OperationsBot;
use App\Domain\Operations\Events\TaskCompleted;
use App\Domain\Operations\Events\TaskCreated;
use App\Domain\Organization\Models\Organization;
use App\Domain\Reservations\Events\ReservationCancelled;
use App\Domain\Reservations\Events\ReservationConfirmed;
use App\Domain\Reservations\Events\ReservationCreated;
use App\Domain\Reservations\Events\ReservationModified;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Lets the property agents act on the Operations board when something
 * happens: a guest writes, a booking is made, moved or cancelled, a clean is
 * scheduled or finished.
 *
 * Queued and after the commit, so a guest's message or a booking is never
 * slowed down or rolled back by the board, and the bots read what was saved.
 * A failure is reported and goes no further; the fifteen-minute sweep picks
 * up whatever was missed.
 */
class RunOperationsBots implements ShouldQueue
{
    public bool $afterCommit = true;

    public int $tries = 2;

    public string $queue = 'default';

    public function __construct(
        private readonly OperationsBot $bot,
        private readonly TenantContext $tenancy,
    ) {}

    /**
     * The events the bots act on. Registered by class and method, so nothing
     * is built until one of them happens.
     */
    public static function register(Dispatcher $events): void
    {
        $events->listen(MessageReceived::class, [self::class, 'handleMessage']);
        $events->listen(ReservationCreated::class, [self::class, 'handleBooked']);
        $events->listen(ReservationConfirmed::class, [self::class, 'handleBooked']);
        $events->listen(ReservationModified::class, [self::class, 'handleModified']);
        $events->listen(ReservationCancelled::class, [self::class, 'handleCancelled']);
        $events->listen(TaskCreated::class, [self::class, 'handleTaskCreated']);
        $events->listen(TaskCompleted::class, [self::class, 'handleTaskCompleted']);
    }

    public function handleMessage(MessageReceived $event): void
    {
        $this->inTenant($event->message, fn () => $this->bot->onGuestMessage($event->message));
    }

    public function handleBooked(ReservationCreated|ReservationConfirmed $event): void
    {
        $this->inTenant($event->reservation, fn () => $this->bot->onReservationBooked($event->reservation->fresh(['property', 'guest']) ?? $event->reservation));
    }

    public function handleModified(ReservationModified $event): void
    {
        $this->inTenant($event->reservation, fn () => $this->bot->onReservationChanged($event->reservation->fresh(['property', 'guest']) ?? $event->reservation));
    }

    public function handleCancelled(ReservationCancelled $event): void
    {
        $this->inTenant($event->reservation, fn () => $this->bot->onReservationCancelled($event->reservation->fresh(['property', 'guest']) ?? $event->reservation));
    }

    public function handleTaskCreated(TaskCreated $event): void
    {
        $this->inTenant($event->task, fn () => $this->bot->onTaskCreated($event->task));
    }

    public function handleTaskCompleted(TaskCompleted $event): void
    {
        $this->inTenant($event->task, fn () => $this->bot->onTaskCompleted($event->task));
    }

    /**
     * Jobs run without an ambient tenant, so the organization is rebuilt from
     * the record the event carries before anything tenant-scoped is touched.
     */
    private function inTenant(Model $subject, Closure $work): void
    {
        try {
            $organization = Organization::query()->find($subject->getAttribute('organization_id'));

            if ($organization === null) {
                return;
            }

            $this->tenancy->runAs($organization, $work);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
