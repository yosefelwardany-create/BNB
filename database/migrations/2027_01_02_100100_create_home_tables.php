<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Habitat Home: one private conversation per person, account and day, and the
 * changes previewed and confirmed from it.
 *
 * New tables and nothing else: no existing table, column or row is touched,
 * and taking them away again loses only what was said on Home.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One day of one person's conversation in one account. The day is the
        // account's own (its timezone is kept beside it), and the unique key
        // is what stops two tabs at midnight from making it twice.
        Schema::create('home_days', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('day');
            $table->string('timezone', 64);
            // {mode, property_ids, record}: who the next message is for.
            $table->jsonb('focus')->nullable();
            $table->timestampTz('last_seen_at')->nullable();
            // What needed a person at the last visit, to say what changed since.
            $table->jsonb('seen')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'user_id', 'day']);
        });

        Schema::create('home_entries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            // The order things were said in. Ids made in the same millisecond
            // do not sort, and a group answers within one.
            $table->bigInteger('seq')->generatedAs()->always();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('home_day_id')->constrained('home_days')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            // operator | habitat | agent
            $table->string('role', 12);
            // habitat | agent | group
            $table->string('mode', 12);
            // The agent that answered; null for Habitat and the person.
            $table->foreignUlid('property_id')->nullable()->constrained()->nullOnDelete();
            // Every property it is about: what decides who may still read it.
            $table->jsonb('property_ids');
            // Names as they were: {author, property, properties: [...]}.
            $table->jsonb('names');
            $table->text('body')->nullable();
            // What to show. Guest words and photos are kept as ids and read
            // again behind the permission that guards them now.
            $table->jsonb('blocks');
            // Permissions this entry was written under; without one of them
            // it is no longer shown.
            $table->jsonb('requires');
            // pending | done | failed
            $table->string('status', 12)->default('done');
            $table->string('simulated', 255)->nullable();
            // One send is one entry, however often the browser retries it.
            $table->string('client_key', 64)->nullable();
            $table->foreignUlid('reply_to_id')->nullable();
            $table->foreignUlid('carried_from_id')->nullable();
            $table->foreignUlid('action_id')->nullable();
            // {tool, arguments, attention_key}: how to look again.
            $table->jsonb('origin')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'user_id', 'client_key']);
            $table->index(['home_day_id', 'seq']);
        });

        DB::statement("ALTER TABLE home_entries ADD CONSTRAINT home_entries_role_check CHECK (role IN ('operator', 'habitat', 'agent'))");
        DB::statement("ALTER TABLE home_entries ADD CONSTRAINT home_entries_mode_check CHECK (mode IN ('habitat', 'agent', 'group'))");
        DB::statement("ALTER TABLE home_entries ADD CONSTRAINT home_entries_status_check CHECK (status IN ('pending', 'done', 'failed'))");

        // What was being typed, per focus. Not tied to a day, so a draft
        // started at 23:59 is still there at 00:01, on any device.
        Schema::create('home_drafts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            // habitat | agent:{property} | group
            $table->string('scope_key', 40);
            $table->text('body');
            $table->timestampsTz();

            $table->unique(['organization_id', 'user_id', 'scope_key']);
        });

        // One change, from preview to result.
        Schema::create('home_actions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('home_day_id')->constrained('home_days')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('tool', 40);
            $table->jsonb('arguments');
            $table->string('title', 255);
            $table->text('effect');
            // setting | record | guest_message | channel
            $table->string('consequence', 16);
            // {confirm_label, reason_prompt, acknowledge, message_preview}
            $table->jsonb('options');
            $table->string('status', 16)->default('awaiting');
            $table->text('reason')->nullable();
            // The action this one undoes, or carries to other properties.
            $table->foreignUlid('parent_id')->nullable();
            $table->boolean('is_undo')->default(false);
            $table->timestampTz('expires_at');
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'user_id', 'created_at']);
        });

        DB::statement("ALTER TABLE home_actions ADD CONSTRAINT home_actions_status_check CHECK (status IN ('awaiting', 'running', 'succeeded', 'partial', 'failed', 'unconfirmed', 'cancelled', 'expired'))");
        DB::statement("ALTER TABLE home_actions ADD CONSTRAINT home_actions_consequence_check CHECK (consequence IN ('setting', 'record', 'guest_message', 'channel'))");

        // One property (or one record) of that change, each with its own
        // before, after and result.
        Schema::create('home_action_targets', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('home_action_id')->constrained('home_actions')->cascadeOnDelete();
            $table->foreignUlid('property_id')->nullable()->constrained()->nullOnDelete();
            $table->string('property_name', 255);
            $table->string('agent_name', 120)->nullable();
            $table->string('record_type', 40)->nullable();
            $table->string('record_id', 40)->nullable();
            $table->string('record_label', 255)->nullable();
            $table->string('status', 16);
            // {value, label}, as shown in the preview.
            $table->jsonb('before')->nullable();
            $table->jsonb('after')->nullable();
            $table->text('reason')->nullable();
            $table->jsonb('result')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestampsTz();

            $table->index(['home_action_id', 'position']);
        });

        DB::statement("ALTER TABLE home_action_targets ADD CONSTRAINT home_action_targets_status_check CHECK (status IN ('ready', 'already', 'ineligible', 'unavailable', 'pending', 'succeeded', 'failed', 'unconfirmed'))");

        // A table can only point at itself once its own key exists.
        Schema::table('home_entries', function (Blueprint $table): void {
            $table->foreign('reply_to_id')->references('id')->on('home_entries')->nullOnDelete();
            $table->foreign('carried_from_id')->references('id')->on('home_entries')->nullOnDelete();
            $table->foreign('action_id')->references('id')->on('home_actions')->nullOnDelete();
        });
        Schema::table('home_actions', function (Blueprint $table): void {
            $table->foreign('parent_id')->references('id')->on('home_actions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('home_action_targets');
        Schema::table('home_entries', function (Blueprint $table): void {
            $table->dropForeign(['action_id']);
        });
        Schema::dropIfExists('home_actions');
        Schema::dropIfExists('home_drafts');
        Schema::dropIfExists('home_entries');
        Schema::dropIfExists('home_days');
    }
};
