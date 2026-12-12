<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Named groups of agents, so "the Lisbon flats" is one click.
 *
 * A new table and nothing else. A group is a name and a list of properties,
 * kept per account: it selects agents on the Agents page and picks who else a
 * learning is shared with. It changes no setting by existing and nothing reads
 * it to decide what an agent does; every change made through a group is still
 * checked per property, as if each had been chosen by hand.
 *
 * No row is written here. "All agents" is not a row either: it is worked out
 * from whatever agents the person may see, so it can never go stale.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_groups', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            // Property ids. Kept as a list rather than a pivot: a group is a
            // shortcut for choosing, and a property archived or removed later
            // simply drops out when the list is read.
            $table->jsonb('property_ids');
            $table->foreignUlid('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('updated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['organization_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_groups');
    }
};
