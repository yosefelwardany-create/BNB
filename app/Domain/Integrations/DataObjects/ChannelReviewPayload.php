<?php

declare(strict_types=1);

namespace App\Domain\Integrations\DataObjects;

/**
 * A review as published on a channel.
 *
 * `categoryRatings` uses the platform's own category names; adapters map the
 * channel's vocabulary onto them so reports compare like with like.
 *
 * The fields after `response` came with channel managers. `ota` is the site
 * the guest booked on when the channel relays several ("airbnb",
 * "booking.com"); `externalPropertyId` places a review whose booking is not
 * here; `isHidden` is Airbnb keeping a review back until the host has
 * reviewed the guest; `isReplied` is the channel saying a reply is already
 * public, whoever wrote it.
 */
final class ChannelReviewPayload
{
    /**
     * @param  array<string, float>  $categoryRatings
     */
    public function __construct(
        public readonly string $externalReviewId,
        public readonly ?string $externalReservationId,
        public readonly ?string $externalListingId,
        public readonly float $rating,
        public readonly float $ratingScale = 5.0,
        public readonly ?string $publicComment = null,
        public readonly ?string $privateComment = null,
        public readonly ?string $reviewerName = null,
        public readonly array $categoryRatings = [],
        public readonly ?\DateTimeImmutable $submittedAt = null,
        public readonly ?string $response = null,
        public readonly ?string $ota = null,
        public readonly ?string $externalPropertyId = null,
        public readonly bool $isHidden = false,
        public readonly bool $isReplied = false,
        /** @var array<string, mixed> */
        public readonly array $metadata = [],
    ) {}
}
