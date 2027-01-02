<?php

declare(strict_types=1);

namespace App\Domain\Home\Models;

use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of the day: what the person said, or what Habitat or an agent
 * answered, with the evidence it showed.
 *
 * @property string $home_day_id
 * @property string $user_id
 * @property string $role
 * @property string $mode
 * @property string|null $property_id
 * @property list<string> $property_ids
 * @property array<string, mixed> $names
 * @property string|null $body
 * @property list<array<string, mixed>> $blocks
 * @property list<string> $requires
 * @property string $status
 * @property string|null $simulated
 * @property string|null $client_key
 * @property string|null $reply_to_id
 * @property string|null $carried_from_id
 * @property string|null $action_id
 * @property array<string, mixed>|null $origin
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable $created_at
 */
class HomeEntry extends BaseModel
{
    use BelongsToOrganization;

    public const OPERATOR = 'operator';

    public const HABITAT = 'habitat';

    public const AGENT = 'agent';

    public const PENDING = 'pending';

    public const DONE = 'done';

    public const FAILED = 'failed';

    protected $fillable = [
        'organization_id', 'home_day_id', 'user_id', 'role', 'mode', 'property_id', 'property_ids', 'names',
        'body', 'blocks', 'requires', 'status', 'simulated', 'client_key', 'reply_to_id', 'carried_from_id',
        'action_id', 'origin', 'expires_at',
    ];

    protected $attributes = ['blocks' => '[]', 'requires' => '[]', 'names' => '{}', 'property_ids' => '[]', 'status' => self::DONE];

    protected function casts(): array
    {
        return [
            'property_ids' => 'array',
            'names' => 'array',
            'blocks' => 'array',
            'requires' => 'array',
            'origin' => 'array',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function day(): BelongsTo
    {
        return $this->belongsTo(HomeDay::class, 'home_day_id');
    }

    public function action(): BelongsTo
    {
        return $this->belongsTo(HomeAction::class, 'action_id');
    }

    public function carriedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'carried_from_id');
    }
}
