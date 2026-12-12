<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the agent saw in one photo or file on a message.
 *
 * Written by a queued job, once per attachment: when a guest's or the team's
 * file arrives after go-live, or when a person asks for it to be read again.
 * The thread shows it beside the file ("What the agent saw"), and the agent
 * reads it in place of the file itself when the file is too old to send
 * whole with a request.
 *
 * `status`:
 *  - `pending`: asked for, not finished;
 *  - `read`: a model looked at it, and `summary` is what it saw;
 *  - `not_read`: nothing that can see was configured, and `error` says so;
 *  - `failed`: it could not be fetched or the model could not be reached.
 *
 * `ticket_draft` is a draft for a person: no task exists until somebody
 * creates one from it.
 *
 * @property list<string>|null $keywords
 * @property array<string, mixed>|null $ticket_draft
 */
class AttachmentReading extends BaseModel
{
    use BelongsToOrganization;

    public const STATUS_PENDING = 'pending';

    public const STATUS_READ = 'read';

    public const STATUS_NOT_READ = 'not_read';

    public const STATUS_FAILED = 'failed';

    public const ORIGIN_GUEST = 'guest';

    public const ORIGIN_STAFF = 'staff';

    protected $fillable = [
        'organization_id', 'message_attachment_id', 'conversation_id', 'message_id',
        'status', 'origin', 'summary', 'extracted_text', 'category', 'subject', 'keywords', 'confidence',
        'provider', 'is_live', 'knowledge_entry_id', 'knowledge_topic', 'ticket_draft', 'error',
        'attempts', 'started_at', 'read_at', 'triaged_at', 'requested_by_id',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'is_live' => false,
        'attempts' => 0,
    ];

    protected function casts(): array
    {
        return [
            'keywords' => 'array',
            'ticket_draft' => 'array',
            'confidence' => 'float',
            'is_live' => 'boolean',
            'attempts' => 'integer',
            'started_at' => 'immutable_datetime',
            'read_at' => 'immutable_datetime',
            'triaged_at' => 'immutable_datetime',
        ];
    }

    public function attachment(): BelongsTo
    {
        return $this->belongsTo(MessageAttachment::class, 'message_attachment_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function knowledgeEntry(): BelongsTo
    {
        return $this->belongsTo(PropertyKnowledgeEntry::class, 'knowledge_entry_id');
    }

    /** Read by something that looked. */
    public function isRead(): bool
    {
        return $this->status === self::STATUS_READ;
    }

    /**
     * What the agent is told about the file when it is not sent whole: what
     * was seen, and the words read off it.
     */
    public function asText(): ?string
    {
        if (! $this->isRead()) {
            return null;
        }

        $parts = array_filter([
            $this->summary,
            $this->extracted_text === null || trim($this->extracted_text) === '' ? null : 'Words in it: '.$this->extracted_text,
        ], static fn (?string $part): bool => $part !== null && trim($part) !== '');

        return $parts === [] ? null : implode(' ', $parts);
    }
}
