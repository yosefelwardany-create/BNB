<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Accepting or undoing suggestions found values that are no longer what
 * they were: nothing was written. Answered with 409 and one plain line per
 * value that moved.
 */
final class SuggestionConflict extends RuntimeException
{
    /**
     * @param  list<string>  $conflicts
     */
    public function __construct(string $message, public readonly array $conflicts, public readonly bool $forceable = false)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'conflicts' => $this->conflicts,
            'can_force' => $this->forceable,
        ], 409);
    }
}
