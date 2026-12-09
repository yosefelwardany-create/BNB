<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suggested replies, what a person did with them, and what the agent kept.
 *
 * Three new tables and nothing else. No row is written here and no existing
 * column changes, so every property behaves exactly as before until a guest
 * message after its go-live is held or handed over.
 *
 *  - `reply_suggestions`: the three replies the agent offered for one guest
 *    message. One row per message, enforced by a unique index, so a hand-off
 *    flagged twice or a job retried does not ask the model twice.
 *  - `reply_suggestion_interactions`: what a person sent after seeing them,
 *    written only once the send has succeeded or failed.
 *  - `agent_reply_examples`: "a guest asked this, staff answered that",
 *    scrubbed of guest details, which the agent reads as an example for
 *    similar questions. Kept apart from the knowledge base on purpose: that
 *    belongs to staff and is never written to automatically.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reply_suggestions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('guest_message_id')->unique()->constrained('messages')->cascadeOnDelete();

            // pending | ready | failed | used | dismissed
            $table->string('status', 16)->default('pending');
            // held | failed | handed_off: why a person was asked to answer.
            $table->string('trigger', 16);
            // Three texts, once ready.
            $table->jsonb('options')->nullable();
            $table->string('provider', 40)->nullable();
            $table->boolean('is_simulated')->default(false);
            $table->text('error')->nullable();

            // How many times it has been asked for, so a regenerate button
            // cannot become a loop that spends money.
            $table->unsignedSmallInteger('attempts')->default(0);
            // When a worker took it, so two workers cannot both ask the model.
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('generated_at')->nullable();
            $table->timestampTz('used_at')->nullable();
            $table->foreignUlid('dismissed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('dismissed_at')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'conversation_id', 'created_at']);
        });

        Schema::create('reply_suggestion_interactions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('reply_suggestion_id')->constrained()->cascadeOnDelete();
            // The guest's message is referenced, not copied.
            $table->foreignUlid('guest_message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->foreignUlid('sent_message_id')->nullable()->constrained('messages')->nullOnDelete();

            // The three as they were offered, so the record still says what
            // was on screen after a regenerate replaces them.
            $table->jsonb('options');
            // Null when the person wrote their own after seeing them.
            $table->unsignedSmallInteger('picked_index')->nullable();
            $table->text('final_text');
            // Against the picked option; both null when nothing was picked.
            $table->boolean('edited')->nullable();
            $table->unsignedInteger('edit_distance')->nullable();

            // sent | simulated | failed
            $table->string('outcome', 16);
            $table->text('outcome_reason')->nullable();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampsTz();

            $table->index(['organization_id', 'property_id', 'created_at']);
        });

        Schema::create('agent_reply_examples', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('interaction_id')->nullable()->unique()
                ->constrained('reply_suggestion_interactions')->nullOnDelete();

            // Scrubbed of names, contact details, booking references and codes.
            $table->text('guest_text');
            $table->text('staff_text');
            // What makes two questions "similar": the inbox's topic words and
            // the question's own keywords, worked out once when it is learned.
            $table->jsonb('topics');
            $table->jsonb('keywords');

            $table->foreignUlid('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['organization_id', 'property_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_reply_examples');
        Schema::dropIfExists('reply_suggestion_interactions');
        Schema::dropIfExists('reply_suggestions');
    }
};
