<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A colour a person gives a property or one of its rooms ("the grey room",
 * "the dark green one"), so it is found at a glance in the inbox, the
 * calendar and the lists. Additive and nullable: no colour is the default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->string('color', 7)->nullable();
        });

        Schema::table('listings', function (Blueprint $table): void {
            $table->string('color', 7)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table): void {
            $table->dropColumn('color');
        });

        Schema::table('properties', function (Blueprint $table): void {
            $table->dropColumn('color');
        });
    }
};
