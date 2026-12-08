<?php

declare(strict_types=1);

namespace App\Domain\Channels\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The moment from which imported channel messages are acted on.
 *
 * Recorded once, by the migration that shipped the inquiry import. Anything a
 * guest wrote before it is history: imported and shown, never answered
 * automatically. With nothing recorded yet (a worker running the new code a
 * moment before the deploy's migration), the answer is now, so nothing
 * already written is acted on.
 */
final class GoLive
{
    public const SETTING = 'channels.act_on_messages_from';

    public static function at(): CarbonImmutable
    {
        $stored = DB::table('platform_settings')->where('key', self::SETTING)->value('value');

        $decoded = is_string($stored) ? json_decode($stored, true) : $stored;
        $value = is_array($decoded) ? ($decoded['value'] ?? null) : $decoded;

        try {
            return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : CarbonImmutable::now();
        } catch (Throwable) {
            return CarbonImmutable::now();
        }
    }
}
