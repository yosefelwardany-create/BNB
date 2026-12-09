<?php

declare(strict_types=1);

namespace App\Domain\Agents\Models;

use App\Domain\Messaging\Models\Conversation;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How far a conversation has been read by the learning review.
 *
 * One row per conversation. `reviewed_through` is the thread's last message at
 * the time; a thread is read again only when somebody has written since, so
 * "since the last run" means what it says without re-reading the same weeks.
 */
class AgentLearningThread extends BaseModel
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id', 'property_id', 'conversation_id', 'run_id',
        'reviewed_through', 'had_staff_reply', 'had_handoff',
    ];

    protected function casts(): array
    {
        return [
            'reviewed_through' => 'immutable_datetime',
            'had_staff_reply' => 'boolean',
            'had_handoff' => 'boolean',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}
