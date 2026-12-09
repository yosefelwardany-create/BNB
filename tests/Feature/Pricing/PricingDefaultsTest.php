<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Domain\Pricing\Models\AutomaticNightRate;
use App\Domain\Pricing\Models\AutomaticPricingChange;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Properties\Models\Property;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Pricing is off everywhere until a person turns it on.
 *
 * No migration and no seeder may switch automatic pricing on for any
 * property. Checked three ways: the column's default, a full seed of the demo
 * portfolio, and the source of every migration and seeder.
 */
class PricingDefaultsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_mode_column_defaults_to_off_and_accepts_nothing_else_unknown(): void
    {
        $default = DB::selectOne(
            "select column_default from information_schema.columns where table_name = 'property_pricing_settings' and column_name = 'mode'",
        );

        $this->assertStringContainsString("'off'", (string) $default->column_default);

        $organization = $this->createOrganization();
        $property = Property::factory()->active()->create(['organization_id' => $organization->getKey()]);

        // A row written without a mode is Off.
        $id = (string) Str::ulid();
        DB::table('property_pricing_settings')->insert([
            'id' => $id,
            'organization_id' => $organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'EUR',
        ]);
        $this->assertSame('off', DB::table('property_pricing_settings')->where('id', $id)->value('mode'));

        // And a mode the code does not know is refused by the database.
        $this->expectException(QueryException::class);
        DB::table('property_pricing_settings')->where('id', $id)->update(['mode' => 'on']);
    }

    public function test_no_property_is_automatic_after_the_seeders_run(): void
    {
        Storage::fake(config('filesystems.default'));

        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);

        $this->assertGreaterThan(0, Property::query()->withoutGlobalScopes()->count(), 'The demo seed made properties.');
        $this->assertSame(0, PropertyPricing::query()->withoutGlobalScopes()->where('mode', '!=', PropertyPricing::MODE_OFF)->count());
        $this->assertSame(0, AutomaticNightRate::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, AutomaticPricingChange::query()->withoutGlobalScopes()->count());

        foreach (Property::query()->withoutGlobalScopes()->get() as $property) {
            $this->assertSame(PropertyPricing::MODE_OFF, PropertyPricing::query()->withoutGlobalScopes()
                ->where('property_id', $property->getKey())->value('mode') ?? PropertyPricing::MODE_OFF);
        }
    }

    public function test_no_migration_or_seeder_writes_a_pricing_mode(): void
    {
        $files = array_merge(
            glob(database_path('migrations/*.php')) ?: [],
            glob(database_path('seeders/*.php')) ?: [],
        );

        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $source = (string) file_get_contents($file);

            if (str_ends_with($file, '2026_12_09_001100_create_automatic_pricing_tables.php')) {
                // The table's own migration creates it, with Off as the default,
                // and inserts nothing.
                $this->assertStringNotContainsString('->insert(', $source);

                continue;
            }

            $this->assertStringNotContainsString('property_pricing_settings', $source, basename($file));
            $this->assertStringNotContainsString('PropertyPricing', $source, basename($file));
            $this->assertStringNotContainsString('automatic_night_rates', $source, basename($file));
        }
    }
}
