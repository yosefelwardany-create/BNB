<?php

declare(strict_types=1);

namespace App\Domain\Operations\Models;

use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One fixed viewpoint in an apartment: "Kitchen, from the door".
 */
class PhotoAngle extends BaseModel
{
    use BelongsToOrganization, SoftDeletes;

    protected $fillable = ['organization_id', 'photo_standard_id', 'room', 'name', 'guidance', 'look_for', 'position'];

    public function standard(): BelongsTo
    {
        return $this->belongsTo(PhotoStandard::class, 'photo_standard_id');
    }

    /** The reference photo in use now. */
    public function reference(): HasOne
    {
        return $this->hasOne(PhotoReference::class)->whereNull('retired_at');
    }

    public function shots(): HasMany
    {
        return $this->hasMany(PhotoShot::class);
    }

    public function label(): string
    {
        return $this->room.': '.$this->name;
    }
}
