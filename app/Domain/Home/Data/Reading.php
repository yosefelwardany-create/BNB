<?php

declare(strict_types=1);

namespace App\Domain\Home\Data;

/**
 * What the person's words were read as: tools to call, one question back, or
 * an open question for the agents themselves.
 */
final readonly class Reading
{
    /**
     * @param  list<ToolCall>  $calls
     * @param  list<string>|null  $propertyIds  The properties the words named, inside the scope.
     */
    public function __construct(
        public array $calls = [],
        public ?HomeAnswer $clarify = null,
        public ?array $propertyIds = null,
        /** Nothing here answers it; the agents, or a model, might. */
        public bool $openQuestion = false,
        /** "Do the same everywhere": carry the last decision, as a new preview. */
        public bool $elsewhere = false,
        /** "Undo that": a preview of setting the last change back. */
        public bool $undo = false,
    ) {}

    public static function ask(HomeAnswer $question): self
    {
        return new self(clarify: $question);
    }
}
