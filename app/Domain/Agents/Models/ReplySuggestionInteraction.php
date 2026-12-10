<?php

declare(strict_types=1);

namespace App\Domain\Agents\Models;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a person sent after the agent offered its three replies, and how it went.
 *
 * Written only after the send has an outcome, never before: a row here is a
 * record of something that happened, not of something somebody meant to do.
 *
 * @property list<string> $options
 */
class ReplySuggestionInteraction extends BaseModel
{
    use BelongsToOrganization;

    /** The channel took it. */
    public const OUTCOME_SENT = 'sent';

    /** Recorded here, but no live transport carried it. */
    public const OUTCOME_SIMULATED = 'simulated';

    public const OUTCOME_FAILED = 'failed';

    protected $fillable = [
        'organization_id', 'property_id', 'conversation_id', 'reply_suggestion_id',
        'guest_message_id', 'sent_message_id', 'options', 'picked_index', 'final_text',
        'edited', 'edit_distance', 'outcome', 'outcome_reason', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'picked_index' => 'integer',
            'edited' => 'boolean',
            'edit_distance' => 'integer',
        ];
    }

    public function suggestion(): BelongsTo
    {
        return $this->belongsTo(ReplySuggestion::class, 'reply_suggestion_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function guestMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'guest_message_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
