<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Models;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request to change a booking: the guest's own Airbnb change request, as
 * Channex relays it (an `alteration_request` live-feed event, origin
 * `channex`), or one staff logged from a thread for any booking (origin
 * `staff`): an early check-in, a late check-out, more guests, new dates or a
 * price.
 *
 * Answered only by a person: in Habitat (which calls Channex's
 * `live_feed/{id}/resolve` for an Airbnb one, or changes a booking Habitat
 * owns), or on the channel. Never accepted or declined automatically.
 *
 * @property string $status
 * @property CarbonImmutable|null $requested_check_in
 * @property CarbonImmutable|null $requested_check_out
 * @property CarbonImmutable|null $current_check_in
 * @property CarbonImmutable|null $current_check_out
 */
class ReservationAlterationRequest extends BaseModel
{
    use BelongsToOrganization;

    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    /** Dealt with on the channel by a person; nothing was changed from here. */
    public const HANDLED = 'handled';

    public const ORIGIN_CHANNEX = 'channex';

    public const ORIGIN_STAFF = 'staff';

    public const KIND_DATE_CHANGE = 'date_change';

    public const KIND_EXTENSION = 'extension';

    public const KIND_SHORTER_STAY = 'shorter_stay';

    public const KIND_EARLY_CHECK_IN = 'early_check_in';

    public const KIND_LATE_CHECK_OUT = 'late_check_out';

    public const KIND_GUEST_COUNT = 'guest_count';

    public const KIND_PRICE = 'price';

    public const KINDS = [
        self::KIND_DATE_CHANGE => 'Date change',
        self::KIND_EXTENSION => 'Extension',
        self::KIND_SHORTER_STAY => 'Shorter stay',
        self::KIND_EARLY_CHECK_IN => 'Early check-in',
        self::KIND_LATE_CHECK_OUT => 'Late check-out',
        self::KIND_GUEST_COUNT => 'Guest count',
        self::KIND_PRICE => 'Price change',
    ];

    /** The channel's own figure. */
    public const PRICE_CHANNEL = 'channel';

    /** Typed by a person. */
    public const PRICE_STAFF = 'staff';

    /** Worked out here at the booked nightly rate. */
    public const PRICE_ESTIMATED = 'estimated';

    /** Nothing about the price changes. */
    public const PRICE_UNCHANGED = 'unchanged';

    /** Answered here. */
    public const RESOLVED_IN_HABITAT = 'habitat';

    /** Answered on Airbnb or in Channex, and read back from the live feed. */
    public const RESOLVED_ON_CHANNEL = 'channel';

    protected $fillable = [
        'organization_id',
        'channel_account_id',
        'reservation_id',
        'conversation_id',
        'live_feed_event_id',
        'external_alteration_id',
        'external_booking_id',
        'status',
        'currency',
        'current_check_in',
        'current_check_out',
        'current_guests',
        'current_total',
        'requested_check_in',
        'requested_check_out',
        'requested_guests',
        'requested_total',
        'requested_nightly_rate',
        'received_at',
        'is_history',
        'notified_at',
        'resolved_at',
        'resolved_by_id',
        'resolution_source',
        'last_error',
        'payload',
        'origin',
        'kind',
        'current_check_in_time',
        'current_check_out_time',
        'requested_check_in_time',
        'requested_check_out_time',
        'current_payout',
        'requested_payout',
        'price_source',
        'guest_note',
        'created_by_id',
        'applied_at',
        'channel_answer',
        'metadata',
    ];

    protected $attributes = [
        'origin' => self::ORIGIN_CHANNEX,
    ];

    protected function casts(): array
    {
        return [
            'current_check_in' => 'immutable_date',
            'current_check_out' => 'immutable_date',
            'requested_check_in' => 'immutable_date',
            'requested_check_out' => 'immutable_date',
            'current_guests' => 'integer',
            'current_total' => 'integer',
            'requested_guests' => 'integer',
            'requested_total' => 'integer',
            'requested_nightly_rate' => 'integer',
            'received_at' => 'immutable_datetime',
            'notified_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'is_history' => 'boolean',
            'payload' => 'array',
            'current_payout' => 'integer',
            'requested_payout' => 'integer',
            'applied_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function channelAccount(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class);
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function isStaffLogged(): bool
    {
        return $this->origin === self::ORIGIN_STAFF;
    }
}
