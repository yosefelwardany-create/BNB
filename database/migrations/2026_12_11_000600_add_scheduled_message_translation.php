<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A scheduled reply written in the account's language and sent in the
 * guest's: what the person wrote, kept until it goes, and then on the sent
 * message like any reply sent in translation.
 *
 * Additive: one nullable column, empty for every existing row, and nothing
 * reads it for a message scheduled the ordinary way.
 *
 *  - `translation`: {original, source_language, target_language, provider,
 *    edited, confirmed_by_id, confirmed_at}; null for a message written in
 *    the language it is sent in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scheduled_messages', function (Blueprint $table): void {
            $table->jsonb('translation')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_messages', function (Blueprint $table): void {
            $table->dropColumn('translation');
        });
    }
};
