<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Photo checks: what an apartment should look like, from fixed angles, and
 * the live photos taken against it.
 *
 *   photo_standards   one per apartment (a property, or a unit of one)
 *   photo_angles      the fixed viewpoints of a standard
 *   photo_references  each angle's reference photo; a replaced one is kept
 *   photo_checks      one round of photos of an apartment, for one clean
 *   photo_shots       each live photo, asked for by the server before taken
 *   photo_findings    what a photo showed: something to fix, or damage
 *
 * Additive only: no existing table changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('photo_standards', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('unit_id')->nullable()->constrained()->cascadeOnDelete();

            // While on, a clean here cannot be finished until its photo check
            // passes. Off while the reference photos are still being taken.
            $table->boolean('is_active')->default(false);
            $table->timestampTz('activated_at')->nullable();
            $table->foreignUlid('activated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });

        // One standard per apartment; NULL units count as the same value.
        DB::statement('CREATE UNIQUE INDEX photo_standards_property_unique ON photo_standards (property_id) WHERE unit_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX photo_standards_unit_unique ON photo_standards (unit_id) WHERE unit_id IS NOT NULL');

        Schema::create('photo_angles', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('photo_standard_id')->constrained()->cascadeOnDelete();
            $table->string('room', 80);
            $table->string('name', 120);
            $table->string('guidance', 500)->nullable();   // where to stand, what to include
            $table->string('look_for', 500)->nullable();   // what the check should pay attention to
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['photo_standard_id', 'position']);
        });

        Schema::create('photo_references', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('photo_angle_id')->constrained()->cascadeOnDelete();
            $table->string('disk', 32);
            $table->string('path');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->char('sha256', 64);
            $table->float('sharpness');
            $table->foreignUlid('taken_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('retired_at')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'sha256']);
        });

        DB::statement('CREATE UNIQUE INDEX photo_references_current_unique ON photo_references (photo_angle_id) WHERE retired_at IS NULL');

        Schema::create('photo_checks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('photo_standard_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('unit_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUlid('task_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('reservation_id')->nullable()->constrained()->nullOnDelete();

            $table->string('kind', 16);                         // cleaning|checkout
            $table->string('status', 16)->default('in_progress');
            $table->unsignedSmallInteger('rounds')->default(0); // times it was sent back
            $table->timestampTz('notes_sent_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->foreignUlid('started_by_id')->nullable()->constrained('users')->nullOnDelete();

            // Passed by a person instead of by the check, and why.
            $table->foreignUlid('approved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('approval_reason', 500)->nullable();
            $table->timestampsTz();

            $table->unique(['task_id', 'kind']);
            $table->index(['organization_id', 'photo_standard_id', 'created_at']);
            $table->index(['organization_id', 'status', 'created_at']);
        });

        Schema::create('photo_shots', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('photo_check_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('photo_angle_id')->constrained()->cascadeOnDelete();

            // open|checking|pass|fail|retake|unchecked
            $table->string('status', 16)->default('open');
            $table->timestampTz('expires_at');                  // the camera session it was asked for in
            $table->timestampTz('taken_at')->nullable();

            $table->string('disk', 32)->nullable();
            $table->string('path')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->float('sharpness')->nullable();
            $table->foreignUlid('taken_by_id')->nullable()->constrained('users')->nullOnDelete();

            // What it was compared with: the standard, or an earlier photo.
            $table->foreignUlid('photo_reference_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('compared_shot_id')->nullable();

            $table->string('reason', 500)->nullable();          // why to retake it, or why it was not checked
            $table->string('summary', 1000)->nullable();
            $table->float('confidence')->nullable();
            $table->string('provider', 32)->nullable();
            $table->string('model', 64)->nullable();
            $table->timestampTz('checking_at')->nullable();
            $table->timestampTz('checked_at')->nullable();
            $table->timestampTz('notified_at')->nullable();     // when its notes went to the cleaner
            $table->timestampsTz();

            $table->index(['photo_check_id', 'photo_angle_id', 'id']);
            $table->index(['photo_angle_id', 'status']);
            $table->index(['organization_id', 'sha256']);
        });

        // Its own table, so only once the table exists.
        Schema::table('photo_shots', function (Blueprint $table): void {
            $table->foreign('compared_shot_id')->references('id')->on('photo_shots')->nullOnDelete();
        });

        Schema::create('photo_findings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('photo_check_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('photo_shot_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('photo_angle_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();

            $table->string('kind', 16);                         // cleanliness|arrangement|missing|damage
            $table->string('severity', 16);                     // minor|moderate|major
            $table->string('note', 300);
            $table->string('fix', 300)->nullable();
            $table->string('location', 160)->nullable();

            $table->string('status', 16)->default('open');      // open|resolved|dismissed
            $table->foreignUlid('decided_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();

            // What was made from it.
            $table->foreignUlid('task_photo_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('ticket_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->foreignUlid('fee_claim_id')->nullable()->constrained('reservation_fee_claims')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['organization_id', 'kind', 'status', 'created_at']);
            $table->index(['photo_angle_id', 'kind', 'status']);
            $table->index('photo_shot_id');
        });
    }

    public function down(): void
    {
        foreach (['photo_findings', 'photo_shots', 'photo_checks', 'photo_references', 'photo_angles', 'photo_standards'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
