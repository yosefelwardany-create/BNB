<?php

declare(strict_types=1);

namespace App\Domain\Operations\Board;

use RuntimeException;

/**
 * A card cannot go to the column it was dragged to: a finished task is never
 * reopened, work under way does not go back to the queue, and a task with
 * checklist items outstanding is not done.
 */
final class CardMoveRefused extends RuntimeException
{
    /**
     * @param  list<string>  $blockers
     */
    public function __construct(string $message, public readonly array $blockers = [])
    {
        parent::__construct($message);
    }
}
