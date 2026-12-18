<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Exceptions;

use RuntimeException;

/**
 * Meta refused a request, or did not answer.
 *
 * The message is a sentence for people, built from Meta's own error title:
 * never the token, never the request. `metaCode` is Meta's error code
 * (131047 for a closed window, 190 for a token Meta no longer accepts), and
 * `retryable` says whether trying again later could work.
 */
class WhatsAppRequestException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $metaCode = null,
        public readonly ?int $metaSubcode = null,
        public readonly ?int $httpStatus = null,
        public readonly bool $retryable = false,
    ) {
        parent::__construct($message);
    }

    /** Meta no longer accepts the access token (expired, revoked or mistyped). */
    public function isTokenProblem(): bool
    {
        return $this->metaCode === 190 || $this->httpStatus === 401;
    }

    /** The token works but may not do this (a missing permission). */
    public function isPermissionProblem(): bool
    {
        return in_array($this->metaCode, [3, 10, 200], true) || $this->httpStatus === 403;
    }

    /** An id Meta does not know, or that the token cannot reach. */
    public function isUnknownObject(): bool
    {
        return $this->metaCode === 100 || $this->httpStatus === 404;
    }
}
