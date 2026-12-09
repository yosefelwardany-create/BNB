<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Reservations;

use App\Domain\Channels\Services\AlterationRequests;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Reservations\Exceptions\AdjustmentRefusedException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAdjustment;
use App\Domain\Reservations\Services\BookedRate;
use App\Domain\Reservations\Services\ReservationAdjustments;
use App\Domain\Reservations\Services\ReservationRevisions;
use App\Http\Controllers\Controller;
use App\Http\Resources\ReservationAdjustmentResource;
use App\Http\Resources\ReservationAlterationRequestResource;
use App\Support\Money\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Adjust reservation": the booked nightly rate and its working, a live price
 * for new dates, guests or a price, saved adjustments, and the booking's
 * history.
 *
 * Nothing here changes the booking or places a change request on a channel:
 * Channex documents no host-initiated alteration. Telling the guest a change
 * request is coming ({@see notify()}) posts one message, only when a person
 * confirmed its text, and needs the permission to message guests.
 */
class ReservationAdjustmentController extends Controller
{
    public function __construct(
        private readonly ReservationAdjustments $adjustments,
        private readonly ReservationRevisions $revisions,
        private readonly AlterationRequests $alterations,
        private readonly BookedRate $rates,
    ) {}

    /**
     * Everything the adjustment screen opens with.
     */
    public function overview(Reservation $reservation): JsonResponse
    {
        $this->authorize('view', $reservation);

        $reservation->loadMissing('guest');

        return response()->json(['data' => [
            'reservation' => [
                'id' => $reservation->getKey(),
                'reference' => ReservationAdjustments::airbnbCode($reservation)
                    ?? $reservation->external_confirmation_code
                    ?? $reservation->external_reservation_id
                    ?? $reservation->confirmation_code,
                'status' => $reservation->status->value,
                'check_in' => $reservation->check_in_date->toDateString(),
                'check_out' => $reservation->check_out_date->toDateString(),
                'guests' => $reservation->totalGuests(),
                'guest_name' => $reservation->guest?->fullName(),
                'can_adjust' => ! $reservation->status->isCancelled() && ! $reservation->status->isEnquiry(),
            ],
            'booked' => $this->booked($reservation),
            'channel' => $this->adjustments->channelFor($reservation),
            'adjustments' => ReservationAdjustmentResource::collection(
                $reservation->adjustments()->with(['createdBy', 'notifiedBy', 'resolvedBy', 'reservation.guest'])->get(),
            )->resolve(),
            'alteration_requests' => ReservationAlterationRequestResource::collection(
                $this->alterations->forReservation($reservation),
            )->resolve(),
        ]]);
    }

