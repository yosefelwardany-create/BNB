<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Models;

use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One person's conversation with the pricing bot about one property, or
 * about all of them (`scope_key` "all"). Nobody else reads it.
 */
class PricingAssistantThread extends BaseModel
{
    use BelongsToOrganization;

    public const ALL = 'all';

    protected $fillable = ['organization_id', 'user_id', 'property_id', 'scope_key'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(PricingAssistantMessage::class, 'thread_id');
    }
}
