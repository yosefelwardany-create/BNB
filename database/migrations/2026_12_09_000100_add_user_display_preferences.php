<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How each person likes dates and times written: "Tuesday, November 19, 2026"
 * or 19/11/2026, a 12 or 24 hour clock.
 *
 * Additive: one nullable column. Null means the style everybody sees today,
 * so nobody's screen changes until they pick something else.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->jsonb('display_preferences')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('display_preferences');
        });
    }
};
