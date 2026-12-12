<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Indexes for the dashboard's status cards. Additive only: no column, no row.
 *
 *  - `reviews`: guest reviews nobody has answered yet, per property. The
 *    "Reviews waiting for a reply" card counts them on every dashboard load,
 *    and the only indexes on the table are for listing by date and status,
 *    so the count read every review the account ever received. A partial
 *    index holds only the unanswered ones, which is the short list.
 *  - `channel_listings`: mappings that keep failing, per account. The
 *    "Channel sync problems" card asks for them on every load.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "CREATE INDEX IF NOT EXISTS reviews_awaiting_response_index ON reviews (organization_id, property_id) WHERE response IS NULL AND direction = 'guest_to_host'",
        );

        DB::statement(
            'CREATE INDEX IF NOT EXISTS channel_listings_failing_index ON channel_listings (organization_id, consecutive_failures) WHERE consecutive_failures > 0',
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS channel_listings_failing_index');
        DB::statement('DROP INDEX IF EXISTS reviews_awaiting_response_index');
    }
};
