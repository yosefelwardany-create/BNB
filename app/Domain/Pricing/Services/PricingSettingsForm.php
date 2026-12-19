<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Strategies\StrategyCatalogue;
use App\Domain\Properties\Models\Property;

/**
 * What a person may type in a property's pricing settings, and how typed
 * settings go onto the settings row.
 *
 * One copy for every writer of these settings: the Pricing page's save and
 * its live preview, and the pricing bot when a person accepts a suggested
 * setting (or undoes one). A setting the bot changes is therefore checked by
 * exactly the rules a person's change is, and lands on the row the same way.
 */
final class PricingSettingsForm
{
    /**
     * The floor's two amounts and the strategies.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'minimum_nightly_rate' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'fixed_costs_per_night' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
        ] + StrategyCatalogue::rules();
    }

    /**
     * Put typed settings on a settings row: the floor's two amounts, and the
     * strategies merged over what is there. Saves nothing.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fill(PropertyPricing $settings, array $data, Property $property): void
    {
        if (array_key_exists('minimum_nightly_rate', $data)) {
            $settings->minimum_nightly_rate = $data['minimum_nightly_rate'] ?: null;
        }

        if (array_key_exists('fixed_costs_per_night', $data)) {
            $settings->fixed_costs_per_night = $data['fixed_costs_per_night'] ?: null;
        }

        if (array_key_exists('strategies', $data)) {
            $current = $settings->strategyConfig();

            foreach ((array) $data['strategies'] as $key => $given) {
                if (isset($current[$key]) && is_array($given)) {
                    $current[$key] = array_merge($current[$key], $given);
                }
            }

            $settings->strategies = StrategyCatalogue::normalise($current);
        }

        // The amounts are typed in the property's currency.
        $settings->currency = $property->currency;
    }
}
