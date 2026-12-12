<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Contracts;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Integrations\DataObjects\ChannelGuestReview;
use App\Domain\Integrations\DataObjects\ChannelSyncResult;

/**
 * A channel that takes the host's review of a guest.
 *
 * Its own interface because only Channex has it, and only for Airbnb stays:
 * the review is posted against the channel's review object for the stay,
 * which exists only once Airbnb has opened the stay for reviews.
 *
 * Success means the channel accepted it, and nothing else does. It is only
 * ever called after a person confirmed the review.
 */
interface PostsGuestReviews
{
    public function postGuestReview(ChannelAccount $account, string $externalReviewId, ChannelGuestReview $review): ChannelSyncResult;
}
