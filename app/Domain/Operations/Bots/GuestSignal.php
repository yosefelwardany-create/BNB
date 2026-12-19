<?php

declare(strict_types=1);

namespace App\Domain\Operations\Bots;

/**
 * One thing a guest's message says that the board should know about: a
 * problem, a request, or that something reported earlier is fixed.
 */
final class GuestSignal
{
    public const PROBLEM = 'problem';

    public const REQUEST = 'request';

    public const DONE = 'done';

    public function __construct(
        public readonly string $type,
        /** The problem's category, the request's type, or for "done" the category fixed (null when it does not say). */
        public readonly ?string $key,
        /** The guest's sentence it was read from. */
        public readonly string $sentence,
        public readonly bool $urgent = false,
        /** For a request: whether it is about leaving rather than arriving (luggage after check-out). */
        public readonly bool $aboutDeparture = false,
    ) {}
}
