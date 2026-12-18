<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant\Data;

/**
 * One night from today on, as the pricing bot may change it.
 *
 * `price` is what the night costs now, worked out exactly as the Pricing
 * page and a guest's quote work it out (rules, automatic pricing while it is
 * on, the floor, then a manual price). Amounts are minor units of the
 * property's currency.
 */
final class FutureNight
{
    public function __construct(
        public readonly string $date,
        public readonly int $price,
        public readonly int $sold = 0,
        /** Units still for sale: 0 for a booked or closed night. */
        public readonly int $open = 1,
        /** A manual price on the night, if any. */
        public readonly ?int $override = null,
        /** What automatic pricing has set for the night, in basis points. */
        public readonly int $automaticBasisPoints = 0,
        /** The minimum stay for arrivals on this night. */
        public readonly int $minStay = 1,
        /** The night's own minimum stay, null when it follows the listing's. */
        public readonly ?int $minStayOverride = null,
        public readonly bool $closedToArrival = false,
        /**
         * The manual price was written by a batch of the bot's suggestions a
         * person accepted and has not undone, so the bot may move it again.
         * Any other manual price is a person's, and the bot leaves it alone.
         */
        public readonly bool $priceSetByAssistant = false,
        /** The same for the night's own minimum stay. */
        public readonly bool $minStaySetByAssistant = false,
        /**
         * What the night would cost without the bot's own manual price: the
         * rules, automatic pricing and the floor. Null when it has none.
         */
        public readonly ?int $usualPrice = null,
    ) {}

    /**
     * The price the bot measures its steps from: the usual price where an
     * accepted suggestion set the night's price, so that suggestions
     * accepted run after run do not pile up; otherwise the price now.
     */
    public function basis(): int
    {
        return $this->priceSetByAssistant && $this->usualPrice !== null ? $this->usualPrice : $this->price;
    }

    public function isOpen(): bool
    {
        return $this->open > 0;
    }

    public function sellable(): int
    {
        return $this->sold + $this->open;
    }

    /** A manual price a person set, which the bot does not touch. */
    public function hasPersonPrice(): bool
    {
        return $this->override !== null && ! $this->priceSetByAssistant;
    }

    /** A minimum stay a person set on the night itself, which the bot does not touch. */
    public function hasPersonMinStay(): bool
    {
        return $this->minStayOverride !== null && ! $this->minStaySetByAssistant;
    }
}
