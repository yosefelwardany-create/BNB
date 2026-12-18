<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The pricing bot: its suggestion runs, the batches people accepted (with
 * exactly what each change replaced, so a batch can be undone), and each
 * person's chat with it.
 *
 * Five new tables; nothing existing changes and no row is written here. The
 * bot changes prices only when a person accepts its suggestions, and then
 * through the same calendar and settings writes a person's own changes use.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One run of the algorithm, as it was shown. Accept applies from
        // here, never from a fresh run, so what is applied is what was seen.
        Schema::create('pricing_assistant_runs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
            // The properties asked about; null means every property the
            // person could see.
            $table->jsonb('property_ids')->nullable();
            $table->unsignedSmallInteger('horizon_days');
            // suggestions | chat
            $table->string('source', 16)->default('suggestions');
            $table->jsonb('suggestions');
            $table->jsonb('notes')->nullable();
            $table->timestampTz('generated_at');
            $table->timestampTz('expires_at');
            $table->timestampsTz();

            $table->index(['organization_id', 'user_id', 'created_at']);
        });

        // Suggestions a person accepted together, and undo together.
        Schema::create('pricing_assistant_batches', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('run_id')->nullable()->constrained('pricing_assistant_runs')->nullOnDelete();
            $table->foreignUlid('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            // applied | undone
            $table->string('status', 16)->default('applied');
            $table->string('summary', 255);
            // What was accepted, as it was titled: {id, title, property_id,
            // property_name, kind}.
            $table->jsonb('suggestions');
            $table->jsonb('property_ids');
            $table->unsignedInteger('changes_count')->default(0);
            $table->timestampTz('undone_at')->nullable();
            $table->foreignUlid('undone_by_id')->nullable()->constrained('users')->nullOnDelete();
            // Undone over changes made by hand since, because a person said so.
            $table->boolean('undo_forced')->default(false);
            $table->jsonb('undo_notes')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'created_at']);
        });

        DB::statement(
            "ALTER TABLE pricing_assistant_batches ADD CONSTRAINT pricing_assistant_batches_status_check CHECK (status IN ('applied', 'undone'))",
        );

        // One value a batch changed: a night's manual price or minimum stay,
        // or one setting, with exactly what it replaced and what it wrote.
        Schema::create('pricing_assistant_batch_changes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('batch_id')->constrained('pricing_assistant_batches')->cascadeOnDelete();
            $table->string('suggestion_id', 40);
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('listing_id')->nullable()->constrained()->cascadeOnDelete();
            // nightly_price | min_stay | setting
            $table->string('type', 16);
            $table->date('night')->nullable();
            $table->string('setting_key', 120)->nullable();
            // The state before and after, in the stored form: minor units, or
            // null for "no manual value"; for a setting its value and the raw
            // settings row.
            $table->jsonb('previous');
            $table->jsonb('applied');
            // The change as the person saw it (the Change shape of the API).
            $table->jsonb('display');
            $table->unsignedInteger('position')->default(0);
            $table->timestampsTz();

            $table->index('batch_id');
            $table->index(['listing_id', 'night', 'type']);
            $table->index(['property_id', 'type', 'setting_key']);
        });

        // One person's conversation with the bot about one property, or about
        // all of them.
        Schema::create('pricing_assistant_threads', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('property_id')->nullable()->constrained()->cascadeOnDelete();
            // The property's id, or "all".
            $table->string('scope_key', 32);
            $table->timestampsTz();

            $table->unique(['organization_id', 'user_id', 'scope_key']);
        });

        Schema::create('pricing_assistant_messages', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('thread_id')->constrained('pricing_assistant_threads')->cascadeOnDelete();
            // user | assistant
            $table->string('role', 16);
            $table->text('content');
            // The suggestions a reply carries, from this run.
            $table->foreignUlid('run_id')->nullable()->constrained('pricing_assistant_runs')->nullOnDelete();
            $table->jsonb('suggestion_ids')->nullable();
            // Who wrote a reply: a model, or the figures directly.
            $table->string('provider', 32)->nullable();
            $table->string('model', 80)->nullable();
            $table->timestampsTz();

            $table->index(['thread_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pricing_assistant_messages');
        Schema::dropIfExists('pricing_assistant_threads');
        Schema::dropIfExists('pricing_assistant_batch_changes');
        Schema::dropIfExists('pricing_assistant_batches');
        Schema::dropIfExists('pricing_assistant_runs');
    }
};
