<?php

declare(strict_types=1);

namespace App\Domain\Operations\Models;

use App\Domain\Operations\PhotoChecks\PhotoFile;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One live photo of one angle.
 *
 * The row exists before the photo: opening the camera asks the server for it,
 * and it takes one photo, within a few minutes. That is what ties a photo to
 * the moment it was asked for.
 */
class PhotoShot extends BaseModel
{
    use BelongsToOrganization;

    public const OPEN = 'open';

    public const CHECKING = 'checking';

    public const PASS = 'pass';

    public const FAIL = 'fail';

    /** Blurry, dark, from another angle: take it again. */
    public const RETAKE = 'retake';

    /** The AI could not look at it. Never treated as a pass. */
    public const UNCHECKED = 'unchecked';

    /** A check still running after this long belongs to a worker that died. */
    public const STALE_MINUTES = 4;

    protected $fillable = [
        'organization_id', 'photo_check_id', 'photo_angle_id', 'status', 'expires_at', 'taken_at',
        'disk', 'path', 'width', 'height', 'sha256', 'sharpness', 'taken_by_id',
        'photo_reference_id', 'compared_shot_id', 'reason', 'summary', 'confidence', 'provider', 'model',
        'checking_at', 'checked_at', 'notified_at',
    ];

    protected $attributes = ['status' => self::OPEN];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'taken_at' => 'immutable_datetime',
            'checking_at' => 'immutable_datetime',
            'checked_at' => 'immutable_datetime',
            'notified_at' => 'immutable_datetime',
            'sharpness' => 'float',
            'confidence' => 'float',
        ];
    }

    public function check(): BelongsTo
    {
        return $this->belongsTo(PhotoCheck::class, 'photo_check_id');
    }

    public function angle(): BelongsTo
    {
        return $this->belongsTo(PhotoAngle::class, 'photo_angle_id')->withTrashed();
    }

    public function reference(): BelongsTo
    {
        return $this->belongsTo(PhotoReference::class, 'photo_reference_id');
    }

    public function comparedShot(): BelongsTo
    {
        return $this->belongsTo(self::class, 'compared_shot_id');
    }

    public function takenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'taken_by_id');
    }

    public function findings(): HasMany
    {
        return $this->hasMany(PhotoFinding::class)->orderBy('id');
    }

    /** Whether somebody may ask for it to be checked again. */
    public function canRecheck(): bool
    {
        return $this->path !== null && ($this->status === self::UNCHECKED
            || ($this->status === self::CHECKING && $this->checking_at?->lessThan(now()->subMinutes(self::STALE_MINUTES)) === true));
    }

    public function url(): ?string
    {
        return PhotoFile::url($this->disk, $this->path);
    }
}
