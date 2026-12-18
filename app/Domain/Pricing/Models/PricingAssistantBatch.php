<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Models;

use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Suggestions a person accepted together, and undoes together.
 *
 * Never deleted: the history of what the bot changed, who accepted it and
 * who undid it is the point of keeping it. Each value it changed is a
 * {@see PricingAssistantBatchChange} carrying exactly what it replaced
 * (the `entries` relation).
 */
class PricingAssistantBatch extends BaseModel
{
    use BelongsToOrganization;

    public const STATUS_APPLIED = 'applied';

    public const STATUS_UNDONE = 'undone';

    protected $fillable = [
        'organization_id', 'run_id', 'created_by_id', 'status', 'summary',
        'suggestions', 'property_ids', 'changes_count', 'undone_at',
        'undone_by_id', 'undo_forced', 'undo_notes',
    ];

    protected $attributes = [
        'status' => self::STATUS_APPLIED,
        'changes_count' => 0,
        'undo_forced' => false,
    ];

    protected function casts(): array
    {
        return [
            'suggestions' => 'array',
            'property_ids' => 'array',
            'changes_count' => 'integer',
            'undone_at' => 'immutable_datetime',
            'undo_forced' => 'boolean',
            'undo_notes' => 'array',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(PricingAssistantRun::class, 'run_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function undoneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undone_by_id');
    }

    /**
     * The values it changed, in the order it wrote them. Not named
     * `changes`, which Eloquent uses for a model's own changed attributes.
     */
    public function entries(): HasMany
    {
        return $this->hasMany(PricingAssistantBatchChange::class, 'batch_id')->orderBy('position');
    }

    public function isApplied(): bool
    {
        return $this->status === self::STATUS_APPLIED;
    }

    public function hasSettingChanges(): bool
    {
        return $this->entries->contains(fn (PricingAssistantBatchChange $change): bool => $change->type === PricingAssistantBatchChange::TYPE_SETTING);
    }
}
