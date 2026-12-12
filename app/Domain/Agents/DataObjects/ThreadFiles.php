<?php

declare(strict_types=1);

namespace App\Domain\Agents\DataObjects;

use App\Domain\Integrations\DataObjects\AIAttachment;

/**
 * The photos and files the agent is shown with a conversation, and what it is
 * told about the newest guest photo.
 *
 * `files` go into the model's context ({@see AIAttachment}); `guidance` is a
 * line for its instruction, written from what an earlier reading saw: the
 * property's own how-to for a device the guest photographed, or how to answer
 * a photo of damage. Null when there is nothing to say.
 */
final class ThreadFiles
{
    /**
     * @param  list<AIAttachment>  $files
     */
    public function __construct(
        public readonly array $files = [],
        public readonly ?string $guidance = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->files === [] && $this->guidance === null;
    }
}
