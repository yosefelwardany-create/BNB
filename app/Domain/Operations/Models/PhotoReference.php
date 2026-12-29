<?php

declare(strict_types=1);

namespace App\Domain\Operations\Models;

use App\Domain\Operations\PhotoChecks\PhotoFile;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An angle's reference photo. Replacing one retires it rather than deleting
 * it: earlier checks were made against it.
 */
class PhotoReference extends BaseModel
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id', 'photo_angle_id', 'disk', 'path', 'width', 'height', 'sha256', 'sharpness',
        'pitch', 'roll', 'heading', 'taken_by_id', 'retired_at',
    ];

    protected function casts(): array
    {
        return ['sharpness' => 'float', 'pitch' => 'float', 'roll' => 'float', 'heading' => 'float', 'retired_at' => 'immutable_datetime'];
    }

    public function angle(): BelongsTo
    {
        return $this->belongsTo(PhotoAngle::class, 'photo_angle_id')->withTrashed();
    }

    public function takenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'taken_by_id');
    }

    /**
     * How the phone was held, for the app to guide the next photo to.
     *
     * @return array{pitch: float, roll: float|null, heading: float|null}|null
     */
    public function pose(): ?array
    {
        return $this->pitch === null ? null : ['pitch' => $this->pitch, 'roll' => $this->roll, 'heading' => $this->heading];
    }

    public function url(): ?string
    {
        return PhotoFile::url($this->disk, $this->path);
    }
}
