<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Operations;

use App\Domain\Operations\Enums\TaskPriority;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Services\TaskMediaConversions;
use App\Domain\Reservations\Models\ReservationFeeClaim;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Api\V1\Reservations\ReservationFeeClaimController;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Turn a photo or video a cleaner took into the record that deals with it:
 * a maintenance ticket, or a damage claim on the booking.
 *
 * Both are idempotent per piece of media: asking again returns what the
 * first request made. Neither sends anything to the guest or the channel.
 */
class TaskMediaController extends Controller
{
    public function __construct(
        private readonly TaskMediaConversions $conversions,
        private readonly AccessControl $access,
    ) {}

    public function maintenanceTicket(Request $request, TaskPhoto $photo): JsonResponse
    {
        $this->sourceTask($photo);

        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'priority' => ['nullable', Rule::enum(TaskPriority::class)],
        ]);

        $result = $this->conversions->maintenanceTicket($photo, $this->currentUser(), $data);
        $ticket = $result['ticket'];

        return response()->json([
            'data' => [
                'ticket' => [
                    'id' => $ticket->getKey(),
                    'reference' => $ticket->reference,
                    'title' => $ticket->title,
                    'kind' => $ticket->kind->value,
                ],
            ],
            'created' => $result['created'],
            'media_attached' => $result['media_attached'],
        ], $result['created'] ? 201 : 200);
    }

    public function damageClaim(Request $request, TaskPhoto $photo): JsonResponse
    {
        $task = $this->sourceTask($photo);

        if ($task->reservation !== null) {
            $this->authorize('update', $task->reservation);
        }

        $data = $request->validate([
            'description' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'currency' => ['nullable', 'string', 'size:3'],
        ]);

        $result = $this->conversions->damageClaim($photo, $this->currentUser(), $data);
        /** @var ReservationFeeClaim $claim */
        $claim = $result['claim'];
        $isAirbnb = TaskMediaConversions::isAirbnb($task->reservation);

        return response()->json([
            'data' => [
                'claim' => [
                    'id' => $claim->getKey(),
                    'reservation_id' => $claim->reservation_id,
                    'kind' => $claim->kind,
                    'status' => $claim->status,
                    'amount' => $claim->money()->jsonSerialize(),
                    'is_airbnb' => $isAirbnb,
                    // A claim against an Airbnb guest is filed by the host in
                    // Airbnb's Resolution Center; nothing here files it.
                    'resolution_center_url' => $isAirbnb ? ReservationFeeClaimController::AIRBNB_RESOLUTION_CENTER : null,
                    'confirmation_code' => $task->reservation?->confirmation_code,
                ],
            ],
            'created' => $result['created'],
        ], $result['created'] ? 201 : 200);
    }

    /**
     * The clean the media came from, for somebody who runs the whole
     * operation over a property they may see.
     */
    private function sourceTask(TaskPhoto $photo): Task
    {
        $task = Task::query()->with('reservation')->find($photo->task_id);
        abort_if($task === null, 404);

        $user = $this->currentUser();
        abort_unless($this->access->allows($user, 'tasks.view'), 403);

        $allowed = $this->access->restrictedPropertyIds($user);
        abort_unless($allowed === null || in_array($task->property_id, $allowed, true), 403);

        return $task;
    }
}
