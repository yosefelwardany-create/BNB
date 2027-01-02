<?php

declare(strict_types=1);

namespace App\Domain\Home\Models;

use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One property, or one record, of a change, with its own before, after and
 * result.
 *
 * @property string $home_action_id
 * @property string|null $property_id
 * @property string $property_name
 * @property string|null $agent_name
 * @property string|null $record_type
 * @property string|null $record_id
 * @property string|null $record_label
 * @property string $status
 * @property array{value: mixed, label: string|null}|null $before
 * @property array{value: mixed, label: string|null}|null $after
 * @property string|null $reason
 * @property array<string, mixed>|null $result
 * @property int $attempts
 * @property int $position
 */
class HomeActionTarget extends BaseModel
{
    use BelongsToOrganization;

    public const READY = 'ready';

    public const ALREADY = 'already';

    public const INELIGIBLE = 'ineligible';

    public const UNAVAILABLE = 'unavailable';

    public const PENDING = 'pending';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const UNCONFIRMED = 'unconfirmed';

    protected $fillable = [
        'organization_id', 'home_action_id', 'property_id', 'property_name', 'agent_name', 'record_type', 'record_id',
        'record_label', 'status', 'before', 'after', 'reason', 'result', 'attempts', 'position',
    ];

    protected $attributes = ['attempts' => 0];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'result' => 'array', 'attempts' => 'integer', 'position' => 'integer'];
    }

    public function action(): BelongsTo
    {
        return $this->belongsTo(HomeAction::class, 'home_action_id');
    }
}
