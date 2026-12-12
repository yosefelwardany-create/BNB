<?php

declare(strict_types=1);

namespace App\Domain\Integrations\DataObjects;

/**
 * Everything a model is given about a conversation.
 *
 * Assembled explicitly rather than by handing over whole records, so that what
 * leaves the platform is auditable and contains no payment details or
 * unrelated guest history.
 *
 * @phpstan-type Turn array{role: string, body: string, sent_at?: string}
 */
final class AIMessageContext
{
    /**
     * @param  list<array{role: string, body: string, sent_at?: string}>  $messages
     * @param  array<string, mixed>  $reservation
     * @param  array<string, mixed>  $property
     * @param  list<AIAttachment>  $attachments
     */
    public function __construct(
        public readonly array $messages,
        public readonly array $reservation = [],
        public readonly array $property = [],
        public readonly ?string $guestName = null,
        public readonly ?string $guestLanguage = null,
        public readonly ?string $organizationVoice = null,
        // Filing a thread, the inbox marks the words that filed it, so the
        // model is asked to copy them out. Off everywhere else: the agent's
        // own classification, which gates what it sends, is asked exactly
        // what it always was.
        public readonly bool $quoteEvidence = false,
        // Photos and files the guest or the team sent, or that are on the
        // booking or the unit. Empty unless a caller gathered them, so
        // every request built without them is exactly what it was.
        public readonly array $attachments = [],
    ) {}

    /**
     * A copy carrying these photos and files.
     *
     * @param  list<AIAttachment>  $attachments
     */
    public function withAttachments(array $attachments): self
    {
        return new self(
            messages: $this->messages,
            reservation: $this->reservation,
            property: $this->property,
            guestName: $this->guestName,
            guestLanguage: $this->guestLanguage,
            organizationVoice: $this->organizationVoice,
            quoteEvidence: $this->quoteEvidence,
            attachments: array_values($attachments),
        );
    }

    public function lastGuestMessage(): ?string
    {
        foreach (array_reverse($this->messages) as $message) {
            if (($message['role'] ?? '') === 'guest') {
                return $message['body'];
            }
        }

        return null;
    }
}
