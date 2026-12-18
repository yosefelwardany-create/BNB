<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Something that needs Meta was asked for while no WhatsApp number is
 * connected (or its token is gone). Answered 409, never logged as an error:
 * it is a state the screens explain, not a fault.
 */
class WhatsAppNotConnected extends RuntimeException
{
    public function __construct(string $message = 'WhatsApp is not connected.')
    {
        parent::__construct($message);
    }

    public function report(): void {}

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 409);
    }
}
