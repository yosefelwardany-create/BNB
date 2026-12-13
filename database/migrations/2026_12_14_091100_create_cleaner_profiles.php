<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a host keeps about each cleaner beyond their login.
 *
 * A cleaner's login is an ordinary user with a membership holding the
 * `cleaner` role; this is the host's own record of them in one account: a
 * phone number, notes, and an optional pay rate. The pay rate is host data
 * and never reaches anything a cleaner reads.
 *
 * Additive only. `invitation_email` and `pending_assignments` exist because a
 * cleaner invited by link has no user yet: the profile waits under the email
 * the invitation went to and is claimed, with the properties the host chose,
 * when they accept.
 *
 * The second index serves "which properties does each cleaner cover", read
 * on the Cleaners screen for every cleaner at once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cleaner_profiles', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();

            // Lower-cased; set while the cleaner has only been invited.
            $table->string('invitation_email')->nullable();

            $table->string('phone', 40)->nullable();
            $table->text('notes')->nullable();

            // Minor units of `pay_rate_currency`; `per_hour` or `per_turnover`.
            $table->bigInteger('pay_rate_amount')->nullable();
            $table->char('pay_rate_currency', 3)->nullable();
            $table->string('pay_rate_unit', 16)->nullable();

            // [{property_id, rank}] chosen before an invited cleaner joined.
            $table->jsonb('pending_assignments')->nullable();

            $table->timestamps();

            $table->unique(['organization_id', 'user_id']);
            $table->index(['organization_id', 'invitation_email']);
        });

        Schema::table('property_helpers', function (Blueprint $table): void {
            $table->index(['organization_id', 'role', 'user_id'], 'property_helpers_role_user_index');
        });
    }

    public function down(): void
    {
        Schema::table('property_helpers', function (Blueprint $table): void {
            $table->dropIndex('property_helpers_role_user_index');
        });

        Schema::dropIfExists('cleaner_profiles');
    }
};
