<?php

declare(strict_types=1);

namespace App\Domain\Operations\Models;

use App\Domain\Operations\CleanerPortal\SupplyCatalogue;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A supply running low at a property, flagged by a cleaner from a turnover.
 *
 * Open until somebody restocks it. A mistaken tap is withdrawn by marking it
 * resolved by the cleaner who made it, so the record of what was said stays.
 */
class TurnoverSupplyFlag extends BaseModel
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id', 'task_id', 'property_id', 'item', 'note',
        'flagged_by_id', 'resolved_at', 'resolved_by_id',
    ];

    protected function casts(): array
    {
        return ['resolved_at' => 'immutable_datetime'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function flaggedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'flagged_by_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(TaskPhoto::class, 'supply_flag_id');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('resolved_at');
    }

    public function isOpen(): bool
    {
        return $this->resolved_at === null;
    }

    public function label(): string
    {
        return SupplyCatalogue::label($this->item);
    }
}
