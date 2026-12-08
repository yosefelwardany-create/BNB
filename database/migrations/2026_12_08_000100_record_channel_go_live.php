<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The moment this release went live, from which imported channel messages are
 * acted on.
 *
 * The release imports Airbnb inquiry and pre-approval threads that could not
 * be placed before, some days old. They are shown and left alone; only
 * messages written after this moment get an automatic reply. Written once:
 * running the migration again never moves it. Kept in platform_settings under
 * a key that is not an editable setting, so it appears nowhere in the console.
 */
return new class extends Migration
{
    private const KEY = 'channels.act_on_messages_from';

    public function up(): void
    {
        DB::table('platform_settings')->insertOrIgnore([
            'key' => self::KEY,
            'value' => json_encode(['value' => now()->utc()->toIso8601String()]),
            'description' => 'Internal. Channel messages written before this moment are imported and shown, never acted on.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('platform_settings')->where('key', self::KEY)->delete();
    }
};
