<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reviews read from a channel, replies posted back to it, and the bot's
 * part in answering them.
 *
 * Additive only. New nullable columns on `reviews`, and two new tables whose
 * absence of a row means what every property does today: every property is
 * shown, and nobody's reviews are answered by the bot.
 *
 * On `reviews`:
 *
 *  - `channel_account_id`: the connection the review was read through, which
 *    is the one a reply is posted through.
 *  - `ota`: the site the guest booked on when the connection is a channel
 *    manager ("airbnb", "booking.com"), so the screen can name it.
 *  - `rating_value`: the score exactly as the channel gave it. `rating` is a
 *    whole number and Booking.com scores 8.8; rounding that to 9 would let it
 *    past the "9 out of 10" bar the bot checks.
 *  - `hidden_on_channel`: Airbnb keeps a guest's review hidden until the host
 *    has reviewed the guest. Not our `hidden` status, which only suppresses a
 *    review here.
 *  - `reply_status`, `reply_error`, `reply_posted_at`: where a reply stands on
 *    the channel — posting, posted, failed (with the channel's reason) or
 *    saved here only, for a channel that takes no replies.
 *  - `reply_action_id`: the bot's draft or reply for this review, if any.
 *  - `auto_reply_considered_at`: when the bot looked at it, so it looks once.
 *
 * `review_reply_settings` holds a property's choice of Off, Draft for
 * approval or Automatic. No row is Off, and nothing here writes one.
 *
 * `review_preferences` holds which properties an account looks at on the
 * Reviews screen. No row is every property.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table): void {
            $table->foreignUlid('channel_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ota', 48)->nullable();
            $table->decimal('rating_value', 6, 2)->nullable();
            $table->boolean('hidden_on_channel')->default(false);
            $table->string('reply_status', 16)->nullable();
            $table->string('reply_error', 500)->nullable();
            $table->timestampTz('reply_posted_at')->nullable();
            $table->foreignUlid('reply_action_id')->nullable()->constrained('agent_actions')->nullOnDelete();
            $table->timestampTz('auto_reply_considered_at')->nullable();

            $table->index(['organization_id', 'channel_account_id']);
        });

        Schema::create('review_reply_settings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();

            // off | draft | automatic. Off is the default and what a missing
            // row means.
            $table->string('mode', 16)->default('off');

            // When a person last chose Draft or Automatic. Only reviews left
            // from then on are answered: switching it on is not a request to
            // answer a property's whole history.
            $table->timestampTz('mode_since')->nullable();
            $table->foreignUlid('updated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['organization_id', 'property_id']);
        });

        Schema::create('review_preferences', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();

            // The properties chosen under "Which properties". Null or empty is
            // every property.
            $table->jsonb('property_ids')->nullable();
            $table->foreignUlid('updated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique('organization_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_preferences');
        Schema::dropIfExists('review_reply_settings');

        Schema::table('reviews', function (Blueprint $table): void {
            $table->dropIndex(['organization_id', 'channel_account_id']);
            $table->dropConstrainedForeignId('reply_action_id');
            $table->dropConstrainedForeignId('channel_account_id');
            $table->dropColumn([
                'ota', 'rating_value', 'hidden_on_channel', 'reply_status', 'reply_error',
                'reply_posted_at', 'auto_reply_considered_at',
            ]);
        });
    }
};
