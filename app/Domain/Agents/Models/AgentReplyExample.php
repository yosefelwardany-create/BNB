<?php

declare(strict_types=1);

namespace App\Domain\Agents\Models;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "A guest asked this; staff answered that", for the agent to learn from.
 *
 * Not a fact and not a knowledge-base entry. The agent reads the closest few
 * as examples of how staff answer, and staff can see and delete every one.
 *
 * @property list<string> $topics
 * @property list<string> $keywords
 */
class AgentReplyExample extends BaseModel
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id', 'property_id', 'conversation_id', 'interaction_id',
        'guest_text', 'staff_text', 'topics', 'keywords', 'created_by_id',
    ];

    protected function casts(): array
    {
        return [
            'topics' => 'array',
            'keywords' => 'array',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function interaction(): BelongsTo
    {
        return $this->belongsTo(ReplySuggestionInteraction::class, 'interaction_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }
}
