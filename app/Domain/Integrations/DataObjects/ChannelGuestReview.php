<?php

declare(strict_types=1);

namespace App\Domain\Integrations\DataObjects;

/**
 * The host's review of a guest, as a channel takes it.
 *
 * `scores` are 1 to 5 by Airbnb's category names (cleanliness,
 * communication, respect_house_rules). The private note goes to the guest
 * only; an empty one is not sent.
 */
final class ChannelGuestReview
{
    /**
     * @param  array<string, int>  $scores
     */
    public function __construct(
        public readonly array $scores,
        public readonly string $publicReview,
        public readonly ?string $privateNote,
        public readonly bool $recommend,
    ) {}
}
