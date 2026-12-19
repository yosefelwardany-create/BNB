<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant\Data;

use App\Domain\Pricing\Assistant\HistoryReader;
use Carbon\CarbonImmutable;

/**
 * Everything the pricing bot knows about one property, read once and then
 * worked on without the database: its settings, the nights that have
 * passed, its bookings and the nights ahead with their prices.
 *
 * Built by {@see HistoryReader} from Habitat's
 * own records, and by hand in tests. Nothing in it comes from outside
 * Habitat: there is no market or competitor data to put in.
 */
final class PropertyHistory
{
    /**
     * @param  array<string, array<string, mixed>>  $strategies  The strategies, normalised.
     * @param  list<PastNight>  $past  Oldest first, only nights the property was on the market.
     * @param  list<Stay>  $stays  Revenue-bearing bookings over the past and the nights ahead.
     * @param  list<FutureNight>  $future  Consecutive nights from today.
     * @param  list<string>  $notes  What the reader found missing or left out.
     * @param  list<array{kind: string, name: string, window_days: int|null}>  $rules  Active pricing rules that already do part of the bot's job:
     *                                                                                 last-minute, gap and orphan night, and early booking rules.
     */
    public function __construct(
        public readonly string $propertyId,
        public readonly string $propertyName,
        public readonly string $currency,
        public readonly CarbonImmutable $today,
        public readonly ?string $listingId = null,
        public readonly string $mode = 'off',
        public readonly ?int $floor = null,
        public readonly array $strategies = [],
        public readonly int $defaultMinStay = 1,
        public readonly array $past = [],
        public readonly array $stays = [],
        public readonly array $future = [],
        public readonly array $notes = [],
        public readonly array $rules = [],
    ) {}

    /**
     * The first active pricing rule of one of these kinds, if any.
     *
     * @return array{kind: string, name: string, window_days: int|null}|null
     */
    public function rule(string ...$kinds): ?array
    {
        foreach ($this->rules as $rule) {
            if (in_array($rule['kind'], $kinds, true)) {
                return $rule;
            }
        }

        return null;
    }

    public function hasListing(): bool
    {
        return $this->listingId !== null;
    }

    /**
     * The days of the week (0 = Sunday) counted as the weekend: the
     * property's own choice on its weekend strategy, Friday and Saturday
     * nights unless it chose others.
     *
     * @return list<int>
     */
    public function weekendDays(): array
    {
        $days = $this->strategies['weekday_premiums']['weekend_days'] ?? [5, 6];
        $days = array_values(array_unique(array_map('intval', (array) $days)));

        return $days === [] ? [5, 6] : $days;
    }

    public function strategyEnabled(string $key): bool
    {
        return (bool) ($this->strategies[$key]['enabled'] ?? false);
    }

    public function isAutomatic(): bool
    {
        return $this->mode === 'automatic';
    }
}
