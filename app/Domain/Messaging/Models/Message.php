<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Domain\Agents\Services\SupersededDrafts;
use App\Domain\Messaging\Support\AttachmentLines;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * One message in a thread.
 *
 * `is_ai_generated` and `approved_by_id` exist so a manager can always tell
 * what a person wrote and what a model drafted — and, where a draft was sent,
 * who approved it. Nothing generated is sent without that being recorded.
 */
class Message extends BaseModel
{
    use BelongsToOrganization, HasFactory;

    public const INBOUND = 'inbound';

    public const OUTBOUND = 'outbound';

    public const INTERNAL = 'internal';

    protected $fillable = [
        'organization_id', 'conversation_id', 'direction', 'transport', 'channel',
        'body', 'body_html', 'subject',
        'author_type', 'user_id', 'author_name', 'is_internal_note',
        'status', 'sent_at', 'delivered_at', 'read_at', 'failed_at', 'failure_reason',
        'external_message_id', 'template_id', 'automation_rule_id',
        'is_ai_generated', 'ai_provider', 'approved_by_id',
        'language', 'attachments', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'is_internal_note' => 'boolean',
            'is_ai_generated' => 'boolean',
            'sent_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'read_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'attachments' => 'array',
            'metadata' => 'array',
        ];
    }

    protected $attributes = [
        'status' => 'sent',
        'is_internal_note' => false,
        'is_ai_generated' => false,
    ];

    protected static function booted(): void
    {
        // A reply that went to the guest puts away the drafts written before
        // it in the same conversation. Here, where every message is written,
        // so that no way of sending can miss it; notes never count.
        static::created(fn (self $message) => app(SupersededDrafts::class)->recorded($message, created: true));
        static::updated(fn (self $message) => app(SupersededDrafts::class)->recorded($message, created: false));
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(MessageTemplate::class, 'template_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id');
    }

    /**
     * The photos and files on this message, in the order they were sent.
     *
     * Not the `attachments` column, which is an older free-form list nothing
     * writes any more and nothing displays.
     */
    public function files(): HasMany
    {
        return $this->hasMany(MessageAttachment::class)->orderBy('position')->orderBy('id');
    }

    public function scopeDeliverable(Builder $query): Builder
    {
        return $query->where('is_internal_note', false)
            ->where('direction', self::OUTBOUND);
    }

    public function scopeFromGuest(Builder $query): Builder
    {
        return $query->where('direction', self::INBOUND);
    }

    public function isFromGuest(): bool
    {
        return $this->direction === self::INBOUND;
    }

    public function hasFailed(): bool
    {
        return in_array($this->status, ['failed', 'bounced'], true);
    }

    /**
     * The message as a line in a list: its words, and "Photo" or "File:
     * name.pdf" for what came with them — never a channel's link.
     *
     * Reads the files only when they are already loaded (an import, a send),
     * else the `Attachment:` lines a channel message carries.
     */
    public function preview(int $length = 160): string
    {
        $files = $this->relationLoaded('files') ? $this->files : null;

        return Str::limit(AttachmentLines::preview(strip_tags($this->body), $this->channel, $files, $this->is_internal_note), $length);
    }
}
