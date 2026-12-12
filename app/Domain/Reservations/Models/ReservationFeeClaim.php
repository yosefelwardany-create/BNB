<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Models;

use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An extra fee or a damage claim on a booking: a paid late checkout, an extra
 * guest, a pet, something broken.
 *
 * A record, not a charge. Nothing here takes money from a guest: "paid" means
 * somebody recorded that it was paid (in cash, by a link, through Airbnb's
 * Resolution Center), and a damage claim on an Airbnb booking is filed on
 * Airbnb. Amounts are minor units of the claim's own currency, and are never
 * added to a figure in another currency.
 */
class ReservationFeeClaim extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'reservation_fee_claims';

    public const KIND_LATE_CHECKOUT = 'late_checkout';

    public const KIND_EXTRA_GUEST = 'extra_guest';

    public const KIND_PET = 'pet';

    public const KIND_DAMAGE = 'damage';

    public const KIND_OTHER = 'other';

    public const KINDS = [
        self::KIND_LATE_CHECKOUT => 'Late checkout',
        self::KIND_EXTRA_GUEST => 'Extra guest',
        self::KIND_PET => 'Pet fee',
        self::KIND_DAMAGE => 'Damage claim',
        self::KIND_OTHER => 'Other',
    ];

    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const WAIVED = 'waived';

    public const STATUSES = [
        self::PENDING => 'Pending',
        self::PAID => 'Paid',
        self::WAIVED => 'Waived',
    ];

    protected $fillable = [
        'organization_id', 'reservation_id', 'kind', 'description', 'amount', 'currency',
        'status', 'paid_at', 'waived_reason', 'notes',
        'created_by_id', 'status_changed_by_id', 'status_changed_at',
    ];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'paid_at' => 'immutable_datetime',
            'status_changed_at' => 'immutable_datetime',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(ReservationFeeClaimEvidence::class, 'fee_claim_id')->orderBy('created_at')->orderBy('id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function statusChangedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_changed_by_id');
    }

    public function money(): Money
    {
        return Money::of((int) $this->amount, (string) $this->currency);
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }
}
