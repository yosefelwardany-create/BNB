<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Models;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use App\Support\Concerns\Auditable;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The host's review of a guest, for one stay.
 *
 * Written in the guest's chat and posted to Airbnb through Channex only when
 * a person confirms it. It counts as posted once Channex accepted it, or once
 * a person said they posted it on Airbnb themselves; nothing else marks it.
 */
class GuestReview extends BaseModel
{
    use Auditable, BelongsToOrganization;

    public const DRAFT = 'draft';

    /** On its way to the channel. Nothing else may post meanwhile. */
    public const POSTING = 'posting';

    public const POSTED = 'posted';

    /** The channel refused it; `error` says why. It may be tried again. */
    public const FAILED = 'failed';

    public const VIA_CHANNEX = 'channex';

    public const VIA_HAND = 'by_hand';

    /** The scores Airbnb asks a host for, in the order it asks. */
    public const SCORE_CATEGORIES = ['cleanliness', 'communication', 'respect_house_rules'];

    protected $fillable = [
        'organization_id', 'property_id', 'reservation_id', 'conversation_id',
        'channel_account_id', 'channel_review_id',
        'scores', 'public_review', 'private_note', 'recommend', 'drafted_by_agent',
        'status', 'posted_via', 'error',
        'created_by_id', 'posted_by_id', 'posting_started_at', 'posted_at',
    ];

    protected function casts(): array
    {
        return [
            'scores' => 'array',
            'recommend' => 'boolean',
            'drafted_by_agent' => 'boolean',
            'posting_started_at' => 'immutable_datetime',
            'posted_at' => 'immutable_datetime',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function channelAccount(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class);
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by_id');
    }

    public function isPosted(): bool
    {
        return $this->status === self::POSTED;
    }
}
