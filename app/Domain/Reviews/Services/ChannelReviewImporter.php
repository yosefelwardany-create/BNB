<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Services;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Channels\Support\ImportCadence;
use App\Domain\Integrations\Contracts\ChannelAdapterInterface;
use App\Domain\Integrations\DataObjects\ChannelReviewPayload;
use App\Domain\Integrations\Exceptions\ChannexRequestException;
use App\Domain\Integrations\Exceptions\HostexRequestException;
use App\Domain\Integrations\Providers\Channels\ChannexChannelAdapter;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Models\ReviewPreference;
use Carbon\CarbonImmutable;

/**
 * Guests' reviews from a channel, into the Reviews screen.
 *
 * The import's `reviews` stage ({@see pull()}, hourly through
 * {@see ImportCadence}) and the import a webhook
 * asks for ({@see importNow()}) both come through here, for any adapter that
 * declares CAPABILITY_REVIEWS.
 *
 * A review is placed on its booking through the OTA's reservation code — the
 * same code the booking was imported under — and, when the booking is not
 * here, on the property its listing or Channex property is linked to. One
 * that can be placed on neither is left out and counted: a review of a
 * property this account does not manage is not this account's.
 *
 * Only properties chosen under "Which properties" on the Reviews screen are
 * brought in ({@see ReviewPreference}); none chosen is every property.
 *
 * Dedupe is {@see ReviewService::import()}'s, on the channel's review id.
 * A review seen for the first time, or one Airbnb has just stopped hiding,
 * is offered to the bot ({@see ReviewAutoReplies::consider()}), which does
 * nothing unless the property's reply mode asks it to.
 */
class ChannelReviewImporter
{
    public function __construct(
        private readonly ReviewService $reviews,
        private readonly ReviewAutoReplies $replies,
        private readonly ChannelAdapterRegistry $adapters,
    ) {}

    /**
     * The import's `reviews` stage, as its report.
     *
     * @return array<string, mixed>
     */
    public function pull(ChannelAccount $account, ChannelAdapterInterface $adapter, ?CarbonImmutable $since): array
    {
        if (! $adapter->supports(ChannelAdapterInterface::CAPABILITY_REVIEWS)) {
            return ['skipped' => sprintf('%s does not hand over reviews.', $adapter->displayName())];
        }

        try {
            $payloads = $adapter->importReviews($account, $since?->toDateTimeImmutable());
        } catch (ChannexRequestException|HostexRequestException $e) {
            return ['failed' => $e->getMessage(), 'retryable' => $e->retryable];
        }

        // A setting on the channel's side, not a fault: said once, in the
        // app's name, and not counted as a failure that holds the pull back.
        $unavailable = $adapter->reviewsUnavailable ?? null;

        if (is_string($unavailable) && $payloads === []) {
            return ['skipped' => $unavailable];
        }

        return $this->recordAll($account, $payloads) + ['issues' => $adapter->reviewIssues ?? []];
    }

    /**
     * Bring reviews in now: one review, one Channex property's, or the
     * connection's.
     *
     * @return array<string, mixed>
     */
    public function importNow(ChannelAccount $account, ?string $reviewId = null, ?string $propertyId = null): array
    {
        $adapter = $this->adapters->make((string) $account->channel);

        if ($adapter instanceof ChannexChannelAdapter && $reviewId !== null) {
            $payload = $adapter->reviewById($account, $reviewId);

            return $this->recordAll($account, $payload === null ? [] : [$payload]);
        }

        if ($adapter instanceof ChannexChannelAdapter && $propertyId !== null) {
            return $this->recordAll($account, $adapter->reviewsForProperty($account, $propertyId));
        }

        return $this->pull($account, $adapter, null);
    }

