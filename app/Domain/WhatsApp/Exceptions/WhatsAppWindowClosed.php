<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Exceptions;

use App\Domain\WhatsApp\Support\WhatsApp;
use Illuminate\Validation\ValidationException;

/**
 * Free text refused on a WhatsApp conversation whose 24-hour customer
 * service window is closed: only an approved template may go now.
 *
 * A validation error with a `code` beside the usual message and errors, so
 * the composer can tell it from any other refusal and offer the templates.
 */
class WhatsAppWindowClosed extends ValidationException
{
    public static function make(string $field = 'body', string $message = WhatsApp::WINDOW_CLOSED_MESSAGE): self
    {
        $exception = static::withMessages([$field => [$message]]);

        $exception->response = response()->json([
            'message' => $message,
            'errors' => [$field => [$message]],
            'code' => WhatsApp::WINDOW_CLOSED_CODE,
        ], 422);

        return $exception;
    }
}
