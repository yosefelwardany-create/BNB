<?php

declare(strict_types=1);

namespace App\Domain\Accounting\Models;

use App\Domain\Accounting\Enums\RateSource;
use App\Support\Concerns\Auditable;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Carbon\CarbonImmutable;

/**
 * One account's rate source, and how its last fetch went.
 *
 * A row of its own rather than a key in the organization's `settings` JSON:
 * the fetch writes its outcome here every day, and a read-modify-write of the
 * shared JSON from a scheduled job would sooner or later overwrite a setting
 * somebody saved in the same second.
 *
 * @property string $id
 * @property string $organization_id
 * @property RateSource $rate_source
 * @property CarbonImmutable|null $last_attempted_at
 * @property CarbonImmutable|null $last_fetched_at
 * @property string|null $last_error
 * @property CarbonImmutable|null $last_error_at
 */
class CurrencySettings extends BaseModel
{
    use Auditable, BelongsToOrganization;

    protected $table = 'currency_settings';

    protected $fillable = [
        'organization_id', 'rate_source',
        'last_attempted_at', 'last_fetched_at', 'last_error', 'last_error_at',
    ];

    /** The fetch's own bookkeeping is not anybody's decision. */
    protected array $unaudited = ['last_attempted_at', 'last_fetched_at', 'last_error', 'last_error_at'];

    protected $attributes = [
        'rate_source' => 'bank_of_canada',
    ];

    protected function casts(): array
    {
        return [
            'rate_source' => RateSource::class,
            'last_attempted_at' => 'immutable_datetime',
            'last_fetched_at' => 'immutable_datetime',
            'last_error_at' => 'immutable_datetime',
        ];
    }
}
