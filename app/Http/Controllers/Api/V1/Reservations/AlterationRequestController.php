<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Reservations;

use App\Domain\Channels\Services\AlterationRequests;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Reservations\Exceptions\AdjustmentRefusedException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Reservations\Services\BookedRate;
use App\Domain\Reservations\Services\ChangeRequests;
use App\Http\Controllers\Controller;
use App\Http\Resources\ReservationAlterationRequestResource;
use App\Support\Money\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Requests to change a booking, and a person's answer.
 *
 * Accepting or declining the guest's Airbnb request calls Channex's
 * `live_feed/{id}/resolve`, which answers the guest on Airbnb; accepting one
 * on a booking Habitat owns changes the booking here. Either takes the
 * permission to message guests as well as to change bookings, and the
 * confirmation the dialog sends. Nothing resolves a request on its own.
 *
 * Logging one (what a guest asked for by message) changes nothing, so reading
 * the booking and the inbox is enough for it.
 */
class AlterationRequestController extends Controller
{
    public function __construct(
        private readonly AlterationRequests $alterations,
        private readonly ChangeRequests $changes,
    ) {}

    public function index(Reservation $reservation): AnonymousResourceCollection
    {
        $this->authorize('view', $reservation);

        return ReservationAlterationRequestResource::collection($this->alterations->forReservation($reservation));
    }

    /**
     * Log a change the guest asked for by message: an early check-in, a late
     * check-out, more guests, new dates or a price.
     */
    public function store(Request $request, Reservation $reservation): JsonResponse
    {
        $this->authorize('view', $reservation);

        $data = $request->validate([
            'kind' => ['required', 'string', Rule::in(array_keys(ReservationAlterationRequest::KINDS))],
            'check_in' => ['nullable', 'date_format:Y-m-d'],
            'check_out' => ['nullable', 'date_format:Y-m-d'],
            'check_in_time' => ['nullable', 'date_format:H:i'],
            'check_out_time' => ['nullable', 'date_format:H:i'],
            'guests' => ['nullable', 'integer', 'min:1', 'max:100'],
            'total' => ['nullable', 'regex:/^\d{1,9}(\.\d{1,4})?$/'],
            'guest_note' => ['nullable', 'string', 'max:2000'],
            'conversation_id' => ['nullable', 'string', 'max:26'],
        ], [
            'total.regex' => 'Enter the new total as a number, such as 1240.00.',
        ]);

        $conversation = null;

        if (isset($data['conversation_id'])) {
            $conversation = Conversation::query()
                ->where('reservation_id', $reservation->getKey())
                ->find($data['conversation_id']);
            abort_if($conversation === null, 404);
            $this->authorize('view', $conversation);
        }

        $currency = BookedRate::currencyOf($reservation);
        $data['total'] = isset($data['total'])
            ? Money::fromDecimal((string) $data['total'], $currency === 'XXX' ? 'EUR' : $currency)->minorUnits
            : null;

        try {
            $logged = $this->changes->log($reservation, $data, $this->currentUser(), $conversation);
        } catch (AdjustmentRefusedException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return (new ReservationAlterationRequestResource($logged->fresh(['createdBy', 'resolvedBy', 'reservation.property', 'channelAccount'])))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * A person's decision: accept, decline, or (for a booking only its
     * channel can change) mark as handled.
     */
    public function resolve(Request $request, Reservation $reservation, ReservationAlterationRequest $alterationRequest): JsonResponse
    {
        $this->authorize('update', $reservation);
        abort_unless($alterationRequest->reservation_id === $reservation->getKey(), 404);

        $data = $request->validate([
            'decision' => ['required', 'string', 'in:accept,decline,handled'],
            // Sent by the confirmation dialog, and only by it.
            'confirm' => ['required', 'accepted'],
        ]);

        if ($alterationRequest->conversation !== null) {
            $this->authorize('send', $alterationRequest->conversation);
        }

        try {
            $this->changes->decide($alterationRequest, $data['decision'], $this->currentUser());
        } catch (AdjustmentRefusedException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return (new ReservationAlterationRequestResource($alterationRequest->fresh(['resolvedBy', 'createdBy', 'reservation.property', 'channelAccount'])))->response();
    }
}
