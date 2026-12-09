<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Reservations;

use App\Domain\Channels\Services\AlterationRequests;
use App\Domain\Reservations\Exceptions\AdjustmentRefusedException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Http\Controllers\Controller;
use App\Http\Resources\ReservationAlterationRequestResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * A guest's own requests to change their booking, and a person's answer.
 *
 * Accepting or declining calls Channex's `live_feed/{id}/resolve`, which
 * answers the guest on Airbnb: it takes the permission to message guests as
 * well as to change bookings, and the confirmation the dialog sends. Nothing
 * resolves a request on its own.
 */
class AlterationRequestController extends Controller
{
    public function __construct(private readonly AlterationRequests $alterations) {}

    public function index(Reservation $reservation): AnonymousResourceCollection
    {
        $this->authorize('view', $reservation);

        return ReservationAlterationRequestResource::collection($this->alterations->forReservation($reservation));
    }

    public function resolve(Request $request, Reservation $reservation, ReservationAlterationRequest $alterationRequest): JsonResponse
    {
        $this->authorize('update', $reservation);
        abort_unless($alterationRequest->reservation_id === $reservation->getKey(), 404);

        $data = $request->validate([
            'decision' => ['required', 'string', 'in:accept,decline'],
            // Sent by the confirmation dialog, and only by it.
            'confirm' => ['required', 'accepted'],
        ]);

        if ($alterationRequest->conversation !== null) {
            $this->authorize('send', $alterationRequest->conversation);
        }

        try {
            $this->alterations->resolve($alterationRequest, $data['decision'] === 'accept', $this->currentUser());
        } catch (AdjustmentRefusedException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return (new ReservationAlterationRequestResource($alterationRequest->fresh(['resolvedBy'])))->response();
    }
}
