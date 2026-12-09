<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agents learning from finished threads, with a person approving every change.
 *
 * Four new tables and nothing else. No row is written here: a property with no
 * settings row has learning off, so every property is off after this runs and
 * stays off until somebody with `agents.manage` switches it on.
 *
 *  - `agent_learning_settings`: the switch, per property, and who threw it.
 *    Kept out of `properties.settings` on purpose: that column holds the agent
 *    brief, which the automatic-reply gates read, and learning must never be
 *    able to change what the agent sends.
 *  - `agent_learning_runs`: one row per review, including the ones skipped
 *    because learning is off, so the Agents screen can say what happened.
 *  - `agent_learning_threads`: how far each conversation has been read, so a
 *    thread is reviewed once and again only if somebody writes in it later.
 *  - `agent_learning_proposals`: what the agent would add or change, with the
 *    exact text and the exact text it replaces. Rejected rows are kept: their
 *    fingerprint is how the same idea is not proposed twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_learning_settings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->unique()->constrained()->cascadeOnDelete();

            $table->boolean('enabled')->default(false);
            // ISO weekdays (1 is Monday) and the hour, in the property's own
            // clock. Null means the deployment's default slot.
            $table->json('days')->nullable();
            $table->unsignedSmallInteger('hour')->nullable();

            $table->foreignUlid('enabled_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('enabled_at')->nullable();
            $table->foreignUlid('disabled_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('disabled_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('agent_learning_runs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();

            // The slot this run belongs to: the property's local date for a
            // scheduled run, unique per property, so two scheduler ticks in the
            // same slot cannot both run.
            $table->string('window_key', 64);
            // scheduled | manual
            $table->string('trigger', 16)->default('scheduled');
            // running | completed | skipped | failed
            $table->string('status', 16)->default('running');

            $table->timestampTz('period_from')->nullable();
            $table->timestampTz('period_to')->nullable();

            $table->unsignedInteger('threads_read')->default(0);
            $table->unsignedInteger('threads_with_staff')->default(0);
            $table->unsignedInteger('threads_handed_off')->default(0);
            $table->unsignedInteger('proposals_made')->default(0);

            // model | heuristic: whether a language model read the threads.
            $table->string('method', 16)->nullable();
            $table->string('provider', 40)->nullable();
            $table->text('note')->nullable();
            // Why things were left out, counted by reason; and what went wrong.
            $table->json('skipped')->nullable();
            $table->json('errors')->nullable();

            $table->foreignUlid('requested_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            $table->unique(['property_id', 'window_key']);
            $table->index(['organization_id', 'property_id', 'created_at']);
        });

        Schema::create('agent_learning_threads', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('conversation_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignUlid('run_id')->nullable()->constrained('agent_learning_runs')->nullOnDelete();

            // The conversation's last message when it was read. A later message
            // makes the thread worth reading again; nothing else does.
            $table->timestampTz('reviewed_through');
            $table->boolean('had_staff_reply')->default(false);
            $table->boolean('had_handoff')->default(false);
            $table->timestampsTz();
        });

        Schema::create('agent_learning_proposals', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('run_id')->nullable()->constrained('agent_learning_runs')->nullOnDelete();

            // new_entry | change_entry | pattern_note
            $table->string('kind', 16);
            $table->string('topic', 120);
            $table->string('topic_key', 120);

            // Exactly what approval writes, and exactly what it replaces. Both
            // are stored rather than recomputed, so the diff a person reads is
            // the change that happens, and a knowledge base edited since is a
            // conflict rather than an overwrite.
            $table->text('proposed_content');
            $table->text('current_content')->nullable();
            $table->foreignUlid('knowledge_entry_id')->nullable()
                ->constrained('property_knowledge_entries')->nullOnDelete();

            // A paraphrase with no guest names, contact details or quotes.
            $table->text('summary');
            $table->json('source_conversation_ids');
            $table->decimal('confidence', 3, 2)->nullable();
            // model | heuristic
            $table->string('origin', 16);
            $table->string('provider', 40)->nullable();

            // The normalised topic and a hash of the text. A rejected one is
            // never proposed again; a pending one is never duplicated.
            $table->string('fingerprint', 64);

            // proposed | approved | rejected | expired
            $table->string('status', 16)->default('proposed');
            $table->foreignUlid('decided_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignUlid('applied_entry_id')->nullable()
                ->constrained('property_knowledge_entries')->nullOnDelete();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();

            $table->index(['property_id', 'fingerprint']);
            $table->index(['organization_id', 'property_id', 'status']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_learning_proposals');
        Schema::dropIfExists('agent_learning_threads');
        Schema::dropIfExists('agent_learning_runs');
        Schema::dropIfExists('agent_learning_settings');
    }
};
