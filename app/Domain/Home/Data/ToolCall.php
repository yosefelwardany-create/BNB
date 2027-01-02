<?php

declare(strict_types=1);

namespace App\Domain\Home\Data;

/** One tool, with what it was asked. */
final readonly class ToolCall
{
    /** @param  array<string, mixed>  $arguments */
    public function __construct(public string $tool, public array $arguments = []) {}
}
