<?php

declare(strict_types=1);

namespace App\Domain\Agents\Models;

use App\Domain\Agents\Services\TeamKnowledge;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One fact in a property's own knowledge base, under its topic.
 *
 * See {@see TeamKnowledge}.
 */
class PropertyKnowledgeEntry extends BaseModel
{
    use BelongsToOrganization;

    public const SOURCE_AGENT = 'agent';

    public const SOURCE_MANUAL = 'manual';

    protected $fillable = [
        'organization_id', 'property_id', 'topic', 'topic_key', 'content',
        'guest_safe', 'source', 'created_by_id', 'updated_by_id',
        'shared_from_property_id', 'shared_from_entry_id', 'shared_by_id', 'shared_at',
    ];

    /**
     * Whether the guest agent may use this.
     *
     * False by default, like a property document. The same table holds what a
     * manager told the assistant in chat — who to ring about the boiler, the
     * cleaner's mobile — and the guest agent reads only what somebody decided a
     * guest may be told.
     */
    protected $attributes = ['guest_safe' => false];

    protected function casts(): array
    {
        return ['guest_safe' => 'boolean', 'shared_at' => 'immutable_datetime'];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_id');
    }

    /** The property a person shared this from, when it came from another agent. */
    public function sharedFromProperty(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'shared_from_property_id');
    }

    public function sharedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shared_by_id');
    }
}
