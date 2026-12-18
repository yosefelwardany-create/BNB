<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Models;

use App\Domain\Listings\Models\Listing;
use App\Domain\Properties\Models\Property;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One value an accepted batch changed, with exactly what it replaced.
 *
 * `previous` and `applied` are each stored as `{"value": ...}`:
 *
 *  - `nightly_price`: a night's manual price. The value is `rate_override`
 *    in minor units, or null for "no manual price".
 *  - `min_stay`: a night's own minimum stay. The value is `minimum_nights`,
 *    or null for "the listing's usual minimum".
 *  - `setting`: one of the property's pricing settings, by its key
 *    (`minimum_nightly_rate`, `strategies.gap_fill.enabled`). Besides the
 *    value they hold `settings`: the settings row's fields before and after
 *    the batch (`exists` false when there was no row), so an undo puts every
 *    field back exactly, or deletes a row the batch created.
 *
 * `display` is the change as the person saw it when they accepted it.
 */
class PricingAssistantBatchChange extends BaseModel
{
    use BelongsToOrganization;

    public const TYPE_NIGHTLY_PRICE = 'nightly_price';

    public const TYPE_MIN_STAY = 'min_stay';

    public const TYPE_SETTING = 'setting';

    protected $fillable = [
        'organization_id', 'batch_id', 'suggestion_id', 'property_id', 'listing_id',
        'type', 'night', 'setting_key', 'previous', 'applied', 'display', 'position',
    ];

    protected function casts(): array
    {
        return [
            'night' => 'immutable_date',
            'previous' => 'array',
            'applied' => 'array',
            'display' => 'array',
            'position' => 'integer',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PricingAssistantBatch::class, 'batch_id');
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    /** The calendar column a night's change writes. */
    public function column(): ?string
    {
        return match ($this->type) {
            self::TYPE_NIGHTLY_PRICE => 'rate_override',
            self::TYPE_MIN_STAY => 'minimum_nights',
            default => null,
        };
    }

    /**
     * What identifies the value changed, so two batches touching the same
     * night or setting can be recognised.
     */
    public function target(): string
    {
        return $this->type === self::TYPE_SETTING
            ? sprintf('setting|%s|%s', $this->property_id, $this->setting_key)
            : sprintf('%s|%s|%s', $this->type, $this->listing_id, $this->night?->toDateString());
    }
}
