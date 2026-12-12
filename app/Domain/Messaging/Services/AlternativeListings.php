<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Listings\Models\Listing;
use App\Domain\Listings\Services\AirbnbBookingLinks;
use App\Domain\Listings\Support\AirbnbBookingLink;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\SuggestionText;
use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\DataObjects\PricingContext;
use App\Domain\Pricing\Services\PricingEngine;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Other listings of the account a guest could book for their dates, when the
 * one they asked about cannot be: each checked by the availability engine
 * (every night free, enough room, minimum and maximum stay, blocked days,
 * the imported calendar), priced by the pricing engine (so the price floor
 * holds), with its booking link and a suggestion a person can put in the
 * reply. Nothing is sent: the suggestion goes into the composer.
 *
 * Bounded however large the account: one query reads the candidates (at most
 * {@see MAX_CANDIDATES}), two more rank them by what is already known to be
 * taken, and the engines run on at most {@see MAX_CHECKS} of them, stopping
 * at {@see MAX_RESULTS} that can be booked. The links for those are read in
 * two queries for all of them together.
 */
final class AlternativeListings
{
    /** Listings read as candidates. */
    public const MAX_CANDIDATES = 300;

    /** Candidates the availability and pricing engines are run on. */
    public const MAX_CHECKS = 12;

    /** Alternatives returned. */
    public const MAX_RESULTS = 6;

    /** Longest stay searched for. */
    public const MAX_NIGHTS = 90;

