<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Reservations;

use App\Domain\Channels\Services\InquiryAnswers;
use App\Domain\Channels\Services\InquiryAutoApproval;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Reservations\Exceptions\AdjustmentRefusedException;
use App\Domain\Reservations\Models\Reservation;
use App\Http\Controllers\Controller;
use App\Http\Resources\ReservationResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A person answering an Airbnb inquiry: pre-approve the guest, or send a
 * special offer for the whole stay. It answers the guest on Airbnb, so it
 * takes the permission to message guests and the confirmation the dialog
 * sends. The only thing that answers one without a person is the property's
 * agent pre-approving, where somebody switched that on
 * ({@see InquiryAutoApproval}); a special offer is always a person's.
 */
class InquiryAnswerController extends Controller
{
    public function __construct(private readonly InquiryAnswers $answers) {}

    public function store(Request $request, Reservation $reservation): JsonResponse
    {
        $this->authorize('view', $reservation);

        $data = $request->validate([
            'type' => ['required', 'string', 'in:'.InquiryAnswers::PREAPPROVAL.','.InquiryAnswers::SPECIAL_OFFER],
            // The whole stay as a whole number in the listing's currency, as
            // Channex takes it.
            'total_price' => ['required_if:type,'.InquiryAnswers::SPECIAL_OFFER, 'nullable', 'integer', 'min:1', 'max:1000000'],
            // Sent by the confirmation dialog, and only by it.
            'confirm' => ['required', 'accepted'],
        ]);

        $conversation = Conversation::query()->where('reservation_id', $reservation->getKey())->first();
        if ($conversation !== null) {
            $this->authorize('send', $conversation);
        }

        try {
            $data['type'] === InquiryAnswers::PREAPPROVAL
                ? $this->answers->preapprove($reservation, $this->currentUser())
                : $this->answers->specialOffer($reservation, (int) $data['total_price'], $this->currentUser());
        } catch (AdjustmentRefusedException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return (new ReservationResource($reservation->fresh()))->response();
    }
}
