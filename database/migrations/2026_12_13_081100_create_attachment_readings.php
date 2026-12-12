<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the agent saw in a photo or file on a message, and the ticket a person
 * raised from one.
 *
 * Two new tables and nothing else: no existing row or column changes, and
 * nothing is written here by the migration.
 *
 *  - `attachment_readings`: one row per attachment, written by a queued job
 *    (never inside a web request). `summary` is what the model said it saw,
 *    `extracted_text` the words it read off the file (trimmed), and the triage
 *    (`category`, `subject`, `confidence`) is what decides whether a how-to
 *    from the property's knowledge base is offered, or a hand-off and a
 *    prepared ticket. `is_live` says whether a model actually looked: a row
 *    written by a provider that cannot see says so in `error`, never in
 *    `summary`. `ticket_draft` is a draft only; no task exists until a
 *    person creates one.
 *  - `attachment_tasks`: the ticket created from an attachment, one per
 *    attachment, so a second click offers the one that exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachment_readings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('message_attachment_id')->unique()->constrained('message_attachments')->cascadeOnDelete();
            $table->foreignUlid('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('message_id')->nullable()->constrained()->cascadeOnDelete();

            // pending | read | not_read | failed
            $table->string('status', 16)->default('pending');
            // guest | staff
            $table->string('origin', 16);

            $table->text('summary')->nullable();
            $table->text('extracted_text')->nullable();
            // usage_question | damage | missing_item | cleanliness | document | other
            $table->string('category', 32)->nullable();
            $table->string('subject', 120)->nullable();
            $table->json('keywords')->nullable();
            $table->decimal('confidence', 4, 3)->nullable();

            $table->string('provider', 32)->nullable();
            $table->boolean('is_live')->default(false);

            // The how-to the agent was pointed at, for a usage question.
            $table->foreignUlid('knowledge_entry_id')->nullable()->constrained('property_knowledge_entries')->nullOnDelete();
            $table->string('knowledge_topic')->nullable();

            $table->json('ticket_draft')->nullable();
            $table->text('error')->nullable();

            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('read_at')->nullable();
            // When the triage acted (hand-off, suggestion), so a re-read does not act twice.
            $table->timestampTz('triaged_at')->nullable();
            $table->foreignUlid('requested_by_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestampsTz();

            $table->index(['organization_id', 'conversation_id']);
            $table->index(['organization_id', 'message_id']);
        });

        Schema::create('attachment_tasks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('message_attachment_id')->unique()->constrained('message_attachments')->cascadeOnDelete();
            $table->foreignUlid('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('task_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['organization_id', 'conversation_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachment_tasks');
        Schema::dropIfExists('attachment_readings');
    }
};
