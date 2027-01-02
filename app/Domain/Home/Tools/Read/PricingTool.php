<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Properties\Models\Property;
use App\Support\Money\Money;

/**
 * How prices are set at each property. Looks only: the mode and the minimum
 * price stay decisions on the Pricing page.
 */
class PricingTool extends Looks
{
    private const MODES = [
        PropertyPricing::MODE_OFF => 'Off',
        PropertyPricing::MODE_SUGGEST => 'Suggests, and a person decides',
        PropertyPricing::MODE_AUTOMATIC => 'Automatic',
    ];

    public static function key(): string
    {
        return 'pricing_status';
    }

    public function describe(): string
    {
        return 'How prices are set at each property, and the minimum nightly price';
    }

    public function permissions(): array
    {
        return ['revenue.view'];
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $settings = PropertyPricing::query()->whereIn('property_id', $context->ids())->get()->keyBy('property_id');
        $mode = fn (Property $property): string => $settings->get($property->getKey())?->mode ?? PropertyPricing::MODE_OFF;
        $counts = $context->properties->countBy(fn (Property $property): string => $mode($property));

        return new HomeAnswer(
            'Automatic pricing: '.Words::list(collect(self::MODES)
                ->filter(fn (string $label, string $key): bool => ($counts[$key] ?? 0) > 0)
                ->map(fn (string $label, string $key): string => $counts[$key].' '.match ($key) {
                    PropertyPricing::MODE_AUTOMATIC => 'on',
                    PropertyPricing::MODE_SUGGEST => 'suggesting only',
                    default => 'off',
                })->values()->all()).'.',
            [
                Blocks::table(null, [['property', 'Property', 'text'], ['mode', 'Pricing', 'text'], ['floor', 'Minimum night', 'money']], $context->properties->map(function (Property $property) use ($settings, $mode): array {
                    $row = $settings->get($property->getKey());
                    $floor = $row?->floor();

                    return [
                        'property' => $property->displayName(),
                        'mode' => self::MODES[$mode($property)] ?? $mode($property),
                        'floor' => $floor === null ? null : Money::of($floor, (string) ($row->currency ?? $property->currency))->jsonSerialize(),
                        '_href' => '/pricing?property='.$property->getKey(),
                    ];
                })->all()),
                Blocks::step('Changing the mode, a minimum price or a night’s price is done on the Pricing page, where each change is approved.', 'Open Pricing', '/pricing'),
            ],
        );
    }
}
