<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Operations board the property agents run (round 11).
 *
 * Additive only: three nullable columns on tasks and three new tables. No row
 * is touched, and an existing task reads exactly as before: no labels, not
 * removed, no agent responsible for it, no history.
 *
 *  - `tasks.labels`: short free-text labels ("plumbing", "overdue").
 *  - `tasks.removed_at` / `removed_by`: a card taken off the board by a person
 *    or a bot. Not cancellation, and not a soft delete: the work is hidden
 *    everywhere, and one click brings it back as it was.
 *  - `task_agents`: which property's agent is responsible for a card. An agent
 *    is identified by its property, the way the Agents screen identifies it.
 *  - `task_changes`: every change a bot or a person made through the board,
 *    with the reason, what it was before and after, and where it came from,
 *    so each one can be checked and undone.
 *  - `task_bot_messages`: one person's chat with one agent about one card.
 *    Private to that person, and never sent anywhere.
 *
 * Whether the bots may change the board at all is an organization setting
 * (`organizations.settings.operations.bots_enabled`, on unless switched off),
 * so it needs no column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->jsonb('labels')->nullable();
            $table->timestampTz('removed_at')->nullable();
            // {type: agent|user, id, name}: who took it off, as they were
            // called at the time.
            $table->jsonb('removed_by')->nullable();

            $table->index(['organization_id', 'removed_at'], 'tasks_org_removed_at_index');
        });

        Schema::create('task_agents', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            // The agent, by the property it belongs to.
            $table->foreignUlid('property_id')->constrained('properties')->cascadeOnDelete();
            $table->timestampsTz();

            $table->unique(['task_id', 'property_id']);
            $table->index(['organization_id', 'property_id']);
        });

        Schema::create('task_changes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();

            // agent | user | system. The id is the agent's property or the
            // person; the name is kept as it was, so history still reads
            // right after a bot or a person is renamed or leaves.
            $table->string('actor_type', 16);
            $table->string('actor_id', 64)->nullable();
            $table->string('actor_name')->nullable();

            // created | removed | restored | moved | labels_changed |
            // deadline_set | deadline_changed | deadline_cleared | updated | undone
            $table->string('action', 32);
            // Which bot rule made the change (problem_report, guest_request,
            // ...); null for people.
            $table->string('rule', 48)->nullable();
            $table->string('summary', 500);
            $table->text('reason')->nullable();
            $table->jsonb('before')->nullable();
            $table->jsonb('after')->nullable();
            // What an undo needs that is not worth showing: the labels a
            // change added and removed, the work stamps a move replaced.
            $table->jsonb('meta')->nullable();

            // Where it came from: a guest message, a conversation, a booking
            // or another card, with the app link to open it.
            $table->string('source_type', 24)->nullable();
            $table->string('source_id', 64)->nullable();
            $table->string('source_label')->nullable();
            $table->string('source_url', 500)->nullable();

            $table->ulid('undoes_change_id')->nullable();
            $table->timestampTz('undone_at')->nullable();
            $table->foreignUlid('undone_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['organization_id', 'task_id', 'created_at']);
            $table->index(['organization_id', 'created_at']);
        });

        Schema::create('task_bot_messages', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            // The agent asked, by its property.
            $table->foreignUlid('property_id')->constrained('properties')->cascadeOnDelete();
            $table->string('role', 16);             // user | assistant
            $table->text('content');
            $table->string('answered_from', 8)->nullable();   // ai | card
            $table->timestampsTz();

            $table->index(['task_id', 'user_id', 'property_id', 'created_at'], 'task_bot_messages_thread_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_bot_messages');
        Schema::dropIfExists('task_changes');
        Schema::dropIfExists('task_agents');

        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropIndex('tasks_org_removed_at_index');
            $table->dropColumn(['labels', 'removed_at', 'removed_by']);
        });
    }
};
