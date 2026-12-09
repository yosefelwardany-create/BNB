<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reservation adjustments: what staff propose, what the guest asks for, and
 * what the booking became each time it changed.
 *
 * Three new tables; nothing existing changes and no row is touched.
 *
 * - `reservation_adjustments`: a change staff work out in Habitat (new dates,
 *   guests or price) and then place on Airbnb themselves. Airbnb sends the
 *   request to the guest; Habitat records the proposal and what came of it.
 * - `reservation_alteration_requests`: a guest's own change request, from
 *   Channex's `alteration_request` webhook or live feed, answered (accept or
 *   decline) only by a person.
 * - `reservation_revisions`: the booking's history. The importer updates a
 *   booking in place, so each modification Channex sends is written here
 *   first, with the values before and after, and a booking's earlier
 *   revisions are read back from Channex when its screen opens.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservation_adjustments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('reservation_id')->constrained()->cascadeOnDelete();
            // draft → proposed → guest_notified → accepted | declined; any open
            // one → cancelled.
            $table->string('status', 24)->default('draft');
            $table->char('currency', 3);

            // The booking as it stood when the adjustment was worked out.
            $table->date('before_check_in');
            $table->date('before_check_out');
            $table->unsignedSmallInteger('before_guests')->nullable();
            $table->bigInteger('before_total');
            $table->bigInteger('before_nightly_rate')->nullable();

            // What staff propose. Minor units, as everywhere.
            $table->date('proposed_check_in');
            $table->date('proposed_check_out');
            $table->unsignedSmallInteger('proposed_guests')->nullable();
            $table->bigInteger('proposed_total');
            $table->bigInteger('proposed_nightly_rate');
            // Cleaning, fees and taxes carried over unchanged.
            $table->bigInteger('extras')->default(0);
            // kept_rate | total | nightly_rate: what the new price was worked out from.
            $table->string('price_basis', 16);

            $table->text('note')->nullable();
            $table->foreignUlid('created_by_id')->nullable()->constrained('users')->nullOnDelete();

            // The courtesy message in the guest's thread, sent only after a
            // person confirmed it.
            $table->foreignUlid('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->foreignUlid('message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->timestampTz('notified_at')->nullable();
            $table->foreignUlid('notified_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('last_error', 500)->nullable();

            $table->timestampTz('resolved_at')->nullable();
            $table->foreignUlid('resolved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['reservation_id', 'status']);
        });

        Schema::create('reservation_alteration_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('channel_account_id')->nullable()->constrained('channel_accounts')->nullOnDelete();
            $table->foreignUlid('reservation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();

            // Channex's live-feed event: what `live_feed/{id}/resolve` takes.
            $table->string('live_feed_event_id', 191)->nullable();
            // Airbnb's own id for the alteration, from the event's payload.
            $table->string('external_alteration_id', 191)->nullable();
            $table->string('external_booking_id', 191)->nullable();

            // pending → accepted | declined | cancelled.
            $table->string('status', 16)->default('pending');
            $table->char('currency', 3)->nullable();

            // The booking as it stood when the request arrived.
            $table->date('current_check_in')->nullable();
            $table->date('current_check_out')->nullable();
            $table->unsignedSmallInteger('current_guests')->nullable();
            $table->bigInteger('current_total')->nullable();

            // What the guest asked for.
            $table->date('requested_check_in')->nullable();
            $table->date('requested_check_out')->nullable();
            $table->unsignedSmallInteger('requested_guests')->nullable();
            $table->bigInteger('requested_total')->nullable();
            $table->bigInteger('requested_nightly_rate')->nullable();

            $table->timestampTz('received_at')->nullable();
            // Arrived before go-live: shown, never notified.
            $table->boolean('is_history')->default(false);
            $table->timestampTz('notified_at')->nullable();

            $table->timestampTz('resolved_at')->nullable();
            $table->foreignUlid('resolved_by_id')->nullable()->constrained('users')->nullOnDelete();
            // habitat: answered here; channel: answered on Airbnb or in Channex.
            $table->string('resolution_source', 16)->nullable();
            $table->string('last_error', 500)->nullable();
            // The event without the guest's contact details.
            $table->json('payload')->nullable();
            $table->timestampsTz();

            $table->unique(['channel_account_id', 'live_feed_event_id']);
            $table->index(['channel_account_id', 'external_alteration_id']);
            $table->index(['reservation_id', 'status']);
        });

        Schema::create('reservation_revisions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('reservation_id')->constrained()->cascadeOnDelete();
            // channex, or another channel's key.
            $table->string('source', 24);
            // The channel's revision id (Channex's booking revision), or a
            // fingerprint of the values where the channel gives none.
            $table->string('external_revision_id', 191);
            $table->string('external_booking_id', 191)->nullable();
            // booked | modified | cancelled
            $table->string('kind', 16);
            $table->timestampTz('changed_at')->nullable();
            $table->char('currency', 3);

            $table->date('old_check_in')->nullable();
            $table->date('old_check_out')->nullable();
            $table->unsignedSmallInteger('old_guests')->nullable();
            $table->bigInteger('old_total')->nullable();
            $table->bigInteger('old_nightly_rate')->nullable();

            $table->date('new_check_in')->nullable();
            $table->date('new_check_out')->nullable();
            $table->unsignedSmallInteger('new_guests')->nullable();
            $table->bigInteger('new_total')->nullable();
            $table->bigInteger('new_nightly_rate')->nullable();
            // The channel's payout after the change, where it said.
            $table->bigInteger('payout')->nullable();

            // Who or what changed it, in words.
            $table->string('changed_by', 191)->nullable();
            $table->foreignUlid('adjustment_id')->nullable()->constrained('reservation_adjustments')->nullOnDelete();
            $table->foreignUlid('alteration_request_id')->nullable()->constrained('reservation_alteration_requests')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['reservation_id', 'source', 'external_revision_id']);
            $table->index(['reservation_id', 'changed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_revisions');
        Schema::dropIfExists('reservation_alteration_requests');
        Schema::dropIfExists('reservation_adjustments');
    }
};
