<?php

declare(strict_types=1);

namespace App\Domain\Home\Data;

/**
 * What a tool found: a sentence, and what to show under it.
 */
final class HomeAnswer
{
    /**
     * @param  list<array<string, mixed>>  $blocks
     * @param  list<string>|null  $propertyIds  The properties it is about; null for the ones asked about.
     */
    public function __construct(
        public string $body,
        public array $blocks = [],
        public ?array $propertyIds = null,
        /** A record this answer is clearly about, which becomes the selected one. */
        public ?HomeRecord $record = null,
        /** Something is open here that may be picked up on another day. */
        public bool $open = false,
        public ?string $simulated = null,
        /** @var list<string> What a person has to be allowed to go on seeing it. */
        public array $requires = [],
    ) {}
}
