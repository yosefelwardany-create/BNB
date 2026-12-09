<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Models;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change to a booking that staff worked out here: new dates, guests or a
 * price, with the nightly rate it implies.
 *
 * Channex documents no way for a host to start a change on Airbnb, so this is
 * never sent to Airbnb by Habitat. Staff place the change request on Airbnb
 * themselves (Airbnb then sends it to the guest), and may post a courtesy
 * message in the guest's thread, only after confirming it. This row is the
 * record of what was proposed and what came of it.
 *
 * @property string $status
 * @property CarbonImmutable $before_check_in
 * @property CarbonImmutable $before_check_out
 * @property CarbonImmutable $proposed_check_in
 * @property CarbonImmutable $proposed_check_out
 */
class ReservationAdjustment extends BaseModel
{
    use BelongsToOrganization;

    public const DRAFT = 'draft';

    public const PROPOSED = 'proposed';

    public const GUEST_NOTIFIED = 'guest_notified';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    /** Still waiting on something: it can be sent, changed or closed. */
    public const OPEN = [self::DRAFT, self::PROPOSED, self::GUEST_NOTIFIED];

    public const LABELS = [
        self::DRAFT => 'Draft',
        self::PROPOSED => 'Proposed',
        self::GUEST_NOTIFIED => 'Guest told',
        self::ACCEPTED => 'Accepted',
        self::DECLINED => 'Declined',
        self::CANCELLED => 'Cancelled',
    ];

    public const BASIS_KEPT_RATE = 'kept_rate';

    public const BASIS_TOTAL = 'total';

    public const BASIS_NIGHTLY_RATE = 'nightly_rate';

    protected $fillable = [
        'organization_id',
        'reservation_id',
        'status',
        'currency',
        'before_check_in',
        'before_check_out',
        'before_guests',
        'before_total',
        'before_nightly_rate',
        'proposed_check_in',
        'proposed_check_out',
        'proposed_guests',
        'proposed_total',
        'proposed_nightly_rate',
        'extras',
        'price_basis',
        'note',
        'created_by_id',
        'conversation_id',
        'message_id',
        'notified_at',
        'notified_by_id',
        'last_error',
        'resolved_at',
        'resolved_by_id',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'before_check_in' => 'immutable_date',
            'before_check_out' => 'immutable_date',
            'proposed_check_in' => 'immutable_date',
            'proposed_check_out' => 'immutable_date',
            'before_guests' => 'integer',
            'proposed_guests' => 'integer',
            'before_total' => 'integer',
            'before_nightly_rate' => 'integer',
            'proposed_total' => 'integer',
            'proposed_nightly_rate' => 'integer',
            'extras' => 'integer',
            'notified_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function notifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'notified_by_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function proposedNights(): int
    {
        return (int) $this->proposed_check_in->diffInDays($this->proposed_check_out);
    }

    public function beforeNights(): int
    {
        return (int) $this->before_check_in->diffInDays($this->before_check_out);
    }
}
