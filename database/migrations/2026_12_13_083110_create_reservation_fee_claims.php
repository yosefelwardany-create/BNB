<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Extra fees and damage claims on a booking: a paid late checkout, an extra
 * guest, a pet, a broken lamp. Tracked, never charged: nothing here takes
 * money from a guest, and a claim on Airbnb is filed in Airbnb's Resolution
 * Center.
 *
 * Two new tables; nothing existing changes and no row is touched. Not
 * `reservation_charges`, which already holds the booking's price lines.
 *
 *  - `reservation_fee_claims`: one fee or claim, in minor units of its own
 *    currency, pending until somebody marks it paid or waives it (with why).
 *  - `reservation_fee_claim_evidence`: the photos and receipts behind it.
 *    Either a file uploaded here, kept on the private `attachments` disk, or
 *    a photo already in the guest's thread, pointed at rather than copied.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservation_fee_claims', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('reservation_id')->constrained()->cascadeOnDelete();

            // late_checkout | extra_guest | pet | damage | other
            $table->string('kind', 24);
            $table->string('description', 255);
            // Minor units, as everywhere, in the claim's own currency.
            $table->bigInteger('amount');
            $table->char('currency', 3);

            // pending | paid | waived
            $table->string('status', 16)->default('pending');
            $table->timestampTz('paid_at')->nullable();
            $table->string('waived_reason', 500)->nullable();
            $table->text('notes')->nullable();

            $table->foreignUlid('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('status_changed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('status_changed_at')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'reservation_id']);
            $table->index(['organization_id', 'status']);
        });

        Schema::create('reservation_fee_claim_evidence', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('fee_claim_id')->constrained('reservation_fee_claims')->cascadeOnDelete();

            // upload | thread
            $table->string('source', 16);
            // A photo from the guest's thread, pointed at, not copied.
            $table->foreignUlid('message_attachment_id')->nullable()->constrained('message_attachments')->nullOnDelete();

            // image | file
            $table->string('kind', 16);
            $table->string('name')->nullable();
            $table->string('mime_type', 127)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();

            // Where an upload is kept: the private attachments disk.
            $table->string('disk', 32)->nullable();
            $table->string('path', 512)->nullable();
            $table->string('thumbnail_path', 512)->nullable();

            $table->foreignUlid('added_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['organization_id', 'fee_claim_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_fee_claim_evidence');
        Schema::dropIfExists('reservation_fee_claims');
    }
};
