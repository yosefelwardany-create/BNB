<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Models;

use App\Domain\Listings\Models\Listing;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What automatic pricing set for one night of one listing.
 *
 * Stored as an adjustment in basis points on the rule-priced rate (-500 is 5%
 * lower), not as a finished price. A person who changes the base rate or a
 * pricing rule then sees the adjustment carried over onto the new number
 * straight away, rather than an old price pinned until the next recompute.
 *
 * Read by the pricing engine only while the property is Automatic. Leaving
 * Automatic deletes these rows (each price that moves back is logged and
 * pushed), so a stale row can never price anything.
 *
 * A held night is one a person reverted: automation leaves it alone until it
 * has passed, or until Automatic is switched off and on again.
 */
class AutomaticNightRate extends BaseModel
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id', 'property_id', 'listing_id', 'night',
        'adjustment_basis_points', 'strategies', 'is_held', 'run_id',
    ];

    protected $attributes = [
        'adjustment_basis_points' => 0,
        'is_held' => false,
    ];

    protected function casts(): array
    {
        return [
            'night' => 'immutable_date',
            'adjustment_basis_points' => 'integer',
            'strategies' => 'array',
            'is_held' => 'boolean',
        ];
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    /**
     * A rate moved by an adjustment in basis points.
     *
     * The one place the arithmetic lives, so the pricing engine, the preview
     * and the recompute agree to the cent about what a night costs.
     */
    public static function applyTo(Money $rate, int $basisPoints): Money
    {
        if ($basisPoints === 0) {
            return $rate;
        }

        return $rate->add($rate->multiply($basisPoints / 10000));
    }

    /**
     * "Last-minute decay -15%, Weekend +10%".
     */
    public function describe(): string
    {
        return self::describeStrategies($this->strategies ?? [], $this->adjustment_basis_points);
    }

    /**
     * @param  list<array{key?: string, label?: string, basis_points?: int}>  $strategies
     */
    public static function describeStrategies(array $strategies, int $basisPoints): string
    {
        $parts = array_map(
            fn (array $s): string => sprintf('%s %s', $s['label'] ?? $s['key'] ?? 'Strategy', self::percent((int) ($s['basis_points'] ?? 0))),
            $strategies,
        );

        return $parts === [] ? self::percent($basisPoints) : implode(', ', $parts);
    }

    public static function percent(int $basisPoints): string
    {
        $value = rtrim(rtrim(number_format(abs($basisPoints) / 100, 2, '.', ''), '0'), '.');

        return ($basisPoints < 0 ? '-' : '+').$value.'%';
    }
}
