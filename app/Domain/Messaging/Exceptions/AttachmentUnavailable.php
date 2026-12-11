<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Exceptions;

use RuntimeException;

/**
 * A photo or file that cannot be served or kept just now, with the reason in
 * words a person can act on: the channel no longer has it, storage is not
 * set up, the link is not one this connection may open.
 */
class AttachmentUnavailable extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }
}
