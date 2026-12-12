<?php

declare(strict_types=1);

namespace App\Domain\Agents\Models;

use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A named group of agents, kept per account: "the Lisbon flats".
 *
 * Only a shortcut for choosing several agents at once — on the Agents page
 * and when sharing something one agent learned. It grants nothing: whatever
 * is done to a group's agents is checked for each property as if it had been
 * picked by hand, and somebody limited to some properties sees only those
 * members.
 */
class AgentGroup extends BaseModel
{
    use BelongsToOrganization;

    public const MAX_NAME = 80;

    protected $fillable = ['organization_id', 'name', 'property_ids', 'created_by_id', 'updated_by_id'];

    protected function casts(): array
    {
        return ['property_ids' => 'array'];
    }

    /**
     * @return list<string>
     */
    public function members(): array
    {
        return array_values(array_unique(array_filter(
            (array) ($this->property_ids ?? []),
            static fn (mixed $id): bool => is_string($id) && $id !== '',
        )));
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }
}
