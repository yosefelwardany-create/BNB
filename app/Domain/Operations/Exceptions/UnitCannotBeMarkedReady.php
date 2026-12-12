<?php

declare(strict_types=1);

namespace App\Domain\Operations\Exceptions;

use RuntimeException;

/**
 * Why a clean cannot be marked ready, in words a cleaner can act on.
 *
 * `reason` is a short key the app can branch on (blocked, cancelled,
 * completed, checklist, kind, storage); the message says what to do about it.
 */
class UnitCannotBeMarkedReady extends RuntimeException
{
    /**
     * @param  list<string>  $blockers
     */
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly array $blockers = [],
    ) {
        parent::__construct($message);
    }
}
