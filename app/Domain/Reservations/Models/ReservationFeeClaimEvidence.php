<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Models;

use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A photo or receipt behind a fee or a claim.
 *
 * Either uploaded here, and kept on the private `attachments` disk the way a
 * message's files are, or a photo already in the guest's thread, pointed at
 * by its row rather than copied: the thread's copy is read the same way the
 * thread reads it, so it is as durable there as it is here.
 */
class ReservationFeeClaimEvidence extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'reservation_fee_claim_evidence';

    public const SOURCE_UPLOAD = 'upload';

    public const SOURCE_THREAD = 'thread';

    public const KIND_IMAGE = 'image';

    public const KIND_FILE = 'file';

    protected $fillable = [
        'organization_id', 'fee_claim_id', 'source', 'message_attachment_id',
        'kind', 'name', 'mime_type', 'size_bytes', 'disk', 'path', 'thumbnail_path', 'added_by_id',
    ];

    protected $hidden = ['disk', 'path', 'thumbnail_path'];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }

    public function claim(): BelongsTo
    {
        return $this->belongsTo(ReservationFeeClaim::class, 'fee_claim_id');
    }

    public function messageAttachment(): BelongsTo
    {
        return $this->belongsTo(MessageAttachment::class);
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by_id');
    }

    public function isStored(): bool
    {
        return $this->disk !== null && $this->path !== null;
    }
}
