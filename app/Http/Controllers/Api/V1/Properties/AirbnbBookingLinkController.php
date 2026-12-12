<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Properties;

use App\Domain\Listings\Models\Listing;
use App\Domain\Listings\Services\AirbnbBookingLinks;
use App\Domain\Listings\Support\AirbnbBookingLink;
use App\Domain\Properties\Enums\ListingStatus;
use App\Domain\Properties\Models\Property;
use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Each listing's Airbnb booking link, to copy and paste to a guest.
 *
 * Kept per listing, because a listing is what a channel sells (a property
 * with several rooms has one Airbnb listing per room). A link somebody saved
 * wins; without one, a link is worked out from an Airbnb listing id the
 * connection already knows, and marked "derived". Anyone who can see the
 * property can copy; changing the saved link takes `properties.update` and
 * the property within the person's reach.
 */
class AirbnbBookingLinkController extends Controller
{
    public function __construct(private readonly AirbnbBookingLinks $links) {}

    public function index(Property $property): JsonResponse
    {
        $this->authorize('view', $property);

        $listings = Listing::query()
            ->where('property_id', $property->getKey())
            ->where('status', '!=', ListingStatus::Archived->value)
            ->orderByDesc('is_primary')
            ->orderBy('name')
            ->get();

        $canEdit = Gate::allows('update', $property);
        $links = $this->links->forListings($listings);

        return response()->json([
            'data' => $listings->map(fn (Listing $listing): array => $links[(string) $listing->getKey()] + [
                'listing_name' => $listing->name,
                'can_edit' => $canEdit,
            ])->values(),
        ]);
    }

    public function update(Request $request, Listing $listing): JsonResponse
    {
        $listing->loadMissing('property');
        abort_if($listing->property === null, 404);
        $this->authorize('update', $listing->property);

        $data = $request->validate([
            'airbnb_booking_url' => [
                'present',
                'nullable',
                'string',
                'max:'.(AirbnbBookingLink::MAX_LENGTH + 20),
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value === null || trim((string) $value) === '') {
                        return;
                    }

                    $problem = AirbnbBookingLink::problem((string) $value);

                    if ($problem !== null) {
                        $fail($problem);
                    }
                },
            ],
        ]);

        $raw = $data['airbnb_booking_url'];
        $url = $raw === null || trim($raw) === '' ? null : AirbnbBookingLink::normalise($raw);

        if ($listing->getAttribute('airbnb_booking_url') !== $url) {
            // Through the model, so the change is in the listing's audit trail.
            $listing->forceFill(['airbnb_booking_url' => $url])->save();
        }

        $link = $this->links->forListing($listing);

        return response()->json([
            'message' => $url === null
                ? ($link['url'] === null ? 'Airbnb link removed.' : 'Saved link removed; the link worked out from Airbnb is used.')
                : 'Airbnb link saved.',
            'data' => $link + ['listing_name' => $listing->name, 'can_edit' => true],
        ]);
    }
}
