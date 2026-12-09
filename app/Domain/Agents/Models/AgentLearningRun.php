<?php

declare(strict_types=1);

namespace App\Domain\Agents\Models;

use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One review of a property's finished threads, or the record that it was
 * skipped.
 *
 * Written for every scheduled slot, learning on or off, so the Agents screen
 * can say "skipped, learning is off" rather than show nothing and leave
 * somebody wondering whether the job runs at all.
 */
class AgentLearningRun extends BaseModel
{
    use BelongsToOrganization;

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    /** Learning is off, so nothing was read. */
    public const STATUS_SKIPPED = 'skipped';

    /** The model was reachable in principle and failed; the threads stay unread for next time. */
    public const STATUS_FAILED = 'failed';

    public const TRIGGER_SCHEDULED = 'scheduled';

    public const TRIGGER_MANUAL = 'manual';

    /** A language model read the threads. */
    public const METHOD_MODEL = 'model';

    /** Simple pattern notes drawn from staff replies, without a model. */
    public const METHOD_HEURISTIC = 'heuristic';

    protected $fillable = [
        'organization_id', 'property_id', 'window_key', 'trigger', 'status',
        'period_from', 'period_to', 'threads_read', 'threads_with_staff',
        'threads_handed_off', 'proposals_made', 'method', 'provider', 'note',
        'skipped', 'errors', 'requested_by_id', 'started_at', 'finished_at',
    ];

    protected $attributes = [
        'status' => self::STATUS_RUNNING,
        'trigger' => self::TRIGGER_SCHEDULED,
        'threads_read' => 0,
        'threads_with_staff' => 0,
        'threads_handed_off' => 0,
        'proposals_made' => 0,
    ];

    protected function casts(): array
    {
        return [
            'period_from' => 'immutable_datetime',
            'period_to' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'threads_read' => 'integer',
            'threads_with_staff' => 'integer',
            'threads_handed_off' => 'integer',
            'proposals_made' => 'integer',
            'skipped' => 'array',
            'errors' => 'array',
        ];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_id');
    }

    public function proposals(): HasMany
    {
        return $this->hasMany(AgentLearningProposal::class, 'run_id');
    }
}
