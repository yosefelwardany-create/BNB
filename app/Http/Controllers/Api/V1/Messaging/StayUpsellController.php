<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Services\StayUpsells;
use App\Domain\Properties\Models\Property;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Offers for the guest's own stay (an extra night in a gap, a late checkout,
 * an early check-in), and the property's gap-night discount.
 *
 * The offers are for whoever may read the thread, and are only text for the
 * composer: nothing is sent and the booking is not changed. The discount is
 * the property's own setting, changed by whoever may change the property.
 */
class StayUpsellController extends Controller
{
    public function __construct(private readonly StayUpsells $upsells) {}

    public function index(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        $data = $request->validate(['language' => ['sometimes', 'nullable', 'string', 'max:12']]);
        $language = strtolower(substr((string) ($data['language'] ?? 'en'), 0, 2));
        $result = $this->upsells->find($conversation, $language);
        $property = $conversation->reservation?->property;

        return response()->json([
            'data' => $result + [
                'can_change_discount' => $property !== null && $this->currentUser()->can('update', $property),
                'property_id' => $property?->getKey(),
            ],
            'was_sent' => false,
        ]);
    }

    /**
     * The property's gap-night discount: 0 for none, at most
     * {@see StayUpsells::MAX_DISCOUNT}. Stored with the property's other
     * settings; the minimum nightly price still holds whatever it is.
     */
    public function discount(Request $request, Property $property): JsonResponse
    {
        $this->authorize('update', $property);

        $data = $request->validate([
            'gap_night_discount_percent' => ['required', 'integer', 'min:0', 'max:'.StayUpsells::MAX_DISCOUNT],
        ]);

        $settings = $property->settings ?? [];
        data_set($settings, StayUpsells::SETTING, (int) $data['gap_night_discount_percent']);
        $property->forceFill(['settings' => $settings])->save();

        return response()->json([
            'message' => 'Gap-night discount saved.',
            'data' => ['gap_night_discount_percent' => StayUpsells::discountFor($property)],
        ]);
    }
}
