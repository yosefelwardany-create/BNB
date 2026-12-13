<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The columns the turnover lifecycle needs beyond a task's own status.
 *
 * Additive only. Every new column is nullable or has a default that matches
 * what existing rows already are: no clean has an issue flagged, none needs a
 * re-clean, every stored photo is an image and every checklist item asks for
 * no particular proof beyond its existing `requires_photo`.
 *
 *  - An issue is a flag on open work, not a status: a cleaner who finds a
 *    broken lamp keeps cleaning.
 *  - "Needs re-clean" marks a completed clean a host has sent back. The
 *    completed record stays as it was (a task is never reopened); the re-clean
 *    is a new task that points at it through `reclean_of_id`.
 *  - Task photos become task media: a walkthrough video is stored the same way
 *    as a photograph, with its type and length.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            // How a cleaner gets in: lockbox, keys, parking for the van. Shown
            // only on the cleaner's own turnover card, never to guests.
            $table->text('cleaner_access_notes')->nullable();
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $table->timestampTz('issue_flagged_at')->nullable();
            $table->string('issue_summary', 280)->nullable();
            $table->timestampTz('needs_reclean_at')->nullable();
            $table->ulid('reclean_of_id')->nullable();

            $table->index('reclean_of_id');
        });

        Schema::table('task_checklist_items', function (Blueprint $table): void {
            // photo | video | any; null means "no proof asked for" unless
            // requires_photo says otherwise.
            $table->string('proof', 8)->nullable();
        });

        Schema::table('task_photos', function (Blueprint $table): void {
            $table->string('media_type', 8)->default('image');   // image | video
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('poster_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('task_photos', function (Blueprint $table): void {
            $table->dropColumn(['media_type', 'duration_seconds', 'poster_path']);
        });

        Schema::table('task_checklist_items', function (Blueprint $table): void {
            $table->dropColumn('proof');
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropIndex(['reclean_of_id']);
            $table->dropColumn(['issue_flagged_at', 'issue_summary', 'needs_reclean_at', 'reclean_of_id']);
        });

        Schema::table('properties', function (Blueprint $table): void {
            $table->dropColumn('cleaner_access_notes');
        });
    }
};
