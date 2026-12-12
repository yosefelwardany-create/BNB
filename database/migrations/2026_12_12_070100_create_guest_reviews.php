<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The host's review of a guest, written in the guest's chat after an Airbnb
 * stay.
 *
 * One new table and one new index; nothing else changes and no row is
 * written. A stay has at most one (`reservation_id` is unique), so the same
 * review can never be posted twice, whoever clicks.
 *
 *  - `channel_review_id` is the Channex review object the host's review is
 *    posted to (`POST /reviews/:id/guest_review`). Null until Channex has
 *    sent one for this stay.
 *  - `status`: draft | posting | posted | failed. Posted only once the
 *    channel said yes, or a person said they posted it on Airbnb themselves
 *    (`posted_via` by_hand).
 *  - `scores` are the three Airbnb asks the host for, 1 to 5.
 *
 * `reviews.reservation_id` gains an index: whether a stay already has a
 * review from Airbnb is asked of every guest chat that might be pending one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guest_reviews', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('reservation_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignUlid('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('channel_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel_review_id', 191)->nullable();

            $table->jsonb('scores')->nullable();
            $table->text('public_review')->nullable();
            $table->text('private_note')->nullable();
            $table->boolean('recommend')->nullable();
            $table->boolean('drafted_by_agent')->default(false);

            $table->string('status', 16)->default('draft');
            // channex | by_hand
            $table->string('posted_via', 16)->nullable();
            $table->string('error', 500)->nullable();

            $table->foreignUlid('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('posted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('posting_started_at')->nullable();
            $table->timestampTz('posted_at')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'status']);
        });

        Schema::table('reviews', function (Blueprint $table): void {
            $table->index('reservation_id');
        });
    }

    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table): void {
            $table->dropIndex(['reservation_id']);
        });

        Schema::dropIfExists('guest_reviews');
    }
};
