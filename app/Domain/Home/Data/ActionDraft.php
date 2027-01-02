<?php

declare(strict_types=1);

namespace App\Domain\Home\Data;

/** A change as it will be previewed. Nothing has run. */
final readonly class ActionDraft
{
    /**
     * @param  list<TargetDraft>  $targets
     * @param  array<string, mixed>  $arguments  As validated; kept to carry the decision elsewhere.
     * @param  array{to: string, via: string, body: string}|null  $messagePreview
     */
    public function __construct(
        public string $title,
        /** What confirming does, exactly. */
        public string $effect,
        public string $consequence,
        public array $targets,
        public string $confirmLabel,
        public array $arguments = [],
        public ?string $body = null,
        public ?string $reasonPrompt = null,
        public ?string $acknowledge = null,
        public ?array $messagePreview = null,
    ) {}
}
