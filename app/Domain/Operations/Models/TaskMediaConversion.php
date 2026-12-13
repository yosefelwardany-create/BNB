<?php

declare(strict_types=1);

namespace App\Domain\Operations\Models;

use App\Domain\Reservations\Models\ReservationFeeClaim;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a piece of a cleaner's media became: a maintenance ticket, or a damage
 * claim on the booking.
 *
 * One of each per piece of media (a unique index), so a second click finds
 * what the first one made. A ticket or claim deleted since frees the media
 * for a new one.
 */
class TaskMediaConversion extends BaseModel
{
    use BelongsToOrganization;

    public const MAINTENANCE_TICKET = 'maintenance_ticket';

    public const DAMAGE_CLAIM = 'damage_claim';

    protected $fillable = [
        'organization_id', 'task_photo_id', 'kind', 'task_id', 'fee_claim_id', 'created_by_id',
    ];

    public function photo(): BelongsTo
    {
        return $this->belongsTo(TaskPhoto::class, 'task_photo_id');
    }

    /** The maintenance ticket, for that kind. */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** The damage claim, for that kind. */
    public function feeClaim(): BelongsTo
    {
        return $this->belongsTo(ReservationFeeClaim::class, 'fee_claim_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }
}