    /**
     * What new dates, guests or a price come to. Saves nothing.
     */
    public function preview(Request $request, Reservation $reservation): JsonResponse
    {
        $this->authorize('view', $reservation);

        try {
            $preview = $this->adjustments->preview($reservation, $this->input($request, $reservation));
        } catch (AdjustmentRefusedException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $currency = $preview['currency'];

        return response()->json(['data' => [
            'check_in' => $preview['check_in'],
            'check_out' => $preview['check_out'],
            'nights' => $preview['nights'],
            'guests' => $preview['guests'],
            'total' => ReservationRevisions::money($preview['total'], $currency),
            'accommodation' => ReservationRevisions::money($preview['accommodation'], $currency),
            'extras' => ReservationRevisions::money($preview['extras'], $currency),
            'nightly_rate' => ReservationRevisions::money($preview['nightly_rate'], $currency),
            'difference' => ReservationRevisions::money($preview['difference'], $currency),
            'price_basis' => $preview['price_basis'],
            'formula' => $preview['formula'],
        ]]);
    }

    /**
     * Save an adjustment as a draft or as proposed. Sends nothing.
     */
    public function store(Request $request, Reservation $reservation): JsonResponse
    {
        $this->authorize('update', $reservation);

        $status = $request->validate([
            'status' => ['sometimes', 'string', 'in:'.ReservationAdjustment::DRAFT.','.ReservationAdjustment::PROPOSED],
        ])['status'] ?? ReservationAdjustment::PROPOSED;

        try {
            $adjustment = $this->adjustments->create($reservation, $this->input($request, $reservation), $this->currentUser(), $status);
        } catch (AdjustmentRefusedException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return (new ReservationAdjustmentResource($adjustment->load(['createdBy', 'reservation.guest'])))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Move an adjustment on: propose a draft, record the guest's answer on
     * Airbnb, or withdraw it. Sends nothing.
     */
    public function update(Request $request, Reservation $reservation, ReservationAdjustment $adjustment): JsonResponse
    {
        $this->authorize('update', $reservation);
        $this->belongs($reservation, $adjustment);

        $data = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', [
                ReservationAdjustment::PROPOSED,
                ReservationAdjustment::ACCEPTED,
                ReservationAdjustment::DECLINED,
                ReservationAdjustment::CANCELLED,
            ])],
        ]);

        try {
            $this->adjustments->setStatus($adjustment, $data['status'], $this->currentUser());
        } catch (AdjustmentRefusedException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return (new ReservationAdjustmentResource($adjustment->fresh(['createdBy', 'notifiedBy', 'resolvedBy', 'reservation.guest'])))->response();
    }

    /**
     * Post the courtesy message in the guest's Channex thread: the text the
     * person read and confirmed, as they left it.
     */
    public function notify(Request $request, Reservation $reservation, ReservationAdjustment $adjustment): JsonResponse
    {
        $this->authorize('update', $reservation);
        $this->belongs($reservation, $adjustment);

        $data = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            // Sent by the confirmation dialog, and only by it.
            'confirm' => ['required', 'accepted'],
        ]);

        $conversationId = $this->adjustments->channelFor($reservation)['conversation_id'];
        $conversation = $conversationId === null ? null : Conversation::query()->find($conversationId);

        if ($conversation !== null) {
            $this->authorize('send', $conversation);
        }

        try {
            $this->adjustments->notifyGuest($adjustment, $data['body'], $this->currentUser());
        } catch (AdjustmentRefusedException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return (new ReservationAdjustmentResource($adjustment->fresh(['createdBy', 'notifiedBy', 'resolvedBy', 'reservation.guest'])))->response();
    }

    /**
     * The booking's history, newest first: every revision its channel sent
     * and every adjustment made here. Channex's revisions are read for the
     * booking first, at most every few minutes.
     */
    public function revisions(Reservation $reservation): JsonResponse
    {
        $this->authorize('view', $reservation);

        $backfill = $this->revisions->backfill($reservation);

        return response()->json([
            'data' => $this->revisions->history($reservation),
            'meta' => ['backfill' => $backfill],
        ]);
    }

    /**
     * The booked rate, its working and the payout, as money.
     *
     * @return array<string, mixed>
     */
    private function booked(Reservation $reservation): array
    {
        $booked = $this->rates->for($reservation);
        $currency = $booked['currency'];
        $money = static fn (?int $amount): ?array => $amount === null ? null : ReservationRevisions::money($amount, $currency);

        return [
            'currency' => $currency,
            'exponent' => Money::exponent($currency === 'XXX' ? 'EUR' : $currency),
            'nights' => $booked['nights'],
            'total' => $money($booked['total']),
            'accommodation' => $money($booked['accommodation']),
            'cleaning' => $money($booked['cleaning']),
            'other_fees' => $money($booked['other_fees']),
            'taxes' => $money($booked['taxes']),
            'extras' => $money($booked['extras']),
            'nightly_rate' => $money($booked['nightly_rate']),
            'basis' => $booked['basis'],
            'formula' => $booked['formula'],
            'payout' => $money($booked['payout']),
            'payout_basis' => $booked['payout_basis'],
        ];
    }

    /**
     * The change asked for, with amounts in the booking's minor units.
     *
     * @return array{check_in: string, check_out: string, guests: ?int, total: ?int, nightly_rate: ?int, note: ?string}
     */
    private function input(Request $request, Reservation $reservation): array
    {
        $amount = ['nullable', 'regex:/^\d{1,9}(\.\d{1,4})?$/'];

        $data = $request->validate([
            'check_in' => ['required', 'date_format:Y-m-d'],
            'check_out' => ['required', 'date_format:Y-m-d', 'after:check_in'],
            'guests' => ['nullable', 'integer', 'min:1', 'max:100'],
            'total' => [...$amount, 'prohibits:nightly_rate'],
            'nightly_rate' => $amount,
            'note' => ['nullable', 'string', 'max:2000'],
        ], [
            'total.prohibits' => 'Give a new total or a new nightly rate, not both.',
            'total.regex' => 'Enter the total as a number, such as 1240.00.',
            'nightly_rate.regex' => 'Enter the nightly rate as a number, such as 155.00.',
            'check_out.after' => 'Check-out must be after check-in.',
        ]);

        $currency = BookedRate::currencyOf($reservation);
        $minor = static fn (mixed $value): ?int => $value === null || $value === ''
            ? null
            : Money::fromDecimal((string) $value, $currency === 'XXX' ? 'EUR' : $currency)->minorUnits;

        return [
            'check_in' => $data['check_in'],
            'check_out' => $data['check_out'],
            'guests' => isset($data['guests']) ? (int) $data['guests'] : null,
            'total' => $minor($data['total'] ?? null),
            'nightly_rate' => $minor($data['nightly_rate'] ?? null),
            'note' => $data['note'] ?? null,
        ];
    }

    private function belongs(Reservation $reservation, ReservationAdjustment $adjustment): void
    {
        abort_unless($adjustment->reservation_id === $reservation->getKey(), 404);
    }
}
