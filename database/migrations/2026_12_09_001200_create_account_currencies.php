<?php

declare(strict_types=1);

use App\Support\Money\IsoCurrencies;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The currencies an account works in, where its exchange rates come from, and
 * the rates staff set by hand.
 *
 * Three new tables; nothing existing changes. `exchange_rates` stays the
 * platform-wide table of dated rates it always was: the daily fetch writes
 * into it, with its source and the rate's own date, and the accounting reads
 * it exactly as before.
 *
 *  - `organization_currencies`: the list an account offers (Settings >
 *    Currencies, and the calendar's "Show prices in"). Every existing account
 *    starts with CAD and USD, plus its own base currency and every currency a
 *    property or listing of its is priced in, so nothing it already uses is
 *    missing from its list.
 *  - `currency_settings`: one row per account. Which source the daily fetch
 *    reads for it, and how the last fetch went. Existing accounts start on the
 *    Bank of Canada, which is what makes the rates fresher; nothing about a
 *    price changes, because a rate is only ever used to convert for display
 *    and in the accounting that already read this table.
 *  - `exchange_rate_overrides`: a rate somebody typed for a pair. It wins over
 *    a fetched one for that account's display until it is cleared.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_currencies', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->char('code', 3);
            $table->string('name', 64);
            $table->string('symbol', 8);
            $table->timestampsTz();

            $table->unique(['organization_id', 'code']);
        });

        Schema::create('currency_settings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->unique()->constrained()->cascadeOnDelete();
            // bank_of_canada | ecb | manual
            $table->string('rate_source', 32)->default('bank_of_canada');
            // When a fetch last ran, and when one last recorded a rate. Apart
            // because a run that failed is still a run somebody wants to see.
            $table->timestampTz('last_attempted_at')->nullable();
            $table->timestampTz('last_fetched_at')->nullable();
            $table->string('last_error', 1000)->nullable();
            $table->timestampTz('last_error_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('exchange_rate_overrides', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->char('base_currency', 3);
            $table->char('quote_currency', 3);
            // Same precision as exchange_rates.rate, for the same reason.
            $table->decimal('rate', 20, 10);
            $table->foreignUlid('set_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['organization_id', 'base_currency', 'quote_currency']);
        });

        $this->seedExistingAccounts();
    }

    /**
     * Every account that exists today gets its list and its settings row.
     *
     * Public so a test can run it against accounts made without it. Safe to
     * run twice: nothing it inserts is inserted again.
     */
    public function seedExistingAccounts(): void
    {
        $now = now();

        foreach (DB::table('organizations')->select(['id', 'base_currency'])->orderBy('id')->cursor() as $organization) {
            $codes = collect(['CAD', 'USD', $organization->base_currency])
                ->merge(DB::table('listings')->where('organization_id', $organization->id)->whereNull('deleted_at')->distinct()->pluck('currency'))
                ->merge(DB::table('properties')->where('organization_id', $organization->id)->whereNull('deleted_at')->distinct()->pluck('currency'))
                ->filter(fn ($code): bool => is_string($code) && IsoCurrencies::isValid($code))
                ->map(fn (string $code): string => strtoupper($code))
                ->unique()
                ->values();

            DB::table('organization_currencies')->insertOrIgnore($codes->map(fn (string $code): array => [
                'id' => (string) Str::ulid(),
                'organization_id' => $organization->id,
                'code' => $code,
                'name' => IsoCurrencies::name($code),
                'symbol' => IsoCurrencies::symbol($code),
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());

            DB::table('currency_settings')->insertOrIgnore([
                'id' => (string) Str::ulid(),
                'organization_id' => $organization->id,
                'rate_source' => 'bank_of_canada',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rate_overrides');
        Schema::dropIfExists('currency_settings');
        Schema::dropIfExists('organization_currencies');
    }
};
