<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The newest "What's New" release each person has put away (config/changelog.php).
 *
 * Additive: one nullable column. Null means nothing seen yet, so everybody is
 * shown the releases meant for them once, on their next visit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('last_seen_changelog_id', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('last_seen_changelog_id');
        });
    }
};
