<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a guest parks, written once per property.
 *
 * One nullable column and nothing else: no row is touched, and a property
 * without it reads exactly as before. It fills the `{{ parking }}` variable in
 * snippets and scheduled stay messages; with nothing written here the
 * variable is reported as not filled rather than sent empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->text('parking_instructions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->dropColumn('parking_instructions');
        });
    }
};
