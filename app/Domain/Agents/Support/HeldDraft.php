<?php

declare(strict_types=1);

namespace App\Domain\Agents\Support;

use App\Domain\Agents\Services\HeldDrafts;
use App\Domain\Messaging\Models\Message;

/**
 * The reply the agent held for review, read off the note that keeps it.
 *
 * A held automatic reply is an internal note: the reason, and the draft under
 * it. Since drafts became sendable from the thread the note also carries them
 * in `metadata.held_draft` — the words, the reason and the guest message they
 * answer — and, once a person acts, what happened to it: who sent it as which
 * message, or who discarded it. A note written before that carries only its
 * body, so the draft is read from the words, which the job has always written
 * in one fixed shape.
 *
 * Read-only. {@see HeldDrafts} is what changes one.
 */
final class HeldDraft
{
    public const PREFIX = 'Automatic reply held for review: ';

    public const PENDING = 'pending';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const DISCARDED = 'discarded';

    /**
     * Put away because a reply went to the guest after it: the question it
     * answered has been answered. Kept on the note, with the reply that did it.
     */
    public const SUPERSEDED = 'superseded';

    /**
     * @param  array<string, mixed>  $stored  everything under `metadata.held_draft`, as written
     */
    private function __construct(
        public readonly Message $note,
        public readonly string $reply,
        public readonly string $reason,
        public readonly array $stored,
    ) {}

    /**
     * The draft on this note, or null when the note is not a held draft (or
     * the agent held nothing worth sending: an empty reply is not a draft).
     */
    public static function of(Message $note): ?self
    {
        if (! $note->is_internal_note) {
            return null;
        }

        $stored = $note->metadata['held_draft'] ?? null;
        $stored = is_array($stored) ? $stored : [];
        $parsed = self::parse((string) $note->body);

        if ($stored === [] && $parsed === null) {
            return null;
        }

        $reply = is_string($stored['reply'] ?? null) ? $stored['reply'] : ($parsed['reply'] ?? '');
        $reason = is_string($stored['reason'] ?? null) ? $stored['reason'] : ($parsed['reason'] ?? '');

        if (trim($reply) === '') {
            return null;
        }

        return new self($note, $reply, $reason, $stored);
    }

    /**
     * The reason and the reply, from a note's words.
     *
     * The shape the automatic reply job writes:
     * "Automatic reply held for review: {reason}\n\nDraft:\n{reply}".
     *
     * @return array{reason: string, reply: string}|null
     */
    public static function parse(string $body): ?array
    {
        $body = str_replace("\r\n", "\n", $body);

        if (preg_match('/\A'.preg_quote(self::PREFIX, '/').'(.*?)\n\nDraft:\n(.*)\z/s', $body, $match) !== 1) {
            return null;
        }

        return ['reason' => trim($match[1]), 'reply' => trim($match[2])];
    }

    public function state(): string
    {
        $state = $this->stored['state'] ?? null;

        return in_array($state, [self::SENDING, self::SENT, self::DISCARDED, self::SUPERSEDED], true) ? $state : self::PENDING;
    }

    /**
     * Put out of the way by a person: no longer drawn on the thread, though
     * the note and everything it recorded are kept.
     */
    public function dismissed(): bool
    {
        return is_string($this->stored['dismissed_at'] ?? null);
    }

    public function forMessageId(): ?string
    {
        return is_string($this->stored['for_message_id'] ?? null) ? $this->stored['for_message_id'] : null;
    }

    public function provider(): ?string
    {
        return is_string($this->stored['provider'] ?? null) ? $this->stored['provider'] : null;
    }

    /**
     * Whether the text sent differs from the draft. Line endings and the
     * space around it do not count as an edit; anything else does.
     */
    public function editedBy(string $sent): bool
    {
        $fold = static fn (string $text): string => trim(str_replace("\r\n", "\n", $text));

        return $fold($sent) !== $fold($this->reply);
    }

    /**
     * What a screen shows: the draft, and what has happened to it.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $state = $this->state();
        $stored = $this->stored;
        $failure = is_array($stored['last_failure'] ?? null) ? $stored['last_failure'] : null;

        return [
            'reply' => $this->reply,
            'reason' => $this->reason,
            'for_message_id' => $this->forMessageId(),
            // Written by the local provider, not a model: said on the draft,
            // the way a simulated delivery is said on a message.
            'is_simulated' => (bool) ($stored['is_simulated'] ?? false),
            'state' => $state,
            'sent_message_id' => $state === self::SENT ? ($stored['sent_message_id'] ?? null) : null,
            'edited' => $state === self::SENT ? (bool) ($stored['edited'] ?? false) : null,
            // Sent, but by a transport that only recorded it.
            'delivery_simulated' => $state === self::SENT ? (bool) ($stored['delivery_simulated'] ?? false) : null,
            'by' => match ($state) {
                self::SENT => $stored['sent_by_name'] ?? null,
                self::DISCARDED => $stored['discarded_by_name'] ?? null,
                default => null,
            },
            'at' => match ($state) {
                self::SENT => $stored['sent_at'] ?? null,
                self::DISCARDED => $stored['discarded_at'] ?? null,
                self::SUPERSEDED => $stored['superseded_at'] ?? null,
                default => null,
            },
            // Dismissed with its X: the thread leaves it out. Kept on the
            // record, so a refresh reads it as dismissed rather than new.
            // A draft a later reply put away is left out the same way.
            'dismissed' => $this->dismissed() || $state === self::SUPERSEDED,
            // The last send the channel refused, while the draft waits again.
            'last_failure' => $state === self::PENDING && $failure !== null ? [
                'reason' => $failure['reason'] ?? null,
                'at' => $failure['at'] ?? null,
            ] : null,
        ];
    }
}
