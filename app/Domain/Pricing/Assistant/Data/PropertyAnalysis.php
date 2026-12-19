<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant\Data;

/**
 * The pricing bot's reading of one property: the insight, its suggestions,
 * and the working the chat answers questions from (pace by window, the gaps,
 * the prices ahead).
 */
final class PropertyAnalysis
{
    /**
     * @param  list<Suggestion>  $suggestions  Most important first.
     * @param  list<array<string, mixed>>  $pace  One row per 30-night window.
     * @param  list<array<string, mixed>>  $gaps
     * @param  array<string, array{price: int, open: bool, min_stay: int}>  $nights  date => the night now
     * @param  array<string, mixed>  $facts  Lead times, stay lengths, settings, for the chat.
     * @param  list<string>  $notes  Run notes: what the bot held back and why.
     */
    public function __construct(
        public readonly PropertyHistory $history,
        public readonly PropertyInsight $insight,
        public readonly array $suggestions,
        public readonly array $pace,
        public readonly array $gaps,
        public readonly array $nights,
        public readonly array $facts,
        public readonly array $notes,
    ) {}
}
