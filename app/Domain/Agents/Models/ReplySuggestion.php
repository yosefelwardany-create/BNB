<?php

declare(strict_types=1);

namespace App\Domain\Agents\Models;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Properties\Models\Property;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Three replies the agent offered for one guest message it did not answer.
 *
 * One row per guest message. Nothing on it is ever sent by itself: a person
 * picks one, edits it if they like, and sends it through the inbox like any
 * other reply.
 *
 * @property list<string>|null $options
 */
class ReplySuggestion extends BaseModel
{
    use BelongsToOrganization;

    /** Asked for, not yet answered. */
    public const STATUS_PENDING = 'pending';

    public const STATUS_READY = 'ready';

    /** The agent could not offer three; `error` says why. */
    public const STATUS_FAILED = 'failed';

    /** A person sent a reply after seeing them. */
    public const STATUS_USED = 'used';

    public const STATUS_DISMISSED = 'dismissed';

    public const TRIGGER_HELD = 'held';

    public const TRIGGER_FAILED = 'failed';

    public const TRIGGER_HANDED_OFF = 'handed_off';

    /** What the agent saw in a photo the guest sent: a how-to, or damage handed to the team. */
    public const TRIGGER_PHOTO = 'photo';

    /** How many replies are offered. */
    public const COUNT = 3;

    protected $fillable = [
        'organization_id', 'property_id', 'conversation_id', 'guest_message_id',
        'status', 'trigger', 'options', 'provider', 'is_simulated', 'error',
        'attempts', 'started_at', 'generated_at', 'used_at', 'dismissed_by_id', 'dismissed_at',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'is_simulated' => false,
        'attempts' => 0,
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'is_simulated' => 'boolean',
            'attempts' => 'integer',
            'started_at' => 'immutable_datetime',
            'generated_at' => 'immutable_datetime',
            'used_at' => 'immutable_datetime',
            'dismissed_at' => 'immutable_datetime',
        ];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function guestMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'guest_message_id');
    }

    /** @return list<string> */
    public function texts(): array
    {
        return array_values(array_filter($this->options ?? [], 'is_string'));
    }
}
