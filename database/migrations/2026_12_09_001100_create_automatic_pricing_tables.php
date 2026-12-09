<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Manage > Pricing: a pricing mode and a minimum nightly price per property,
 * the nights automatic pricing has adjusted, and the log of every change it
 * made.
 *
 * Three new tables; nothing existing changes and no row is written here. A
 * property with no settings row is Off with no minimum, which prices every
 * night exactly as before this migration. Nothing in a migration or a seeder
 * ever turns a property's pricing on: only a person, through the preview and
 * confirm on the Pricing page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_pricing_settings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->unique()->constrained()->cascadeOnDelete();
            // off | suggest | automatic. Off unless a person chose otherwise.
            $table->string('mode', 16)->default('off');
            // The currency the two amounts below are in: the property's when saved.
            $table->char('currency', 3);
            // Minor units. Null means no minimum, which is today's behaviour.
            $table->unsignedBigInteger('minimum_nightly_rate')->nullable();
            $table->unsignedBigInteger('fixed_costs_per_night')->nullable();
            // Which strategies are on and their parameters.
            $table->jsonb('strategies')->nullable();
            // Who switched Automatic on, and when.
            $table->timestampTz('activated_at')->nullable();
            $table->foreignUlid('activated_by_id')->nullable()->constrained('users')->nullOnDelete();
            // The property-local date of the last midnight recompute, which is
            // what keeps the scheduled run to once a day.
            $table->date('last_midnight_run_on')->nullable();
            $table->timestampTz('last_run_at')->nullable();
            $table->foreignUlid('updated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['organization_id', 'mode']);
        });

        DB::statement(
            "ALTER TABLE property_pricing_settings ADD CONSTRAINT property_pricing_settings_mode_check CHECK (mode IN ('off', 'suggest', 'automatic'))",
        );

        Schema::create('automatic_night_rates', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('listing_id')->constrained()->cascadeOnDelete();
            $table->date('night');
            // Signed basis points on the rule-priced rate: -500 is 5% lower.
            $table->integer('adjustment_basis_points')->default(0);
            // What made up the adjustment, for the explanation on the night.
            $table->jsonb('strategies')->nullable();
            // A night somebody reverted: automation leaves it alone.
            $table->boolean('is_held')->default(false);
            $table->string('run_id', 26)->nullable();
            $table->timestampsTz();

            $table->unique(['listing_id', 'night']);
            $table->index(['property_id', 'night']);
        });

        Schema::create('automatic_pricing_changes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('listing_id')->constrained()->cascadeOnDelete();
            $table->date('night');
            // automatic | revert | switched_off
            $table->string('kind', 16);
            // midnight | booking | activation | revert | switched_off
            $table->string('trigger', 16)->nullable();
            $table->char('currency', 3);
            $table->bigInteger('old_rate');
            $table->bigInteger('new_rate');
            $table->integer('old_basis_points')->default(0);
            $table->integer('new_basis_points')->default(0);
            $table->string('reason', 255)->nullable();
            $table->jsonb('strategies')->nullable();
            $table->string('run_id', 26)->nullable();
            $table->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->ulid('reverts_change_id')->nullable();
            $table->timestampTz('reverted_at')->nullable();
            $table->foreignUlid('reverted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['property_id', 'created_at']);
            $table->index(['listing_id', 'night']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automatic_pricing_changes');
        Schema::dropIfExists('automatic_night_rates');
        Schema::dropIfExists('property_pricing_settings');
    }
};
