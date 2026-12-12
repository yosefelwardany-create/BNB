<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A listing's own Airbnb booking link, as staff typed it.
 *
 * Additive only: one nullable column, no backfill. Null means "none typed",
 * and the inbox and the listings panel then offer the link worked out from
 * the Airbnb listing id the channel gave, when there is one, labelled as
 * derived. Nothing existing changes until somebody saves a link.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table): void {
            $table->string('airbnb_booking_url', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table): void {
            $table->dropColumn('airbnb_booking_url');
        });
    }
};
