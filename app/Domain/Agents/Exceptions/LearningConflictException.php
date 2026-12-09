<?php

declare(strict_types=1);

namespace App\Domain\Agents\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A learning proposal that can no longer be applied as it was shown.
 *
 * 409: nothing is wrong with the request, but the knowledge base moved on
 * since the proposal was made — somebody edited or removed the entry, or
 * added one under the same topic — or the proposal was already decided or
 * ran out of time. Applying it anyway would overwrite text the person
 * approving never saw, so it is refused and the message says what changed.
 */
class LearningConflictException extends HttpException
{
    public function __construct(string $message)
    {
        parent::__construct(409, $message);
    }
}
