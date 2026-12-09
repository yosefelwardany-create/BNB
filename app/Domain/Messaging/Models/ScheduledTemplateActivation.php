<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A scheduled template switched on for one property, by a person.
 *
 * The row is the switch: no row, nothing is queued. Switching off keeps the
 * row with when and by whom, so the history of who turned guest messages on
 * and off stays readable.
 */
class ScheduledTemplateActivation extends BaseModel
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id', 'message_template_id', 'property_id',
        'activated_by_id', 'activated_at', 'deactivated_at', 'deactivated_by_id',
    ];

    protected function casts(): array
    {
        return [
            'activated_at' => 'immutable_datetime',
            'deactivated_at' => 'immutable_datetime',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(MessageTemplate::class, 'message_template_id');
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function activatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('deactivated_at');
    }
}
