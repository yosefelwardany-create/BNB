<?php

declare(strict_types=1);

namespace App\Domain\Home\Models;

use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One change asked for on Home, from its preview to its result.
 *
 * Nothing runs while it is `awaiting`. Confirming claims it once, so pressing
 * Confirm twice, or in two tabs, runs it one time.
 *
 * @property string $home_day_id
 * @property string $user_id
 * @property string $tool
 * @property array<string, mixed> $arguments
 * @property string $title
 * @property string $effect
 * @property string $consequence
 * @property array<string, mixed> $options
 * @property string $status
 * @property string|null $reason
 * @property string|null $parent_id
 * @property bool $is_undo
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $finished_at
 * @property Collection<int, HomeActionTarget> $targets
 */
class HomeAction extends BaseModel
{
    use BelongsToOrganization;

    public const AWAITING = 'awaiting';

    public const RUNNING = 'running';

    public const SUCCEEDED = 'succeeded';

    public const PARTIAL = 'partial';

    public const FAILED = 'failed';

    /** It went out, and whether it arrived is not known. */
    public const UNCONFIRMED = 'unconfirmed';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    public const SETTING = 'setting';

    public const RECORD = 'record';

    /** The only kind that reaches a guest. */
    public const GUEST_MESSAGE = 'guest_message';

    public const CHANNEL = 'channel';

    protected $fillable = [
        'organization_id', 'home_day_id', 'user_id', 'tool', 'arguments', 'title', 'effect', 'consequence',
        'options', 'status', 'reason', 'parent_id', 'is_undo', 'expires_at', 'confirmed_at', 'finished_at',
    ];

    protected $attributes = ['status' => self::AWAITING, 'is_undo' => false];

    protected function casts(): array
    {
        return [
            'arguments' => 'array',
            'options' => 'array',
            'is_undo' => 'boolean',
            'expires_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    public function targets(): HasMany
    {
        return $this->hasMany(HomeActionTarget::class)->orderBy('position')->orderBy('id');
    }

    public function day(): BelongsTo
    {
        return $this->belongsTo(HomeDay::class, 'home_day_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
