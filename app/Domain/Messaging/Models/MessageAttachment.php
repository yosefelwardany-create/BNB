<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A photo or file on a message.
 *
 * Either a guest's, brought in from the channel (`source` channel, read
 * through the connection's key and kept here once opened), or one a person
 * attached in the composer (`source` upload, kept here from the start).
 *
 * Guests send passports and payment screenshots, so nothing about a file is
 * ever reachable by a link of its own: the bytes are on the private
 * `attachments` disk under a random key, and only the inbox's authenticated
 * endpoint reads them, after checking who is asking.
 */
class MessageAttachment extends BaseModel
{
    use BelongsToOrganization;

    public const SOURCE_CHANNEL = 'channel';

    public const SOURCE_UPLOAD = 'upload';

    public const KIND_IMAGE = 'image';

    public const KIND_FILE = 'file';

    /** A channel's file whose type is not known until it is first opened. */
    public const KIND_UNKNOWN = 'unknown';

    protected $fillable = [
        'organization_id', 'conversation_id', 'message_id', 'uploaded_by_id',
        'source', 'kind', 'name', 'mime_type', 'size_bytes', 'position',
        'disk', 'path', 'thumbnail_path', 'fetched_at',
        'external_reference', 'external_id', 'external_message_id', 'failure_reason',
    ];

    /**
     * The channel's link is how the file is fetched, with the connection's
     * key; the storage key is where it is kept. Neither is for a browser.
     */
    protected $hidden = ['external_reference', 'disk', 'path', 'thumbnail_path'];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'position' => 'integer',
            'fetched_at' => 'immutable_datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_id');
    }

    /** Whether a copy is kept here, so it can be served without the channel. */
    public function isStored(): bool
    {
        return $this->disk !== null && $this->path !== null;
    }

    /** Uploaded and waiting in the composer: not on any message yet. */
    public function isPending(): bool
    {
        return $this->message_id === null;
    }
}
