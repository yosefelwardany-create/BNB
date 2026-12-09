<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Models;

use App\Domain\Listings\Models\Listing;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One price automatic pricing moved, or a person moved back.
 *
 * Every row says which night, what it cost before and after, and why: the
 * strategies and the run that did it. Kept after a revert (the revert is a
 * row of its own pointing back at it), so the log reads as what actually
 * happened to the price, in order.
 *
 *  - automatic: a recompute changed the night's price.
 *  - revert: a person put a change back. The night is then held.
 *  - switched_off: Automatic was turned off, and the night went back to the
 *    price without automation.
 */
class AutomaticPricingChange extends BaseModel
{
    use BelongsToOrganization;

    public const KIND_AUTOMATIC = 'automatic';

    public const KIND_REVERT = 'revert';

    public const KIND_SWITCHED_OFF = 'switched_off';

    protected $fillable = [
        'organization_id', 'property_id', 'listing_id', 'night', 'kind', 'trigger', 'currency',
        'old_rate', 'new_rate', 'old_basis_points', 'new_basis_points', 'reason', 'strategies',
        'run_id', 'user_id', 'reverts_change_id',
    ];

    protected function casts(): array
    {
        return [
            'night' => 'immutable_date',
            'old_rate' => 'integer',
            'new_rate' => 'integer',
            'old_basis_points' => 'integer',
            'new_basis_points' => 'integer',
            'strategies' => 'array',
            'reverted_at' => 'immutable_datetime',
        ];
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function revertedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reverted_by_id');
    }
}
