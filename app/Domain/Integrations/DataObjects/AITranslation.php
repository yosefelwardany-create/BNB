<?php

declare(strict_types=1);

namespace App\Domain\Integrations\DataObjects;

/**
 * A guest's message, its language named, and — where that is not the
 * language asked for — what it says in that language.
 *
 * One answer for both questions, because asking "what language is this?" and
 * then "translate it" is two requests for what a model does in one, and the
 * first answer alone already decides whether the second is needed.
 */
final class AITranslation
{
    public function __construct(
        /** ISO 639-1 code of the language the text is written in, lower case; null if it could not be told. */
        public readonly ?string $sourceLanguage,
        /** True when the text is already in the target language, so there is nothing to show instead of it. */
        public readonly bool $sameLanguage,
        /** The translation. Empty when {@see $sameLanguage} is true. */
        public readonly string $text,
        public readonly string $provider,
        public readonly ?string $model = null,
        /** The language's name in English, as the model gave it, for a code the platform has no name for. */
        public readonly ?string $sourceLanguageName = null,
        public readonly int $promptTokens = 0,
        public readonly int $completionTokens = 0,
    ) {}
}
