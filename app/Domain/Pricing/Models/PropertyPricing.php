<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Models;

use App\Domain\Listings\Models\Listing;
use App\Domain\Pricing\Strategies\StrategyCatalogue;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A property's pricing mode, its strategies and its minimum nightly price.
 *
 * **Off is the default, and a missing row is Off.** No migration and no
 * seeder writes one of these. A property only ever leaves Off because a
 * person chose Suggest only, or chose Automatic through the preview and
 * confirm, which records who and when.
 *
 *  - Off: nothing automatic is computed or written.
 *  - Suggest only: the Pricing page shows what the strategies would set.
 *    Nothing is written and nothing reaches a channel.
 *  - Automatic: the recompute writes the strategies' adjustments
 *    ({@see AutomaticNightRate}), logs each change and marks the channels.
 *
 * **The floor.** The minimum nightly price is the higher of the two amounts
 * here: the minimum a person typed, and the fixed costs per night (cleaning
 * spread over an average stay, the platform's fee). A night priced below its
 * own fixed costs loses money however full the calendar is, so the costs are
 * a floor in their own right. Both are optional; with neither set there is no
 * floor and every night prices exactly as it did before this existed.
 *
 * The floor applies in every mode, because a person set it: once set, the
 * pricing engine raises any computed night below it (rules, strategies and
 * all). A manual calendar price is the exception and is never raised: that
 * is a person's explicit choice. New manual prices below the floor are
 * refused at the calendar and at the agent instead.
 *
 * Amounts are in `currency`, the property's when they were saved. A listing
 * sold in another currency is not clamped, because nothing here converts.
 */
class PropertyPricing extends BaseModel
{
    use BelongsToOrganization;

    public const MODE_OFF = 'off';

    public const MODE_SUGGEST = 'suggest';

    public const MODE_AUTOMATIC = 'automatic';

    public const MODES = [self::MODE_OFF, self::MODE_SUGGEST, self::MODE_AUTOMATIC];

    protected $table = 'property_pricing_settings';

    protected $fillable = [
        'organization_id', 'property_id', 'mode', 'currency',
        'minimum_nightly_rate', 'fixed_costs_per_night', 'strategies', 'updated_by_id',
    ];

    protected $attributes = [
        'mode' => self::MODE_OFF,
    ];

    protected function casts(): array
    {
        return [
            'minimum_nightly_rate' => 'integer',
            'fixed_costs_per_night' => 'integer',
            'strategies' => 'array',
            'activated_at' => 'immutable_datetime',
            'last_midnight_run_on' => 'immutable_date',
            'last_run_at' => 'immutable_datetime',
        ];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function activatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by_id');
    }

    /**
     * The property's settings, or the defaults (Off, no floor) unsaved.
     */
    public static function for(Property $property): self
    {
        return self::query()->where('property_id', $property->getKey())->first()
            ?? new self([
                'organization_id' => $property->organization_id,
                'property_id' => $property->getKey(),
                'currency' => $property->currency,
                'mode' => self::MODE_OFF,
            ]);
    }

    /**
     * The settings that price a listing, read by its own organization rather
     * than the bound tenant: the pricing engine is also called from the public
     * booking site and from console commands.
     */
    public static function forListing(Listing $listing): ?self
    {
        if ($listing->property_id === null) {
            return null;
        }

        return self::query()
            ->forOrganization($listing->organization_id)
            ->where('property_id', $listing->property_id)
            ->first();
    }

    public function isAutomatic(): bool
    {
        return $this->mode === self::MODE_AUTOMATIC;
    }

    public function isOff(): bool
    {
        return $this->mode === self::MODE_OFF;
    }

    /**
     * The minimum nightly price in minor units: the higher of the minimum and
     * the fixed costs per night, or null when neither is set.
     */
    public function floor(): ?int
    {
        $amounts = array_filter(
            [$this->minimum_nightly_rate, $this->fixed_costs_per_night],
            fn (?int $amount): bool => $amount !== null && $amount > 0,
        );

        return $amounts === [] ? null : max($amounts);
    }

    /**
     * The floor as money in a listing's currency, or null when there is none
     * or the listing is sold in a currency the floor was not set in.
     */
    public function floorIn(string $currency): ?Money
    {
        $floor = $this->floor();

        if ($floor === null || strtoupper((string) $this->currency) !== strtoupper($currency)) {
            return null;
        }

        return Money::of($floor, $currency);
    }

    /**
     * The strategies with every parameter filled in.
     *
     * @return array<string, array<string, mixed>>
     */
    public function strategyConfig(): array
    {
        return StrategyCatalogue::normalise($this->strategies);
    }

    /**
     * Why a manual price is refused, or null when it is allowed.
     *
     * The floor's rule for people and agents typing a price: a new manual
     * price below the minimum is refused rather than kept, so a mistyped zero
     * cannot sell a night for nothing. Somebody who means it lowers the
     * minimum first.
     */
    public static function refusalFor(?self $settings, int $amount, string $currency): ?string
    {
        $floor = $settings?->floorIn($currency);

        if ($floor === null || $amount >= $floor->minorUnits) {
            return null;
        }

        return sprintf(
            'That is below this property\'s minimum nightly price of %s %s. Lower the minimum on the Pricing page first if you mean it. Nothing was changed.',
            $floor->toDecimal(),
            $floor->currency,
        );
    }
}
