<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A turned-down learning, revised by a person and saved.
 *
 * Additive only: one nullable column and its index. The revision is a proposal
 * row of its own, so the turned-down one keeps its text, its fingerprint and
 * the reason it was turned down (and the review still never proposes that text
 * again); this column on the revision points back at it. Every existing row
 * reads exactly as before: null, not a revision.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_learning_proposals', function (Blueprint $table): void {
            $table->foreignUlid('revised_from_id')->nullable()
                ->constrained('agent_learning_proposals')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('agent_learning_proposals', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('revised_from_id');
        });
    }
};
