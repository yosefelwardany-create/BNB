<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Translation switched on or off for one chat, against the account's choice.
 *
 * Additive only: one nullable column, no backfill. Null — every existing
 * conversation — follows the account's setting exactly as before; `on`
 * translates this chat although the account does not; `off` hides the
 * translations of this chat although the account translates. Nothing is
 * sent to a guest either way.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->string('translation_mode', 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropColumn('translation_mode');
        });
    }
};
