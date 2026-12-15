<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Properties;

use App\Domain\Listings\Models\Listing;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The colours people give their properties and rooms.
 *
 * One small map for the whole organization rather than a field threaded
 * through every list: the inbox, the calendar and the reservations each know
 * a row's property and room already, so they read the colour from here.
 * Saving one never touches the listing itself, so nothing is sent to a
 * channel and no listing history is written for what is only a label here.
 */
class UnitColorController extends Controller
{
    /** Colours are six-digit hex, as a colour input gives them. */
    private const HEX = 'regex:/^#[0-9a-fA-F]{6}$/';

    public function __construct(private readonly AccessControl $access) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->map()]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'properties' => ['sometimes', 'array', 'max:500'],
            'properties.*' => ['present', 'nullable', 'string', self::HEX],
            'listings' => ['sometimes', 'array', 'max:2000'],
            'listings.*' => ['present', 'nullable', 'string', self::HEX],
        ]);

        $restricted = $this->access->restrictedPropertyIds($this->currentUser());

        DB::transaction(function () use ($data, $restricted): void {
            foreach ($data['properties'] ?? [] as $id => $color) {
                $property = Property::query()->visibleTo($restricted)->find((string) $id);
                abort_if($property === null, 422, 'A property in this list is not one you can change.');
                $this->authorize('update', $property);
                $property->forceFill(['color' => $color === null ? null : strtolower($color)])->saveQuietly();
            }

            foreach ($data['listings'] ?? [] as $id => $color) {
                $listing = Listing::query()
                    ->when($restricted !== null, fn ($q) => $q->whereIn('property_id', $restricted))
                    ->find((string) $id);
                abort_if($listing === null, 422, 'A room in this list is not one you can change.');
                $this->authorize('update', $listing);
                $listing->forceFill(['color' => $color === null ? null : strtolower($color)])->saveQuietly();
            }
        });

        return response()->json(['data' => $this->map()]);
    }

    /**
     * @return array{properties: object, listings: object} each an id → colour map
     */
    private function map(): array
    {
        $restricted = $this->access->restrictedPropertyIds($this->currentUser());

        return [
            'properties' => (object) Property::query()
                ->visibleTo($restricted)
                ->whereNotNull('color')
                ->pluck('color', 'id')
                ->all(),
            'listings' => (object) Listing::query()
                ->when($restricted !== null, fn ($q) => $q->whereIn('property_id', $restricted))
                ->whereNotNull('color')
                ->pluck('color', 'id')
                ->all(),
        ];
    }
}
