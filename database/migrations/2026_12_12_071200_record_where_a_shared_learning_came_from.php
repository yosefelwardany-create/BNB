<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a knowledge entry came from, when a person shared it from another agent.
 *
 * Additive only: four nullable columns and an index. Every existing entry
 * reads exactly as before (null: written for this property itself). Nothing
 * here writes an entry; sharing happens only when a person presses the button,
 * and these columns say which property it was shared from, which entry, who
 * shared it and when, so the target's knowledge base can say so.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_knowledge_entries', function (Blueprint $table): void {
            $table->foreignUlid('shared_from_property_id')->nullable()->constrained('properties')->nullOnDelete();
            // Not a foreign key: the original may be edited or removed later,
            // and the copy stands on its own once it is written.
            $table->ulid('shared_from_entry_id')->nullable();
            $table->foreignUlid('shared_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('shared_at')->nullable();

            $table->index('shared_from_entry_id');
        });
    }

    public function down(): void
    {
        Schema::table('property_knowledge_entries', function (Blueprint $table): void {
            $table->dropIndex(['shared_from_entry_id']);
            $table->dropConstrainedForeignId('shared_from_property_id');
            $table->dropConstrainedForeignId('shared_by_id');
            $table->dropColumn(['shared_from_entry_id', 'shared_at']);
        });
    }
};
