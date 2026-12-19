<?php

declare(strict_types=1);

namespace App\Domain\Operations\Models;

use App\Domain\Properties\Models\Property;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A property's agent being responsible for a card.
 *
 * The agent is identified by its property, as the Agents screen does: there
 * is one agent per property, and its settings live on the property.
 */
class TaskAgent extends BaseModel
{
    use BelongsToOrganization;

    protected $fillable = ['organization_id', 'task_id', 'property_id'];

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class)->withoutGlobalScope(Task::NOT_REMOVED);
    }

    /** The property whose agent this is. */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}
