<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When somebody last asked for an agent's knowledge document to be read again.
 *
 * Additive only: two nullable columns. "Sync knowledge now" queues the same
 * fetch the scheduled refresh does; these say that it was asked for, by whom
 * and when, so the screen can show it running until the fetch has checked
 * the document again (`checked_at` catches up) and then show what it found.
 * Existing rows stay null: never asked, nothing running.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_documents', function (Blueprint $table): void {
            $table->timestampTz('sync_requested_at')->nullable();
            $table->foreignUlid('sync_requested_by_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('property_documents', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('sync_requested_by_id');
            $table->dropColumn('sync_requested_at');
        });
    }
};
