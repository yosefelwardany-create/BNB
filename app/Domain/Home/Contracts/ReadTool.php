<?php

declare(strict_types=1);

namespace App\Domain\Home\Contracts;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;

/** Looks and answers. Changes nothing. */
interface ReadTool extends HomeTool
{
    /**
     * Whether each agent in a group can answer it from its own property. What
     * belongs to the whole account (its connections) is Habitat's to answer.
     */
    public function perAgent(): bool;

    /** @param  array<string, mixed>  $arguments */
    public function read(HomeContext $context, array $arguments): HomeAnswer;
}
