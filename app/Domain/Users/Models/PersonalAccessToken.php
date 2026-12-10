<?php

declare(strict_types=1);

namespace App\Domain\Users\Models;

use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * A sign-in token, whose "last used" time is written at most every few minutes.
 *
 * Sanctum writes `last_used_at` on every authenticated request. That is one
 * more round trip to the database on every call, and the database is not in
 * the same building as the app: it was measured at well over a hundred
 * milliseconds a query in production. Nothing here needs the time to the
 * second (it answers "is this sign-in still in use"), so a write within five
 * minutes of the last one is skipped.
 */
class PersonalAccessToken extends SanctumToken
{
    /** How stale "last used" may get before it is written again. */
    public const TOUCH_EVERY_SECONDS = 300;

    protected static function booted(): void
    {
        static::updating(function (self $token): ?bool {
            $dirty = array_keys($token->getDirty());

            if (array_diff($dirty, ['last_used_at', 'updated_at']) !== []) {
                return null;
            }

            $previous = $token->getOriginal('last_used_at');

            if ($previous === null || $token->last_used_at === null) {
                return null;
            }

            $elapsed = abs($token->last_used_at->getTimestamp() - $token->asDateTime($previous)->getTimestamp());

            // Returning false cancels the write; the token is used as before.
            return $elapsed < self::TOUCH_EVERY_SECONDS ? false : null;
        });
    }
}
