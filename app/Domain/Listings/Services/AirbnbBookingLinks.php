<?php

declare(strict_types=1);

namespace App\Domain\Listings\Services;

use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Listings\Models\Listing;
use App\Domain\Listings\Support\AirbnbBookingLink;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Collection;

/**
 * Each listing's Airbnb booking link: the one staff typed, else one worked
 * out from the Airbnb listing id a channel told us.
 *
 * Where the id comes from, in order:
 *
 *  1. the listing's channel mapping: a `/rooms/` address the channel gave as
 *     the listing's address, or, through Hostex, the one Airbnb listing the
 *     Hostex property is connected to (`metadata.hostex_channels`);
 *  2. a booking of the listing imported through Hostex from Airbnb, which
 *     names the Airbnb listing it was made on.
 *
 * Channex names a room type, never the Airbnb listing behind it, so a listing
 * sold only through Channex has no derived link: staff paste theirs once and
 * it is used from then on.
 *
 * Two different ids for one listing is no answer at all: nothing is derived
 * rather than one picked. Read for a whole set of listings at once, in two
 * queries whatever its size.
 */
final class AirbnbBookingLinks
{
    public const SOURCE_CUSTOM = 'custom';

    public const SOURCE_DERIVED = 'derived';

    /**
     * @param  Collection<int, Listing>  $listings
     * @return array<string, array{listing_id: string, url: ?string, source: ?string, custom_url: ?string, derived_url: ?string, airbnb_listing_id: ?string, derived_from: ?string}>
     */
    public function forListings(Collection $listings): array
    {
        $ids = $listings->map(fn (Listing $listing): string => (string) $listing->getKey())->values()->all();

        if ($ids === []) {
            return [];
        }

        $fromChannels = $this->idsFromChannels($ids);
        $fromBookings = $this->idsFromBookings($ids);

        $links = [];

        foreach ($listings as $listing) {
            $key = (string) $listing->getKey();
            $channel = $fromChannels[$key] ?? [];
            [$airbnbId, $from] = match (true) {
                count($channel) === 1 => [$channel[0], 'channel'],
                $channel === [] && count($fromBookings[$key] ?? []) === 1 => [$fromBookings[$key][0], 'booking'],
                default => [null, null],
            };

            $links[$key] = $this->describe($listing, $airbnbId, $from);
        }

        return $links;
    }

    /**
     * @return array{listing_id: string, url: ?string, source: ?string, custom_url: ?string, derived_url: ?string, airbnb_listing_id: ?string, derived_from: ?string}
     */
    public function forListing(Listing $listing): array
    {
        return $this->forListings(collect([$listing]))[(string) $listing->getKey()];
    }

    /**
     * @return array{listing_id: string, url: ?string, source: ?string, custom_url: ?string, derived_url: ?string, airbnb_listing_id: ?string, derived_from: ?string}
     */
    private function describe(Listing $listing, ?string $airbnbId, ?string $from): array
    {
        $custom = AirbnbBookingLink::normalise($listing->getAttribute('airbnb_booking_url'));
        $derived = AirbnbBookingLink::fromListingId($airbnbId);

        return [
            'listing_id' => (string) $listing->getKey(),
            'url' => $custom ?? $derived,
            'source' => $custom !== null ? self::SOURCE_CUSTOM : ($derived !== null ? self::SOURCE_DERIVED : null),
            'custom_url' => $custom,
            'derived_url' => $derived,
            'airbnb_listing_id' => $custom !== null ? AirbnbBookingLink::roomsId($custom) : ($derived !== null ? $airbnbId : null),
            'derived_from' => $custom === null && $derived !== null ? $from : null,
        ];
    }

    /**
     * Airbnb listing ids the listings' channel mappings name, distinct, per
     * listing.
     *
     * @param  list<string>  $ids
     * @return array<string, list<string>>
     */
    private function idsFromChannels(array $ids): array
    {
        $found = [];

        $mappings = ChannelListing::query()
            ->whereIn('listing_id', $ids)
            ->get(['id', 'organization_id', 'listing_id', 'external_url', 'metadata']);

        foreach ($mappings as $mapping) {
            $listingId = (string) $mapping->listing_id;
            $metadata = is_array($mapping->metadata) ? $mapping->metadata : [];

            $fromUrl = AirbnbBookingLink::roomsId($mapping->external_url);
            if ($fromUrl !== null) {
                $found[$listingId][] = $fromUrl;
            }

            $airbnb = array_values(array_filter(
                is_array($metadata['hostex_channels'] ?? null) ? $metadata['hostex_channels'] : [],
                fn (mixed $channel): bool => is_array($channel) && ($channel['channel_type'] ?? null) === 'airbnb'
                    && AirbnbBookingLink::fromListingId($channel['listing_id'] ?? null) !== null,
            ));

            if (count($airbnb) === 1) {
                $found[$listingId][] = trim((string) $airbnb[0]['listing_id']);
            }
        }

        return array_map(fn (array $list): array => array_values(array_unique($list)), $found);
    }

    /**
     * Airbnb listing ids named by bookings of the listings imported through
     * Hostex from Airbnb, distinct, per listing. One query.
     *
     * @param  list<string>  $ids
     * @return array<string, list<string>>
     */
    private function idsFromBookings(array $ids): array
    {
        $rows = Reservation::query()
            ->whereIn('listing_id', $ids)
            ->where('source', 'hostex')
            ->whereRaw("source_metadata->'hostex'->>'channel_type' = 'airbnb'")
            ->whereRaw("coalesce(source_metadata->'hostex'->>'listing_id', '') <> ''")
            ->selectRaw("DISTINCT listing_id, source_metadata->'hostex'->>'listing_id' AS airbnb_listing_id")
            ->limit(500)
            ->toBase()
            ->get();

        $found = [];

        foreach ($rows as $row) {
            if (AirbnbBookingLink::fromListingId($row->airbnb_listing_id) !== null) {
                $found[(string) $row->listing_id][] = trim((string) $row->airbnb_listing_id);
            }
        }

        return $found;
    }
}
