<?php

declare(strict_types=1);

namespace App\Domain\Integrations\DataObjects;

/**
 * A provider's suggestions, and whether a model actually produced them.
 *
 * `usedModel` is stated by the provider rather than inferred from which one was
 * asked, because two of them answer this without a model — the local
 * heuristics and a property's own bot, which answers guests and is not asked to
 * review threads — and the screen must never present simple pattern matching as
 * something an AI concluded.
 */
final class AILearningResult
{
    /**
     * @param  list<AILearningSuggestion>  $suggestions
     */
    public function __construct(
        public readonly array $suggestions,
        public readonly string $provider,
        public readonly bool $usedModel,
        public readonly ?string $model = null,
        public readonly ?string $note = null,
    ) {}
}
