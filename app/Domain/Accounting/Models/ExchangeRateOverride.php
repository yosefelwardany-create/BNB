<?php

declare(strict_types=1);

namespace App\Domain\Accounting\Models;

use App\Domain\Users\Models\User;
use App\Support\Concerns\Auditable;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A rate staff typed for a pair, which wins over a fetched one until cleared.
 *
 * Per account and for display: it is what the calendar converts with, and it
 * is labelled "manual" wherever it is shown. It is deliberately not written
 * into `exchange_rates`, the platform-wide table the accounting reads by date:
 * a standing override has no date of its own, and putting one there would make
 * last month's figures move the moment somebody typed today's number — in
 * every account, not only this one. A dated manual rate for the books is still
 * recorded the way it always was (`POST exchange-rates`), and the daily fetch
 * never overwrites one of those either.
 *
 * One per pair in either direction: setting EUR→CAD clears CAD→EUR, so two
 * typed numbers can never disagree about the same pair.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $base_currency
 * @property string $quote_currency
 * @property string $rate
 * @property string|null $set_by_id
 * @property CarbonImmutable $updated_at
 */
class ExchangeRateOverride extends BaseModel
{
    use Auditable, BelongsToOrganization;

    protected $table = 'exchange_rate_overrides';

    protected $fillable = ['organization_id', 'base_currency', 'quote_currency', 'rate', 'set_by_id'];

    protected function casts(): array
    {
        return [
            // A string, as on ExchangeRate, so the precision survives.
            'rate' => 'decimal:10',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function setBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'set_by_id');
    }
}
