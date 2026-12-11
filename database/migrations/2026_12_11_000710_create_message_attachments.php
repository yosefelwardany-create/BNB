<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Photos and files on messages: a guest's, brought in from the channel, and
 * the ones staff attach to a reply or a note.
 *
 * One new table and nothing else. No row is written here and no existing
 * column changes: messages imported before this keep their
 * `Attachment: <link>` lines, which the API reads as attachments without
 * touching the stored words.
 *
 *  - `message_id` is null while a person's upload waits in the composer; the
 *    send links it. One never sent is removed after a day
 *    (`messages:prune-attachment-uploads`).
 *  - `disk` and `path` are where a copy is kept: on the private `attachments`
 *    disk, under a random key. A guest's file from the channel has none until
 *    somebody first opens it, and then the copy is kept.
 *  - `external_reference` is the channel's own link to a guest's file. It is
 *    read with the connection's key and never sent to a browser.
 *  - `external_id` and `external_message_id` are the channel's ids for a file
 *    sent from here, so its copy coming back on the next pull is known.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_attachments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('message_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUlid('uploaded_by_id')->nullable()->constrained('users')->nullOnDelete();

            // channel | upload
            $table->string('source', 16);
            // image | file | unknown (a channel's file not yet opened)
            $table->string('kind', 16);
            $table->string('name')->nullable();
            $table->string('mime_type', 127)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedSmallInteger('position')->default(0);

            $table->string('disk', 32)->nullable();
            $table->string('path', 512)->nullable();
            $table->string('thumbnail_path', 512)->nullable();
            $table->timestampTz('fetched_at')->nullable();

            $table->text('external_reference')->nullable();
            $table->string('external_id')->nullable();
            $table->string('external_message_id')->nullable();
            // Why a file sent from here did not reach the guest.
            $table->text('failure_reason')->nullable();

            $table->timestampsTz();

            $table->index(['organization_id', 'message_id', 'position']);
            $table->index(['organization_id', 'conversation_id', 'message_id']);
            $table->index('external_message_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_attachments');
    }
};
