<?php

declare(strict_types=1);

namespace App\Domain\Agents\Models;

use App\Domain\Agents\Services\TeamKnowledge;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Something the agent would like to know, waiting for a person.
 *
 * A sibling of {@see AgentAction} rather than another capability on it. An
 * action is gated by the brief's allow-list and runs a channel write when
 * approved; this is gated by its own switch and writes one row of the
 * property's knowledge base. Folding it in would have meant a learning
 * capability in the brief — the thing the automatic-reply gates read — and a
 * knowledge-base write inside a dispatcher built for calendars and messages.
 *
 * Two texts are stored and never recomputed: `proposed_content`, which is
 * exactly what approval writes, and `current_content`, exactly what it
 * replaces. The diff a person reads is therefore the change that happens, and
 * an entry somebody edited since is a conflict rather than an overwrite.
 */
class AgentLearningProposal extends BaseModel
{
    use BelongsToOrganization;

    public const KIND_NEW_ENTRY = 'new_entry';

    public const KIND_CHANGE_ENTRY = 'change_entry';

    /** "Guests keep asking X; staff answered Y." */
    public const KIND_PATTERN_NOTE = 'pattern_note';

    public const STATUS_PROPOSED = 'proposed';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_EXPIRED = 'expired';

    /** Written, or rewritten from their instruction, by a person revising a turned-down one. */
    public const ORIGIN_PERSON = 'person';

    protected $fillable = [
        'organization_id', 'property_id', 'run_id', 'kind', 'topic', 'topic_key',
        'proposed_content', 'current_content', 'knowledge_entry_id', 'summary',
        'source_conversation_ids', 'confidence', 'origin', 'provider', 'fingerprint',
        'status', 'decided_by_id', 'decided_at', 'rejection_reason',
        'applied_entry_id', 'expires_at', 'revised_from_id',
    ];

    protected $attributes = ['status' => self::STATUS_PROPOSED];

    protected function casts(): array
    {
        return [
            'source_conversation_ids' => 'array',
            'confidence' => 'float',
            'decided_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }

    /** @return list<string> */
    public static function kinds(): array
    {
        return [self::KIND_NEW_ENTRY, self::KIND_CHANGE_ENTRY, self::KIND_PATTERN_NOTE];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AgentLearningRun::class, 'run_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_id');
    }

    public function knowledgeEntry(): BelongsTo
    {
        return $this->belongsTo(PropertyKnowledgeEntry::class, 'knowledge_entry_id');
    }

    /** The turned-down proposal this one revises, if it is a revision. */
    public function revisedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'revised_from_id');
    }

    /** The revision a person saved in place of this one, once they have. */
    public function revision(): HasOne
    {
        return $this->hasOne(self::class, 'revised_from_id');
    }

    /**
     * Whether a person may revise it now: turned down or left to expire, and
     * not revised already.
     */
    public function isRevisable(): bool
    {
        return in_array($this->status, [self::STATUS_REJECTED, self::STATUS_EXPIRED], true)
            || ($this->status === self::STATUS_PROPOSED && ! $this->isOpen());
    }

    /** Whether approval would replace text that is already there. */
    public function replacesText(): bool
    {
        return $this->current_content !== null;
    }

    /**
     * Still waiting, and still worth deciding.
     *
     * Not the same as `status === proposed`: one past its expiry is proposed
     * until the sweep runs, and must not be approvable in the meantime.
     */
    public function isOpen(): bool
    {
        return $this->status === self::STATUS_PROPOSED
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PROPOSED)
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function scopeLapsed(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PROPOSED)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now());
    }

    /**
     * The same idea, however it was worded on the day.
     *
     * The topic as the knowledge base matches it, and the text folded to lower
     * case with punctuation and runs of space removed. A rejected fingerprint is
     * never proposed again; a pending one is never proposed twice.
     */
    public static function fingerprint(string $topic, string $content): string
    {
        $text = mb_strtolower($content);
        $text = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);

        return hash('sha256', TeamKnowledge::topicKey($topic)."\n".trim($text));
    }
}
