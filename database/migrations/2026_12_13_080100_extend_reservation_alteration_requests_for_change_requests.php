<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Change requests: one table for every request to change a booking.
 *
 * `reservation_alteration_requests` held only the guest's own Airbnb change
 * requests, as Channex relays them. It now also holds the ones staff log from
 * a thread for any booking (an early check-in, a late check-out, more guests,
 * new dates or a price), told apart by `origin`.
 *
 * Additive only: new nullable columns, or columns whose default describes
 * every existing row exactly (`origin` = channex, which is where every row so
 * far came from), and one index. No row is touched and nothing is answered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservation_alteration_requests', function (Blueprint $table): void {
            // channex: the guest's request, relayed by Channex; staff: logged
            // by a person from a thread.
            $table->string('origin', 16)->default('channex');
            // date_change | extension | shorter_stay | early_check_in |
            // late_check_out | guest_count | price. Null: worked out from the
            // dates and guests.
            $table->string('kind', 24)->nullable();

            // Arrival and departure times, for an early check-in or a late
            // check-out. Null: the booking's (or the property's) usual time.
            $table->time('current_check_in_time')->nullable();
            $table->time('current_check_out_time')->nullable();
            $table->time('requested_check_in_time')->nullable();
            $table->time('requested_check_out_time')->nullable();

            // What the channel pays out before and after, where known.
            $table->bigInteger('current_payout')->nullable();
            $table->bigInteger('requested_payout')->nullable();
            // Where the requested total came from: channel (the channel's own
            // figure), staff (typed by a person), estimated (worked out here
            // at the booked nightly rate) or unchanged.
            $table->string('price_source', 16)->nullable();

            // What the guest said, in their words, as staff logged it.
            $table->text('guest_note')->nullable();
            $table->foreignUlid('created_by_id')->nullable()->constrained('users')->nullOnDelete();

            // When the booking actually became what was asked: at once for a
            // booking Habitat owns, when the channel's updated booking arrives
            // for an Airbnb one.
            $table->timestampTz('applied_at')->nullable();
            // The channel's own answer to the decision, or its refusal.
            $table->text('channel_answer')->nullable();
            // What applying it did besides the booking: the cleaning moved or
            // flagged, the revision written.
            $table->json('metadata')->nullable();

            $table->index(['organization_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('reservation_alteration_requests', function (Blueprint $table): void {
            $table->dropIndex(['organization_id', 'status']);
            $table->dropConstrainedForeignId('created_by_id');
            $table->dropColumn([
                'origin',
                'kind',
                'current_check_in_time',
                'current_check_out_time',
                'requested_check_in_time',
                'requested_check_out_time',
                'current_payout',
                'requested_payout',
                'price_source',
                'guest_note',
                'applied_at',
                'channel_answer',
                'metadata',
            ]);
        });
    }
};
