<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Models;

use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of a booking as its channel sent it: the dates, guests, total
 * and nightly rate before and after, when, and who or what changed it.
 *
 * The importer updates a booking in place, so without this nothing would say
 * what a booking used to be. Written when Channex sends a modification (before
 * the booking is overwritten), and read back from Channex's booking revisions
 * when the booking's adjustment screen opens. Idempotent on the channel's
 * revision id.
 *
 * @property CarbonImmutable|null $changed_at
 * @property CarbonImmutable|null $old_check_in
 * @property CarbonImmutable|null $old_check_out
 * @property CarbonImmutable|null $new_check_in
 * @property CarbonImmutable|null $new_check_out
 */
class ReservationRevision extends BaseModel
{
    use BelongsToOrganization;

    public const BOOKED = 'booked';

    public const MODIFIED = 'modified';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'organization_id',
        'reservation_id',
        'source',
        'external_revision_id',
        'external_booking_id',
        'kind',
        'changed_at',
        'currency',
        'old_check_in',
        'old_check_out',
        'old_guests',
        'old_total',
        'old_nightly_rate',
        'new_check_in',
        'new_check_out',
        'new_guests',
        'new_total',
        'new_nightly_rate',
        'payout',
        'changed_by',
        'adjustment_id',
        'alteration_request_id',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'changed_at' => 'immutable_datetime',
            'old_check_in' => 'immutable_date',
            'old_check_out' => 'immutable_date',
            'new_check_in' => 'immutable_date',
            'new_check_out' => 'immutable_date',
            'old_guests' => 'integer',
            'new_guests' => 'integer',
            'old_total' => 'integer',
            'new_total' => 'integer',
            'old_nightly_rate' => 'integer',
            'new_nightly_rate' => 'integer',
            'payout' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(ReservationAdjustment::class);
    }

    public function alterationRequest(): BelongsTo
    {
        return $this->belongsTo(ReservationAlterationRequest::class);
    }
}
