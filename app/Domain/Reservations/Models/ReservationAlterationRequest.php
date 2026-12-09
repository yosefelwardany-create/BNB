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
 * A guest's own request to change a confirmed Airbnb booking, as Channex
 * relays it (an `alteration_request` live-feed event).
 *
 * Answered only by a person, in Habitat (which calls Channex's
 * `live_feed/{id}/resolve`) or on Airbnb. Never accepted or declined
 * automatically.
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

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }
}
