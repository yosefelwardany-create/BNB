<?php

declare(strict_types=1);

namespace App\Domain\Operations\Models;

use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\ReservationFeeClaim;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something a photo showed.
 *
 * Cleanliness, arrangement and missing items are for the cleaner to put right
 * and hold the clean open. Damage is for operations: a cleaner cannot mend a
 * cracked mirror, so it never holds a clean open, and it is only ever
 * "possible" until a person decides what to do about it.
 */
class PhotoFinding extends BaseModel
{
    use BelongsToOrganization;

    public const DAMAGE = 'damage';

    public const KINDS = ['cleanliness', 'arrangement', 'missing', self::DAMAGE];

    public const SEVERITIES = ['minor', 'moderate', 'major'];

    public const OPEN = 'open';

    public const RESOLVED = 'resolved';

    /** A person said it was not a problem. */
    public const DISMISSED = 'dismissed';

    protected $fillable = [
        'organization_id', 'photo_check_id', 'photo_shot_id', 'photo_angle_id', 'property_id',
        'kind', 'severity', 'note', 'fix', 'location', 'status', 'decided_by_id', 'decided_at',
        'task_photo_id', 'ticket_id', 'fee_claim_id',
    ];

    protected $attributes = ['status' => self::OPEN];

    protected function casts(): array
    {
        return ['decided_at' => 'immutable_datetime'];
    }

    public function isDamage(): bool
    {
        return $this->kind === self::DAMAGE;
    }

    public function check(): BelongsTo
    {
        return $this->belongsTo(PhotoCheck::class, 'photo_check_id');
    }

    public function shot(): BelongsTo
    {
        return $this->belongsTo(PhotoShot::class, 'photo_shot_id');
    }

    public function angle(): BelongsTo
    {
        return $this->belongsTo(PhotoAngle::class, 'photo_angle_id')->withTrashed();
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_id');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'ticket_id');
    }

    public function feeClaim(): BelongsTo
    {
        return $this->belongsTo(ReservationFeeClaim::class, 'fee_claim_id');
    }
}
