<?php

declare(strict_types=1);

namespace App\Domain\Operations\Models;

use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;

/**
 * One line of a person's chat with an agent about one card.
 *
 * Private to the person who asked: read back only for them, about that card,
 * with that agent. Nothing here is ever sent to a guest or anyone else.
 */
class TaskBotMessage extends BaseModel
{
    use BelongsToOrganization;

    public const USER = 'user';

    public const ASSISTANT = 'assistant';

    /** The answer was written by the property's AI provider from the card's facts. */
    public const FROM_AI = 'ai';

    /** The answer was composed from the card's facts directly, with no AI. */
    public const FROM_CARD = 'card';

    protected $fillable = [
        'organization_id', 'task_id', 'user_id', 'property_id', 'role', 'content', 'answered_from',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