    public function __construct(
        private readonly ConversationStay $stays,
        private readonly AccessControl $access,
        private readonly PricingEngine $pricing,
        private readonly AirbnbBookingLinks $links,
        private readonly MessageTranslations $translations,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function find(
        Conversation $conversation,
        Organization $organization,
        User $user,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
        int $guests,
    ): array {
        $checkIn = $checkIn->startOfDay();
        $checkOut = $checkOut->startOfDay();
        $nights = (int) $checkIn->diffInDays($checkOut);
        $requested = $this->stays->listingFor($conversation);
        $language = $this->translations->accountLanguage($organization);

        $candidates = $this->candidates($user, $requested, $guests);
        $ranked = $this->rank($candidates, $requested, $conversation, $checkIn, $checkOut, $guests);

        $found = [];
        $checked = 0;

        foreach ($ranked as $listing) {
            if (count($found) >= self::MAX_RESULTS || $checked >= self::MAX_CHECKS) {
                break;
            }

            $checked++;
            $priced = $this->priced($listing, $checkIn, $checkOut, $guests);

            if ($priced !== null) {
                $found[] = $priced;
            }
        }

        $requestedProperty = $requested?->property ?? $conversation->property;
        $requestedStanding = $requestedProperty === null
            ? ['checked' => false, 'available' => null, 'reasons' => [], 'listing_id' => $requested?->getKey()]
            : ['checked' => true, 'listing_id' => $requested?->getKey()] + $this->stays->check(
                $requested,
                $requestedProperty,
                $checkIn,
                $checkOut,
                $guests,
                $conversation->reservation_id,
            );
        $unavailable = $requestedStanding['available'] === false;

        $listings = new Collection(array_map(fn (array $row): Listing => $row['listing'], $found));
        $listings->loadMissing('property.coverPhoto');
        $links = $this->links->forListings($listings);

        $alternatives = array_map(function (array $row) use ($links, $checkIn, $checkOut, $guests, $nights, $requested, $language, $unavailable): array {
            /** @var Listing $listing */
            $listing = $row['listing'];
            $link = $links[$listing->getKey()] ?? ['url' => null, 'source' => null];
            $url = $link['url'] === null ? null : AirbnbBookingLink::withStay($link['url'], $checkIn, $checkOut, $guests);

            return [
                'listing' => [
                    'id' => $listing->getKey(),
                    'name' => $listing->name,
                    'title' => $listing->displayTitle(),
                    'max_occupancy' => $listing->maxOccupancy(),
                    'bedrooms' => $listing->resolved('bedrooms'),
                ],
                'property' => [
                    'id' => $listing->property_id,
                    'name' => $listing->property?->name,
                    'city' => $listing->property?->city,
                ],
                'same_property' => $requested !== null && $requested->property_id === $listing->property_id,
                'photo_url' => $this->photoUrl($listing),
                'nights' => $nights,
                'total' => $row['total']->jsonSerialize(),
                'nightly' => $row['nightly']->jsonSerialize(),
                'booking_link' => [
                    'url' => $link['url'],
                    'source' => $link['source'],
                    'with_dates_url' => $url !== $link['url'] ? $url : null,
                ],
                'suggestion' => [
                    'text' => SuggestionText::write($language, $listing->displayTitle(), $checkIn, $checkOut, $guests, $row['total'], $url ?? $link['url'], $unavailable),
                    'text_without_price' => SuggestionText::write($language, $listing->displayTitle(), $checkIn, $checkOut, $guests, null, $url ?? $link['url'], $unavailable),
                ],
            ];
        }, $found);

        return [
            'check_in' => $checkIn->toDateString(),
            'check_out' => $checkOut->toDateString(),
            'nights' => $nights,
            'guests' => $guests,
            'language' => $language,
            'requested' => $requestedStanding,
            'alternatives' => array_values($alternatives),
            'considered' => $ranked->count(),
            'checked' => $checked,
            'more_possible' => $ranked->count() > $checked,
            'price_note' => 'Habitat’s price for these dates, with fees and taxes. Airbnb or another channel may show the guest a different total.',
        ];
    }

    /**
     * The account's other bookable listings this person may see, that hold
     * the party.
     *
     * @return Collection<int, Listing>
     */
    private function candidates(User $user, ?Listing $requested, int $guests): Collection
    {
        $allowed = $this->access->restrictedPropertyIds($user);

        if ($allowed === []) {
            return new Collection;
        }

        return Listing::query()
            ->bookable()
            ->with('property')
            ->when($allowed !== null, fn ($query) => $query->whereIn('property_id', $allowed))
            ->when($requested !== null, fn ($query) => $query->whereKeyNot($requested->getKey()))
            ->orderBy('name')
            ->orderBy('id')
            ->limit(self::MAX_CANDIDATES)
            ->get()
            ->filter(fn (Listing $listing): bool => $listing->property !== null && $listing->maxOccupancy() >= $guests)
            ->values();
    }

    /**
     * Likeliest first: nothing already booked or blocked on those dates,
     * then the same building, the same city, and the closest fit.
     *
     * @param  Collection<int, Listing>  $candidates
     * @return Collection<int, Listing>
     */
    private function rank(
        Collection $candidates,
        ?Listing $requested,
        Conversation $conversation,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
        int $guests,
    ): Collection {
        if ($candidates->isEmpty()) {
            return $candidates;
        }

        $from = $checkIn->toDateString();
        $to = $checkOut->toDateString();

        $booked = Reservation::query()
            ->blocking()
            ->overlapping($from, $to)
            ->whereIn('property_id', $candidates->pluck('property_id')->unique()->values()->all())
            ->distinct()
            ->pluck('property_id')
            ->flip();

        $blocked = CalendarDay::query()
            ->whereIn('listing_id', $candidates->modelKeys())
            ->between($from, $to)
            ->where('is_blocked', true)
            ->distinct()
            ->pluck('listing_id')
            ->flip();

        $property = $requested?->property ?? $conversation->property;
        $city = $property?->city === null ? null : mb_strtolower(trim((string) $property->city));

        return $candidates->sortBy([
            fn (Listing $a, Listing $b): int => $this->taken($a, $booked, $blocked) <=> $this->taken($b, $booked, $blocked),
            fn (Listing $a, Listing $b): int => ($property !== null && $b->property_id === $property->getKey()) <=> ($property !== null && $a->property_id === $property->getKey()),
            fn (Listing $a, Listing $b): int => $this->sameCity($b, $city) <=> $this->sameCity($a, $city),
            fn (Listing $a, Listing $b): int => ($a->maxOccupancy() - $guests) <=> ($b->maxOccupancy() - $guests),
        ])->values();
    }

    /**
     * @param  BaseCollection<string, int>  $booked
     * @param  BaseCollection<string, int>  $blocked
     */
    private function taken(Listing $listing, BaseCollection $booked, BaseCollection $blocked): int
    {
        return (int) ($blocked->has($listing->getKey()) || $booked->has($listing->property_id));
    }

    private function sameCity(Listing $listing, ?string $city): bool
    {
        return $city !== null && mb_strtolower(trim((string) $listing->property?->city)) === $city;
    }

    /**
     * The listing's total and nightly price when it can be booked for the
     * stay, or null when it cannot (or cannot be priced, which is logged and
     * treated as unavailable rather than shown with a made-up price).
     *
     * @return array{listing: Listing, total: Money, nightly: Money}|null
     */
    private function priced(Listing $listing, CarbonImmutable $checkIn, CarbonImmutable $checkOut, int $guests): ?array
    {
        $property = $listing->property;

        if ($property === null) {
            return null;
        }

        $available = $this->stays->check($listing, $property, $checkIn, $checkOut, $guests);

        if ($available['available'] !== true) {
            return null;
        }

        try {
            $quote = $this->pricing->quote(new PricingContext(
                listing: $listing,
                checkIn: $checkIn,
                checkOut: $checkOut,
                adults: $guests,
            ));
        } catch (Throwable $exception) {
            Log::warning('An alternative listing could not be priced.', [
                'listing_id' => $listing->getKey(),
                'exception_type' => $exception::class,
            ]);

            return null;
        }

        $total = $quote->grandTotal();

        if (! $total->isPositive()) {
            return null;
        }

        return ['listing' => $listing, 'total' => $total, 'nightly' => $quote->averageNightlyRate()];
    }

    private function photoUrl(Listing $listing): ?string
    {
        try {
            return $listing->property?->coverPhoto?->url();
        } catch (Throwable) {
            return null;
        }
    }
}
