<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the phone was held for a reference photo, in degrees, so that the next
 * photo can be guided to the same angle. Unknown for photos taken before this
 * and on phones without the sensors.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_references', function (Blueprint $table): void {
            $table->float('pitch')->nullable();   // camera up (+) or down (-) from level
            $table->float('roll')->nullable();    // turned clockwise (+) from upright
            $table->float('heading')->nullable(); // compass, clockwise from magnetic north
        });
    }

    public function down(): void
    {
        Schema::table('photo_references', function (Blueprint $table): void {
            $table->dropColumn(['pitch', 'roll', 'heading']);
        });
    }
};
