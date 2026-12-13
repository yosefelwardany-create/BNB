<?php

declare(strict_types=1);

namespace App\Domain\Operations\Models;

use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A host's record of one cleaner in one account: phone, notes, pay rate.
 *
 * The login is the user and the membership; this is what the host knows
 * about the person. The pay rate is the host's business and is never part of
 * anything a cleaner reads.
 *
 * A cleaner invited by link has no user yet, so the profile waits under the
 * email the invitation went to (`invitation_email`) with the properties the
 * host chose for them (`pending_assignments`), and is claimed when they join.
 *
 * @property ?string $user_id
 * @property ?string $invitation_email
 * @property ?array<int, array{property_id: string, rank: string}> $pending_assignments
 */
class CleanerProfile extends BaseModel
{
    use BelongsToOrganization;

    public const PER_HOUR = 'per_hour';

    public const PER_TURNOVER = 'per_turnover';

    public const UNITS = [self::PER_HOUR, self::PER_TURNOVER];

    protected $fillable = [
        'organization_id', 'user_id', 'invitation_email',
        'phone', 'notes',
        'pay_rate_amount', 'pay_rate_currency', 'pay_rate_unit',
        'pending_assignments',
    ];

    protected function casts(): array
    {
        return [
            'pay_rate_amount' => 'integer',
            'pending_assignments' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function payRate(): ?Money
    {
        return $this->pay_rate_amount === null || $this->pay_rate_currency === null
            ? null
            : Money::of((int) $this->pay_rate_amount, $this->pay_rate_currency);
    }

    /**
     * The pay rate as the host's screen shows it, or null.
     *
     * @return array{amount: int, currency: string, formatted: string, unit: string}|null
     */
    public function describePayRate(): ?array
    {
        $money = $this->payRate();

        return $money === null ? null : $money->jsonSerialize() + ['unit' => (string) ($this->pay_rate_unit ?? self::PER_TURNOVER)];
    }
}
