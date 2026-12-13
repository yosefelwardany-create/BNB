<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The host's turnover schedule, and turning a cleaner's photo or video into a
 * maintenance ticket or a damage claim.
 *
 * Additive only: one index, one new table, one nullable column. No row is
 * touched.
 *
 *  - `tasks (organization_id, kind, scheduled_start)`: the schedule reads a
 *    range of cleans by kind and start, for weeks at a time.
 *  - `task_media_conversions`: which ticket or claim a piece of task media
 *    became. One of each per piece of media (unique), so a second click finds
 *    the first one's result instead of making another.
 *  - `reservation_fee_claim_evidence.task_photo_id`: evidence pointed at a
 *    cleaner's media rather than copied, the way a guest thread's photo is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->index(['organization_id', 'kind', 'scheduled_start'], 'tasks_org_kind_scheduled_start_index');
        });

        Schema::create('task_media_conversions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('task_photo_id')->constrained('task_photos')->cascadeOnDelete();

            // maintenance_ticket | damage_claim
            $table->string('kind', 24);
            $table->foreignUlid('task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->foreignUlid('fee_claim_id')->nullable()->constrained('reservation_fee_claims')->nullOnDelete();

            $table->foreignUlid('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['task_photo_id', 'kind']);
            $table->index(['organization_id', 'task_photo_id']);
        });

        Schema::table('reservation_fee_claim_evidence', function (Blueprint $table): void {
            $table->foreignUlid('task_photo_id')->nullable()->constrained('task_photos')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('reservation_fee_claim_evidence', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('task_photo_id');
        });

        Schema::dropIfExists('task_media_conversions');

        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropIndex('tasks_org_kind_scheduled_start_index');
        });
    }
};
