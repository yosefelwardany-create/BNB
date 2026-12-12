<?php

declare(strict_types=1);

namespace App\Domain\Integrations\DataObjects;

use App\Domain\Messaging\Support\AttachmentTypes;

/**
 * One photo or file handed to a model with a conversation.
 *
 * Either its bytes, which a provider that can see sends as an image or a
 * document (encoded only when the request is built), or what is already known
 * about it as text: the words extracted from it, or what an earlier reading
 * saw. Neither, and it is named only, with `note` saying why.
 *
 * `turn` is the index into {@see AIMessageContext::$messages} of the message
 * it came with, so a guest's photo is shown with the words they sent it with.
 * A file the team shared, or one on the booking or the unit, has none, or has
 * one that is a host turn: the API carries pictures only in the user's turns,
 * so those go into a context block of their own.
 */
final class AIAttachment
{
    public const ORIGIN_GUEST = 'guest';

    public const ORIGIN_STAFF = 'staff';

    public const ORIGIN_RESERVATION = 'reservation';

    public const ORIGIN_UNIT = 'unit';

    public function __construct(
        public readonly string $id,
        public readonly string $origin,
        public readonly string $filename,
        public readonly ?string $mediaType = null,
        public readonly ?string $bytes = null,
        public readonly ?string $text = null,
        public readonly ?int $turn = null,
        public readonly ?string $note = null,
    ) {}

    /** The same file, with the message it came with. */
    public function atTurn(?int $turn): self
    {
        return new self($this->id, $this->origin, $this->filename, $this->mediaType, $this->bytes, $this->text, $turn, $this->note);
    }

    public function hasBytes(): bool
    {
        return $this->bytes !== null && $this->bytes !== '';
    }

    public function extension(): ?string
    {
        return AttachmentTypes::extensionOf($this->filename);
    }

    public function isImage(): bool
    {
        return in_array(mb_strtolower((string) $this->mediaType), AttachmentTypes::IMAGE_MIMES, true);
    }

    public function isPdf(): bool
    {
        return mb_strtolower((string) $this->mediaType) === 'application/pdf';
    }

    /** Who it came from, as a sentence would say it. */
    public function from(): string
    {
        return match ($this->origin) {
            self::ORIGIN_GUEST => 'the guest',
            self::ORIGIN_STAFF => 'our team',
            self::ORIGIN_RESERVATION => 'the booking',
            self::ORIGIN_UNIT => 'the unit',
            default => 'somebody',
        };
    }

    /** A photo or a file, as a sentence would say it. */
    public function noun(): string
    {
        return $this->isImage() || str_starts_with(mb_strtolower((string) $this->mediaType), 'image/') ? 'photo' : 'file';
    }
}
