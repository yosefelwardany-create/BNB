<?php

declare(strict_types=1);

namespace App\Domain\Integrations\DataObjects;

/**
 * One thing a provider thinks a property's knowledge base should say.
 *
 * A claim, not a change. The learning review checks every field, scrubs it
 * again, decides from the knowledge base itself whether it is new or a change,
 * and puts it in front of a person; nothing here is written anywhere until
 * somebody approves it.
 */
final class AILearningSuggestion
{
    /**
     * @param  'new_entry'|'change_entry'|'pattern_note'|string  $kind
     * @param  list<string>  $threadRefs  The `ref`s of the exchanges it came from.
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $topic,
        public readonly string $content,
        public readonly string $summary,
        public readonly float $confidence,
        public readonly array $threadRefs,
    ) {}
}