    /**
     * Store one review from a channel, or null when it is not this account's
     * to show: not placed on any property here, or outside the properties
     * chosen on the Reviews screen.
     */
    public function record(ChannelAccount $account, ChannelReviewPayload $payload): ?Review
    {
        $reservation = $this->reservationFor($account, $payload);
        $propertyId = $reservation?->property_id ?? $this->propertyFor($account, $payload);

        if ($propertyId === null || ! ReviewPreference::includes($propertyId)) {
            return null;
        }

        $scale = max(1, (int) round($payload->ratingScale));
        $scored = ($payload->metadata['has_score'] ?? true) !== false;
        $value = $scored ? max(0.0, min((float) $scale, $payload->rating)) : null;
        $replied = $payload->isReplied || ! blank($payload->response);

        $review = $this->reviews->import([
            'source' => (string) $account->channel,
            'external_id' => $payload->externalReviewId,
            'channel_account_id' => $account->getKey(),
            'ota' => $payload->ota,
            'property_id' => $propertyId,
            'reservation' => $reservation,
            'rating' => $value === null ? null : (int) round($value),
            'rating_value' => $value === null ? null : round($value, 2),
            'rating_scale' => $scale,
            'category_ratings' => $payload->categoryRatings === [] ? null : $payload->categoryRatings,
            'public_comment' => $payload->publicComment,
            'private_comment' => $payload->privateComment,
            'submitted_at' => $payload->submittedAt === null ? null : CarbonImmutable::instance($payload->submittedAt),
            'hidden_on_channel' => $payload->isHidden,
            'metadata' => array_filter([
                ...$payload->metadata,
                'reviewer_name' => $payload->reviewerName,
                'has_score' => null,
            ], static fn (mixed $value): bool => $value !== null),
            // What the channel shows as the reply, or null for none there.
            'channel_reply' => $replied && ! blank($payload->response) ? $payload->response : null,
        ]);

        if ($review->wasRecentlyCreated || $review->becameVisible) {
            $this->replies->consider($review);
        }

        return $review;
    }

    /**
     * @param  list<ChannelReviewPayload>  $payloads
     * @return array{seen: int, recorded: int, updated: int, outside_selection: int, unplaced: int}
     */
    private function recordAll(ChannelAccount $account, array $payloads): array
    {
        $report = ['seen' => count($payloads), 'recorded' => 0, 'updated' => 0, 'outside_selection' => 0, 'unplaced' => 0];

        foreach ($payloads as $payload) {
            $reservation = $this->reservationFor($account, $payload);
            $propertyId = $reservation?->property_id ?? $this->propertyFor($account, $payload);

            if ($propertyId === null) {
                $report['unplaced']++;

                continue;
            }

            if (! ReviewPreference::includes($propertyId)) {
                $report['outside_selection']++;

                continue;
            }

            $review = $this->record($account, $payload);

            if ($review !== null) {
                $review->wasRecentlyCreated ? $report['recorded']++ : $report['updated']++;
            }
        }

        return $report;
    }

    /**
     * The booking a review is about, found by the OTA's reservation code (or
     * Channex's booking id, which a booking without a code was stored under).
     * One from this connection first, then one moved here from another.
     */
    private function reservationFor(ChannelAccount $account, ChannelReviewPayload $payload): ?Reservation
    {
        $codes = array_values(array_filter([
            $payload->externalReservationId,
            $payload->metadata['booking_id'] ?? null,
        ], static fn (mixed $code): bool => is_string($code) && $code !== ''));

        if ($codes === []) {
            return null;
        }

        return Reservation::query()
            ->where(fn ($query) => $query->whereIn('external_reservation_id', $codes)->orWhereIn('external_confirmation_code', $codes))
            ->orderByRaw('CASE WHEN channel_account_id = ? THEN 0 ELSE 1 END', [$account->getKey()])
            ->orderByDesc('created_at')
            ->first();
    }

    /**
     * The property a review belongs to when its booking is not here: the one
     * its listing, or its Channex property, is linked to — and only when that
     * is a single property, never a guess between several.
     */
    private function propertyFor(ChannelAccount $account, ChannelReviewPayload $payload): ?string
    {
        if ($payload->externalListingId === null && $payload->externalPropertyId === null) {
            return null;
        }

        $properties = ChannelListing::query()
            ->where('channel_account_id', $account->getKey())
            ->where(function ($query) use ($account, $payload): void {
                if ($payload->externalListingId !== null) {
                    $query->orWhere('external_listing_id', $payload->externalListingId);
                }

                if ($payload->externalPropertyId !== null) {
                    $query->orWhere('metadata->'.$account->channel.'->property_id', $payload->externalPropertyId);
                }
            })
            ->with('listing')
            ->get()
            ->map(fn (ChannelListing $mapping): ?string => $mapping->property_id ?? $mapping->listing?->property_id)
            ->filter()
            ->unique()
            ->values();

        return $properties->count() === 1 ? $properties->first() : null;
    }
}
