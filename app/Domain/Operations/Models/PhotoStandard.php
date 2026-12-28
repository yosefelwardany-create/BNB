<?php

declare(strict_types=1);

namespace App\Domain\Operations\Models;

use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\Unit;
use App\Support\Concerns\Auditable;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What one apartment should look like: its fixed angles, each with a
 * reference photo. An apartment is a property, or a unit of a property that
 * has several.
 *
 * While it is active, a clean there closes only after its photo check passes.
 */
class PhotoStandard extends BaseModel
{
    use Auditable, BelongsToOrganization;

    protected $fillable = ['organization_id', 'property_id', 'unit_id', 'is_active', 'activated_at', 'activated_by_id'];

    protected $attributes = ['is_active' => false];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'activated_at' => 'immutable_datetime'];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function angles(): HasMany
    {
        return $this->hasMany(PhotoAngle::class)->orderBy('position')->orderBy('id');
    }

    /** The angles a check asks for: those with a reference photo. */
    public function readyAngles(): HasMany
    {
        return $this->angles()->whereHas('reference');
    }

    /** A unit's own standard, or the one its property has for all of it. */
    public static function forPlace(string $propertyId, ?string $unitId): ?self
    {
        return self::query()
            ->where('property_id', $propertyId)
            ->where(fn ($query) => $query->whereNull('unit_id')->when($unitId !== null, fn ($q) => $q->orWhere('unit_id', $unitId)))
            ->orderByRaw('unit_id IS NULL')
            ->first();
    }
}
