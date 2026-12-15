<?php

declare(strict_types=1);

namespace App\Domain\Properties\Support;

use App\Domain\Listings\Models\Listing;
use App\Domain\Listings\Models\ListingPhoto;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\PropertyPhoto;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Throwable;

/**
 * One photo a browser can load for each listing, to recognise it by on the
 * calendar.
 *
 * The calendar used to ask each property for exactly one photo (its cover,
 * else its first) and show nothing when that one had no address a browser
 * can load: a picture imported from a channel whose address is not a safe
 * public https image has no URL at all, and so does one whose file cannot be
 * signed. The property's other photos were never looked at, so a property
 * with twenty good pictures showed initials because its first was unusable.
 *
 * Here the cover is tried first, then each of the property's photos in
 * order, then the listing's own selection, and the first with a usable
 * address wins. Only the properties whose cover failed cost a second query,
 * and only the listings still without a photo a third, so a page of two
 * hundred listings whose covers are fine still reads one photo per property.
 */
final class ListingPhotoUrls
{
    /**
     * @param  Collection<int, Listing>  $listings  each with its property loaded
     * @return array<string, string|null> keyed by listing id
     */
    public static function for(Collection $listings): array
    {
        /** @var EloquentCollection<int, Property> $properties */
        $properties = new EloquentCollection(
            $listings->map(fn (Listing $listing): ?Property => $listing->property)->filter()->unique(fn (Property $p): string => (string) $p->getKey())->values()->all(),
        );
        $properties->loadMissing('coverPhoto');

        $byProperty = [];
        $missing = [];

        foreach ($properties as $property) {
            $url = self::urlOf($property->coverPhoto);
            $byProperty[(string) $property->getKey()] = $url;

            // A property with no photo at all has no cover either; only one
            // whose cover was there and unusable is worth a second look.
            if ($url === null && $property->coverPhoto !== null) {
                $missing[] = (string) $property->getKey();
            }
        }

        if ($missing !== []) {
            PropertyPhoto::query()
                ->whereIn('property_id', $missing)
                ->orderBy('property_id')
                ->orderByDesc('is_cover')
                ->orderBy('position')
                ->orderBy('id')
                ->get()
                ->each(function (PropertyPhoto $photo) use (&$byProperty): void {
                    $key = (string) $photo->property_id;

                    if (($byProperty[$key] ?? null) === null) {
                        $byProperty[$key] = self::urlOf($photo);
                    }
                });
        }

        $urls = [];
        $without = [];

        foreach ($listings as $listing) {
            $url = $byProperty[(string) $listing->property_id] ?? null;
            $urls[(string) $listing->getKey()] = $url;

            if ($url === null) {
                $without[] = (string) $listing->getKey();
            }
        }

        // Last, the listing's own pictures: a selection of the property's,
        // which normally changes nothing above, but a listing can point at a
        // photo kept on another of the account's properties.
        if ($without !== []) {
            ListingPhoto::query()
                ->whereIn('listing_id', $without)
                ->where('is_hidden', false)
                ->with('propertyPhoto')
                ->orderBy('listing_id')
                ->orderBy('position')
                ->get()
                ->each(function (ListingPhoto $photo) use (&$urls): void {
                    $key = (string) $photo->listing_id;

                    if (($urls[$key] ?? null) === null) {
                        $urls[$key] = self::urlOf($photo->propertyPhoto);
                    }
                });
        }

        return $urls;
    }

    /** A photo's address, or null where it has none a browser can load. */
    private static function urlOf(?PropertyPhoto $photo): ?string
    {
        if ($photo === null) {
            return null;
        }

        try {
            $url = $photo->url();
        } catch (Throwable) {
            return null;
        }

        return $url === null || $url === '' ? null : $url;
    }
}
