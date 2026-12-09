<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a thread is about, so the inbox can filter by it: a money claim, a
 * complaint, a check-in problem, a request to change the stay, a review risk.
 *
 * Additive: three nullable columns and two indexes. Nothing is classified
 * here; `messages:classify-threads` fills existing threads and new messages
 * are classified in the background as they arrive.
 *
 *  - `topics`: the topic keys found, e.g. ["money_claim","complaint"].
 *  - `topic_reasons`: why each was found, shown to staff ("Mentions refund").
 *  - `classified_at`: when; a thread with a guest message newer than this is
 *    due again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->jsonb('topics')->nullable();
            $table->jsonb('topic_reasons')->nullable();
            $table->timestampTz('classified_at')->nullable();
            $table->index(['organization_id', 'property_id', 'last_message_at']);
        });

        // `topics @> '["complaint"]'` is answered from this, not by reading
        // every row's JSON.
        DB::statement('CREATE INDEX conversations_topics_gin ON conversations USING gin (topics jsonb_path_ops)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS conversations_topics_gin');

        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropIndex(['organization_id', 'property_id', 'last_message_at']);
            $table->dropColumn(['topics', 'topic_reasons', 'classified_at']);
        });
    }
};
