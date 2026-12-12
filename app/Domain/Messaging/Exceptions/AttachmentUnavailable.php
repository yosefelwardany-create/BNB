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
    /**
     * @param  bool  $gone  The file was here and is not any more, for good:
     *                      kept on the server's own disk, which a deploy
     *                      replaced, with no copy on the channel to read again.
     */
    public function __construct(string $message, public readonly bool $retryable = false, public readonly bool $gone = false)
    {
        parent::__construct($message);
    }
}
