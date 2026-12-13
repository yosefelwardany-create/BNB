<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a cleaner flags from a turnover: a supply running low, and an issue,
 * damage or something a guest left behind.
 *
 * Additive only. Two new tables, and three nullable columns on task media so
 * a photo or video can say which report or supply flag it belongs to and a
 * retried upload can be recognised. No existing row changes.
 *
 *  - `turnover_supply_flags`: one item running low at a property, raised
 *    from a clean, open until somebody restocks it (or the cleaner withdraws
 *    a mistaken tap). At most one open flag per item per clean.
 *  - `turnover_reports`: an issue, damage or left-behind item, with the
 *    media in `task_photos` pointing back at it. `client_key` makes a retried
 *    report the same report.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('turnover_supply_flags', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('task_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();

            // toilet_paper | paper_towels | towels | bed_linen | dish_soap |
            // laundry_detergent | coffee | tea | trash_bags | shampoo_soap | other
            $table->string('item', 32);
            $table->string('note', 500)->nullable();

            $table->foreignUlid('flagged_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->foreignUlid('resolved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['organization_id', 'property_id', 'resolved_at']);
            $table->index(['task_id', 'item']);
        });

        Schema::create('turnover_reports', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('task_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('property_id')->constrained()->cascadeOnDelete();

            // issue | damage | left_behind
            $table->string('kind', 16);
            // minor | moderate | major | critical; null for a left-behind item.
            $table->string('severity', 16)->nullable();
            $table->string('summary', 280);
            $table->text('details')->nullable();
            $table->string('client_key', 64)->nullable();

            $table->foreignUlid('reported_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['task_id', 'client_key']);
            $table->index(['organization_id', 'property_id', 'created_at']);
        });

        Schema::table('task_photos', function (Blueprint $table): void {
            $table->foreignUlid('turnover_report_id')->nullable()->constrained('turnover_reports')->nullOnDelete();
            $table->foreignUlid('supply_flag_id')->nullable()->constrained('turnover_supply_flags')->nullOnDelete();
            // The phone's own name for one upload, so a retry is recognised.
            $table->string('client_key', 64)->nullable();

            $table->index('turnover_report_id');
            $table->unique(['task_id', 'client_key']);
        });
    }

    public function down(): void
    {
        Schema::table('task_photos', function (Blueprint $table): void {
            $table->dropUnique(['task_id', 'client_key']);
            $table->dropIndex(['turnover_report_id']);
            $table->dropConstrainedForeignId('turnover_report_id');
            $table->dropConstrainedForeignId('supply_flag_id');
            $table->dropColumn('client_key');
        });

        Schema::dropIfExists('turnover_reports');
        Schema::dropIfExists('turnover_supply_flags');
    }
};
