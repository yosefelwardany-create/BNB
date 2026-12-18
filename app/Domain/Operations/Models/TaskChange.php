<?php

declare(strict_types=1);

namespace App\Domain\Operations\Models;

use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change to a card on the Operations board, and why it was made.
 *
 * Written for every change a bot makes and every change a person makes
 * through the board, never edited afterwards except to say it was undone.
 * `before` and `after` hold only the fields the change touched, in the form
 * they are compared in (dates as ISO 8601 strings, labels as sorted lists),
 * which is what lets an undo tell whether anything has touched them since.
 *
 * @property string $action
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 */
class TaskChange extends BaseModel
{
    use BelongsToOrganization;

    public const CREATED = 'created';

    public const REMOVED = 'removed';

    public const RESTORED = 'restored';

    public const MOVED = 'moved';

    public const LABELS_CHANGED = 'labels_changed';

    public const DEADLINE_SET = 'deadline_set';

    public const DEADLINE_CHANGED = 'deadline_changed';

    public const DEADLINE_CLEARED = 'deadline_cleared';

    public const UPDATED = 'updated';

    public const UNDONE = 'undone';

    public const ACTOR_AGENT = 'agent';

    public const ACTOR_USER = 'user';

    public const ACTOR_SYSTEM = 'system';

    protected $fillable = [
        'organization_id', 'task_id',
        'actor_type', 'actor_id', 'actor_name',
        'action', 'rule', 'summary', 'reason', 'before', 'after', 'meta',
        'source_type', 'source_id', 'source_label', 'source_url',
        'undoes_change_id', 'undone_at', 'undone_by_id',
    ];

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'meta' => 'array',
            'undone_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The card, even when it has been taken off the board.
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class)->withoutGlobalScope(Task::NOT_REMOVED);
    }

    public function undoneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undone_by_id');
    }

    /**
     * The fields this change touched.
     *
     * @return list<string>
     */
    public function touched(): array
    {
        return array_values(array_unique([
            ...array_keys($this->before ?? []),
            ...array_keys($this->after ?? []),
        ]));
    }

    public function isUndone(): bool
    {
        return $this->undone_at !== null;
    }
}
