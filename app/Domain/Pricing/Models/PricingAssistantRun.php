<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Models;

use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One run of the pricing bot's algorithm, stored exactly as it was shown.
 *
 * Accepting suggestions applies them from here and never from a fresh run,
 * so what a person ticked is what is written. A run is good for a day
 * ({@see self::LIFETIME_HOURS}); after that the prices it started from are
 * too likely to have moved, and the person is asked to look again.
 *
 * `suggestions` holds each suggestion as the API shows it, plus, per change,
 * the listing and the amounts in minor units that applying needs.
 */
class PricingAssistantRun extends BaseModel
{
    use BelongsToOrganization;

    public const LIFETIME_HOURS = 24;

    public const SOURCE_SUGGESTIONS = 'suggestions';

    public const SOURCE_CHAT = 'chat';

    protected $fillable = [
        'organization_id', 'user_id', 'property_ids', 'horizon_days', 'source',
        'suggestions', 'notes', 'generated_at', 'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'property_ids' => 'array',
            'horizon_days' => 'integer',
            'suggestions' => 'array',
            'notes' => 'array',
            'generated_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(?CarbonImmutable $now = null): bool
    {
        return $this->expires_at === null || $this->expires_at->lessThanOrEqualTo($now ?? CarbonImmutable::now());
    }

    /**
     * The stored suggestions with these ids, in the run's order.
     *
     * @param  list<string>|null  $ids  Null for all of them.
     * @return list<array<string, mixed>>
     */
    public function suggestionsWithIds(?array $ids = null): array
    {
        $all = array_values(array_filter((array) $this->suggestions, 'is_array'));

        if ($ids === null) {
            return $all;
        }

        return array_values(array_filter($all, fn (array $suggestion): bool => in_array($suggestion['id'] ?? null, $ids, true)));
    }
}
