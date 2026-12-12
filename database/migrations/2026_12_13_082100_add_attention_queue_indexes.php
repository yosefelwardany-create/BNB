<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the inbox's "Needs attention" queue and the guest context
 * beside a thread. Indexes only: no column or row changes.
 *
 * - conversations (organization_id, last_inbound_at): guests waiting longer
 *   than the queue allows, and the longest wait the summary reports.
 * - reservation_alteration_requests (reservation_id) where pending and not
 *   history: whether a thread's booking has a change request waiting.
 * - messages (conversation_id) where sent from a template: whether a
 *   booking's arrival details have gone out.
 * - scheduled_messages (reservation_id, status): the same, for scheduled
 *   template messages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->index(['organization_id', 'last_inbound_at'], 'conversations_org_last_inbound_index');
        });

        Schema::table('scheduled_messages', function (Blueprint $table): void {
            $table->index(['reservation_id', 'status'], 'scheduled_messages_reservation_status_index');
        });

        DB::statement("CREATE INDEX IF NOT EXISTS reservation_alteration_requests_pending_index ON reservation_alteration_requests (reservation_id) WHERE status = 'pending' AND is_history = false");
        DB::statement('CREATE INDEX IF NOT EXISTS messages_templated_index ON messages (conversation_id) WHERE template_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS messages_templated_index');
        DB::statement('DROP INDEX IF EXISTS reservation_alteration_requests_pending_index');

        Schema::table('scheduled_messages', function (Blueprint $table): void {
            $table->dropIndex('scheduled_messages_reservation_status_index');
        });

        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropIndex('conversations_org_last_inbound_index');
        });
    }
};
