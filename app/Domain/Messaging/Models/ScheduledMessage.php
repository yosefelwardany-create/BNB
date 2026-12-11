<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Console\Commands\SendScheduledMessages;
use App\Domain\Messaging\Support\ScheduleTiming;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * A message staff wrote now, to be sent at a set time.
 *
 * Sent by the scheduler through the same path as a reply typed in the inbox
 * ({@see SendScheduledMessages}). Until then it can be
 * changed or cancelled; afterwards it stays as the record of what was queued.
 */
class ScheduledMessage extends BaseModel
{
    use BelongsToOrganization;

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'organization_id', 'conversation_id', 'created_by_id', 'body', 'send_at', 'status',
        'reservation_id', 'message_template_id', 'timing', 'edited_at', 'translation',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
    ];

    protected function casts(): array
    {
        return [
            'send_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'edited_at' => 'immutable_datetime',
            'timing' => 'array',
            'translation' => 'array',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /** The template that queued it, when a template did rather than a person. */
    public function template(): BelongsTo
    {
        return $this->belongsTo(MessageTemplate::class, 'message_template_id');
    }

    /** The rule its time was worked out from, while it still follows one. */
    public function timingRule(): ?ScheduleTiming
    {
        try {
            return is_array($this->timing) ? ScheduleTiming::fromArray($this->timing) : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /** Waiting, and its time has come. */
    public function scopeDue(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING)->where('send_at', '<=', now());
    }
}
