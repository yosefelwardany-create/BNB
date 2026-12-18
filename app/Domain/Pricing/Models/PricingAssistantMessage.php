<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Models;

use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message in a conversation with the pricing bot. A reply that carries
 * suggestions names the run they came from and which of its suggestions.
 */
class PricingAssistantMessage extends BaseModel
{
    use BelongsToOrganization;

    public const ROLE_USER = 'user';

    public const ROLE_ASSISTANT = 'assistant';

    protected $fillable = [
        'organization_id', 'thread_id', 'role', 'content', 'run_id',
        'suggestion_ids', 'provider', 'model',
    ];

    protected function casts(): array
    {
        return [
            'suggestion_ids' => 'array',
        ];
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(PricingAssistantThread::class, 'thread_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(PricingAssistantRun::class, 'run_id');
    }
}
