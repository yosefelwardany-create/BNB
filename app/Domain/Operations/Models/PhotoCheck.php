<?php

declare(strict_types=1);

namespace App\Domain\Operations\Models;

use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\Unit;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An apartment photographed from its fixed angles, for one clean.
 *
 *  - `checkout`: how the guest left it. Compared with the last photos that
 *    passed, to find damage. It never judges dirt and never blocks anything.
 *  - `cleaning`: how the clean left it. Compared with the standard; the clean
 *    closes only once every angle passes, or a manager approves it by hand.
 */
class PhotoCheck extends BaseModel
{
    use BelongsToOrganization;

    public const CLEANING = 'cleaning';

    public const CHECKOUT = 'checkout';

    public const KINDS = [self::CLEANING, self::CHECKOUT];

    public const IN_PROGRESS = 'in_progress';

    /** Something has to be cleaned or put right, then photographed again. */
    public const NEEDS_FIX = 'needs_fix';

    /** The AI could not judge a photo: a manager has to look. */
    public const NEEDS_REVIEW = 'needs_review';

    public const PASSED = 'passed';

    /** Passed by a manager, with a reason. */
    public const APPROVED = 'approved';

    /** A checkout check with every angle recorded. */
    public const RECORDED = 'recorded';

    public const OPEN = [self::IN_PROGRESS, self::NEEDS_FIX, self::NEEDS_REVIEW];

    public const CLEARS_A_CLEAN = [self::PASSED, self::APPROVED];

    protected $fillable = [
        'organization_id', 'photo_standard_id', 'property_id', 'unit_id', 'task_id', 'reservation_id',
        'kind', 'status', 'rounds', 'notes_sent_at', 'finished_at', 'started_by_id', 'approved_by_id', 'approval_reason',
    ];

    protected $attributes = ['status' => self::IN_PROGRESS, 'rounds' => 0];

    protected function casts(): array
    {
        return ['notes_sent_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime', 'rounds' => 'integer'];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function isCheckout(): bool
    {
        return $this->kind === self::CHECKOUT;
    }

    public function standard(): BelongsTo
    {
        return $this->belongsTo(PhotoStandard::class, 'photo_standard_id');
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id');
    }

    /** Photos taken, oldest first. One only asked for is not a photo yet. */
    public function shots(): HasMany
    {
        return $this->hasMany(PhotoShot::class)->where('status', '!=', PhotoShot::OPEN)->orderBy('id');
    }

    public function findings(): HasMany
    {
        return $this->hasMany(PhotoFinding::class)->orderBy('id');
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::NEEDS_FIX => 'Needs re-cleaning',
            self::NEEDS_REVIEW => 'Needs a manager',
            self::PASSED => 'Passed',
            self::APPROVED => 'Approved by a manager',
            self::RECORDED => 'Recorded',
            default => 'In progress',
        };
    }
}
