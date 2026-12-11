<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The agent, paused for one guest.
 *
 * Additive only: six nullable columns, no index and no backfill. Whether the
 * agent is paused is worked out when it is asked, from these and from what
 * the thread already records (an open hand-off, its topics), so every
 * existing conversation reads exactly as it did until somebody presses a
 * button or the thread is flagged.
 *
 *  - `agent_paused_*`: a person paused it by hand, with an optional note.
 *  - `agent_resumed_*`: a person let it answer again, and
 *    `agent_resume_lifted` is what was pausing it at that moment (the open
 *    hand-off, the topics), so only something new pauses it again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->timestampTz('agent_paused_at')->nullable();
            $table->foreignUlid('agent_paused_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('agent_pause_note', 500)->nullable();
            $table->timestampTz('agent_resumed_at')->nullable();
            $table->foreignUlid('agent_resumed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('agent_resume_lifted')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('agent_paused_by_id');
            $table->dropConstrainedForeignId('agent_resumed_by_id');
            $table->dropColumn(['agent_paused_at', 'agent_pause_note', 'agent_resumed_at', 'agent_resume_lifted']);
        });
    }
};
