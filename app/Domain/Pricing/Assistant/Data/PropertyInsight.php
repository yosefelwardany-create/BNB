<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant\Data;

/**
 * How a property is doing, in the figures the pricing bot works from.
 *
 * Occupancy is booked nights over nights that could be sold (a night closed
 * for an owner stay or maintenance is not counted either way), from 0 to 1.
 * Money is in the property's currency, major units. A figure Habitat has no
 * data for is null, and `data_notes` says why.
 */
final class PropertyInsight
{
    /**
     * @param  array<string, float|int|null>  $metrics
     * @param  list<string>  $dataNotes
     */
    public function __construct(
        public readonly string $propertyId,
        public readonly string $propertyName,
        public readonly string $currency,
        public readonly array $metrics,
        public readonly array $dataNotes,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'property_id' => $this->propertyId,
            'property_name' => $this->propertyName,
            'currency' => $this->currency,
            'metrics' => $this->metrics,
            'data_notes' => $this->dataNotes,
        ];
    }
}
