<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scheduled messages that follow a rule, and templates that make them.
 *
 * Additive only. A template gains an owning property and a timing rule
 * ("two days before check-in at 10:00"); with no rule it is the ordinary
 * template it always was. Turning one on for a property is a row of its own,
 * with who did it, so nothing is on until a person switched it on: there are
 * no rows here after this migration.
 *
 * A scheduled message gains the rule it was worked out from, the booking it
 * is about and the template that made it. The pair (template, booking) is
 * unique, so the same template can never queue the same guest twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('message_templates', function (Blueprint $table): void {
            $table->foreignUlid('property_id')->nullable()->after('organization_id')->constrained()->nullOnDelete();
            // check_in | check_out | absolute; null for an ordinary template.
            $table->string('schedule_anchor', 16)->nullable();
            $table->integer('schedule_offset_minutes')->nullable();
            $table->string('schedule_time', 5)->nullable();
            // A wall time on each property's own clock, "2026-12-31 10:00".
            $table->string('schedule_at', 16)->nullable();
        });

        Schema::create('scheduled_template_activations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('message_template_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('activated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('activated_at');
            $table->timestampTz('deactivated_at')->nullable();
            $table->foreignUlid('deactivated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['message_template_id', 'property_id']);
            $table->index(['organization_id', 'deactivated_at']);
        });

        Schema::table('scheduled_messages', function (Blueprint $table): void {
            $table->foreignUlid('reservation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('message_template_id')->nullable()->constrained()->nullOnDelete();
            $table->jsonb('timing')->nullable();
            $table->timestampTz('edited_at')->nullable();

            $table->unique(['message_template_id', 'reservation_id']);
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_messages', function (Blueprint $table): void {
            $table->dropUnique(['message_template_id', 'reservation_id']);
            $table->dropConstrainedForeignId('reservation_id');
            $table->dropConstrainedForeignId('message_template_id');
            $table->dropColumn(['timing', 'edited_at']);
        });

        Schema::dropIfExists('scheduled_template_activations');

        Schema::table('message_templates', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('property_id');
            $table->dropColumn(['schedule_anchor', 'schedule_offset_minutes', 'schedule_time', 'schedule_at']);
        });
    }
};
