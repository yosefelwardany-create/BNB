<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where in the thread each topic was found, so the inbox can mark the guest's
 * own words that filed it.
 *
 * Additive: one nullable column, no index (it is read with one thread, never
 * searched). Nothing is filled here; classifying fills it, and
 * `messages:classify-threads` fills it for threads filed before it existed.
 *
 *  - `topic_evidence`: per topic key, the guest message and the words in it,
 *    e.g. {"complaint": {"message_id": "…", "start": 12, "length": 5,
 *    "text": "dirty"}}, or null for a topic with nothing in the words to point
 *    at (a review rated 3/5). Positions are in characters of the message body.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->jsonb('topic_evidence')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropColumn('topic_evidence');
        });
    }
};
