<?php

declare(strict_types=1);

namespace App\Domain\Agents\Models;

use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Whether a property's agent may learn from finished threads, and when.
 *
 * A row of its own, deliberately not a key in the agent brief. The brief lives
 * in `properties.settings` and is what the automatic-reply gates read; a
 * learning switch kept there would be one careless merge away from changing
 * what the agent sends. Nothing that decides whether a guest gets a reply ever
 * reads this table.
 *
 * No row means off, with the deployment's default slot. Nothing creates a row
 * except a person saving the setting.
 */
class AgentLearningSetting extends BaseModel
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id', 'property_id', 'enabled', 'days', 'hour',
        'enabled_by_id', 'enabled_at', 'disabled_by_id', 'disabled_at',
    ];

    protected $attributes = ['enabled' => false];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'days' => 'array',
            'hour' => 'integer',
            'enabled_at' => 'immutable_datetime',
            'disabled_at' => 'immutable_datetime',
        ];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function enabledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enabled_by_id');
    }

    public function disabledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disabled_by_id');
    }

    /**
     * The ISO weekdays it runs on (1 is Monday).
     *
     * @return list<int>
     */
    public function runDays(): array
    {
        return self::cleanDays($this->days ?? null);
    }

    public function runHour(): int
    {
        return self::cleanHour($this->hour ?? null);
    }

    /**
     * @return list<int>
     */
    public static function cleanDays(mixed $days): array
    {
        $days = is_array($days) ? $days : config('pms.agents.learning.days', [1, 4]);
        $days = array_values(array_unique(array_filter(
            array_map('intval', (array) $days),
            static fn (int $day): bool => $day >= 1 && $day <= 7,
        )));
        sort($days);

        return $days === [] ? [1, 4] : $days;
    }

    public static function cleanHour(mixed $hour): int
    {
        $hour = is_numeric($hour) ? (int) $hour : (int) config('pms.agents.learning.hour', 6);

        return max(0, min(23, $hour));
    }
}
