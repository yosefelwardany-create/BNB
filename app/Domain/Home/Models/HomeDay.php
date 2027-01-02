<?php

declare(strict_types=1);

namespace App\Domain\Home\Models;

use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One day of one person's private conversation on Home.
 *
 * @property string $organization_id
 * @property string $user_id
 * @property CarbonImmutable $day
 * @property string $timezone
 * @property array<string, mixed>|null $focus
 * @property CarbonImmutable|null $last_seen_at
 * @property array<string, mixed>|null $seen
 */
class HomeDay extends BaseModel
{
    use BelongsToOrganization;

    protected $fillable = ['organization_id', 'user_id', 'day', 'timezone', 'focus', 'last_seen_at', 'seen'];

    protected function casts(): array
    {
        return [
            'day' => 'immutable_date',
            'focus' => 'array',
            'last_seen_at' => 'immutable_datetime',
            'seen' => 'array',
        ];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(HomeEntry::class)->orderBy('seq');
    }

    public function date(): string
    {
        return $this->day->toDateString();
    }
}
