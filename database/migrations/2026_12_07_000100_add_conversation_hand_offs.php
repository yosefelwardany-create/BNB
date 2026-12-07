<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A conversation the agent handed to a person, and the indexes the inbox and
 * the message import lean on.
 *
 * Additive only: two nullable columns and three indexes. Nothing existing is
 * rewritten or removed.
 *
 *  - `needs_human_at` / `needs_human_reason`: set when the agent holds or
 *    fails a reply, cleared when a person answers or marks it handled, so
 *    "needs help" is a filter and a count rather than a search through notes.
 *  - `messages.external_message_id`: every imported message is checked
 *    against it first, and the only index holding it starts with two other
 *    columns, so each check read the whole table.
 *  - `conversations (organization_id, last_message_at)`: the inbox now lists
 *    every conversation, not only open ones, newest activity first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->timestampTz('needs_human_at')->nullable();
            $table->string('needs_human_reason', 500)->nullable();
            $table->index(['organization_id', 'needs_human_at']);
            $table->index(['organization_id', 'last_message_at']);
        });

        Schema::table('messages', function (Blueprint $table): void {
            $table->index('external_message_id');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->dropIndex(['external_message_id']);
        });

        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropIndex(['organization_id', 'last_message_at']);
            $table->dropIndex(['organization_id', 'needs_human_at']);
            $table->dropColumn(['needs_human_at', 'needs_human_reason']);
        });
    }
};
