<?php

declare(strict_types=1);

namespace App\Domain\Operations\Models;

use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An issue, damage or something a guest left behind, reported by a cleaner
 * from a turnover, with the photos and videos that show it.
 *
 * Recorded and passed on, nothing more: turning it into a maintenance ticket
 * or a damage claim is a host's decision on their own screen.
 */
class TurnoverReport extends BaseModel
{
    use BelongsToOrganization;

    public const ISSUE = 'issue';

    public const DAMAGE = 'damage';

    public const LEFT_BEHIND = 'left_behind';

    public const KINDS = [self::ISSUE, self::DAMAGE, self::LEFT_BEHIND];

    public const SEVERITIES = ['minor', 'moderate', 'major', 'critical'];

    protected $fillable = [
        'organization_id', 'task_id', 'property_id', 'kind', 'severity',
        'summary', 'details', 'client_key', 'reported_by_id',
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function reportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(TaskPhoto::class, 'turnover_report_id')->orderBy('created_at');
    }

    /** An issue or damage flags the turnover; a forgotten scarf does not. */
    public function flagsTheTurnover(): bool
    {
        return in_array($this->kind, [self::ISSUE, self::DAMAGE], true);
    }

    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            self::DAMAGE => 'Damage',
            self::LEFT_BEHIND => 'Left behind',
            default => 'Issue',
        };
    }
}
