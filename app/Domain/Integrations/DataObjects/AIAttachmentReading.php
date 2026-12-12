<?php

declare(strict_types=1);

namespace App\Domain\Integrations\DataObjects;

/**
 * What a model saw in one photo or file, and what it thinks the guest needs.
 *
 * `read` is whether anything actually looked at the content. A provider that
 * cannot see answers with `read` false and says why in `note`; it never fills
 * `summary` with a description of a picture nobody looked at.
 *
 * The triage is a judgement, not an action: `category` decides only what the
 * agent is shown next (a how-to for a usage question) and what a person is
 * offered (a hand-off and a prepared ticket for damage). `confidence` below
 * the line keeps it to context.
 */
final class AIAttachmentReading
{
    public const USAGE_QUESTION = 'usage_question';

    public const DAMAGE = 'damage';

    public const MISSING_ITEM = 'missing_item';

    public const CLEANLINESS = 'cleanliness';

    public const DOCUMENT = 'document';

    public const OTHER = 'other';

    /** @var list<string> */
    public const CATEGORIES = [
        self::USAGE_QUESTION, self::DAMAGE, self::MISSING_ITEM, self::CLEANLINESS, self::DOCUMENT, self::OTHER,
    ];

    /**
     * @param  list<string>  $keywords
     */
    public function __construct(
        public readonly bool $read,
        public readonly ?string $summary = null,
        public readonly string $category = self::OTHER,
        public readonly ?string $subject = null,
        public readonly array $keywords = [],
        public readonly ?string $extractedText = null,
        public readonly float $confidence = 0.0,
        public readonly string $provider = '',
        public readonly ?string $note = null,
    ) {}

    /** A provider that cannot see, saying so. */
    public static function notRead(string $provider, string $why): self
    {
        return new self(read: false, provider: $provider, note: $why);
    }

    /** One of the categories the rest of the platform acts on; anything else is `other`. */
    public static function category(mixed $value): string
    {
        return is_string($value) && in_array($value, self::CATEGORIES, true) ? $value : self::OTHER;
    }
}
