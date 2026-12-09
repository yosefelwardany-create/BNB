<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Domain\Accounting\Models\CurrencySettings;
use App\Domain\Accounting\Models\ExchangeRate;
use App\Domain\Accounting\Models\ExchangeRateOverride;
use App\Domain\Accounting\Models\OrganizationCurrency;
use App\Domain\Accounting\Services\CurrencyConverter;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Settings > Currencies: the list an account works in, and the rates staff
 * type by hand.
 *
 * The list is only what the calendar may display in. A listing's own currency
 * is what it is priced and pushed in, so removing a currency something uses is
 * refused, and the refusal names what uses it. A manual rate wins over a
 * fetched one for the account's display until somebody clears it.
 */
class AccountCurrenciesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        ['organization' => $this->organization, 'user' => $this->admin] = $this->createTenantWithAdmin(['base_currency' => 'CAD']);

        Http::preventStrayRequests();
    }

    // ---------------------------------------------------------------------
    // The list
    // ---------------------------------------------------------------------

    public function test_a_new_account_starts_with_cad_and_usd(): void
    {
        $this->asAdmin()->getJson('/api/v1/currencies')
            ->assertOk()
            ->assertJsonPath('data.*.code', ['CAD', 'USD'])
            ->assertJsonPath('data.0.name', 'Canadian dollar')
            ->assertJsonPath('data.0.symbol', 'CA$')
            ->assertJsonPath('data.0.is_base', true)
            ->assertJsonPath('data.1.symbol', 'US$')
            ->assertJsonPath('meta.settings.rate_source', 'bank_of_canada');
    }

    public function test_a_client_account_made_the_way_the_owner_makes_one_has_them_too(): void
    {
        ['organization' => $client] = $this->createClientOrganization(['base_currency' => 'EUR']);
        $admin = $this->createUser($client, [RoleRegistry::ORGANIZATION_ADMIN]);

        $this->actingAsUser($admin, $client)->getJson('/api/v1/currencies')
            ->assertOk()
            // Its own base currency is added too, so it is never missing.
            ->assertJsonPath('data.*.code', ['CAD', 'EUR', 'USD']);
    }

    public function test_accounts_that_existed_before_the_list_get_it_from_the_migration(): void
    {
        $this->listing('Harbour Loft', 'GBP');

        // As if the account predated the tables.
        DB::table('organization_currencies')->delete();
        DB::table('currency_settings')->delete();

        $migration = require database_path('migrations/2026_12_09_001200_create_account_currencies.php');
        $migration->seedExistingAccounts();
        // Twice is harmless.
        $migration->seedExistingAccounts();

        $this->assertSame(
            ['CAD', 'GBP', 'USD'],
            OrganizationCurrency::query()->forOrganization($this->organization)->orderBy('code')->pluck('code')->all(),
        );
        $this->assertSame('bank_of_canada', CurrencySettings::query()->forOrganization($this->organization)->sole()->rate_source->value);
    }

    public function test_a_currency_is_added_with_a_real_iso_code(): void
    {
        $this->asAdmin()->postJson('/api/v1/currencies', ['code' => 'XYZ', 'name' => 'Nothing', 'symbol' => 'X'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code' => 'XYZ is not an ISO 4217 currency code.']);

        $this->asAdmin()->postJson('/api/v1/currencies', ['code' => 'eur', 'name' => 'Euro', 'symbol' => '€'])
            ->assertCreated()
            ->assertJsonPath('data.*.code', ['CAD', 'EUR', 'USD']);

        $this->asAdmin()->postJson('/api/v1/currencies', ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'EUR is already in your currencies.');
    }

    public function test_removing_a_currency_a_listing_uses_is_refused_naming_the_listing(): void
    {
        $this->listing('Harbour Loft', 'USD');

        $response = $this->remove('USD')->assertStatus(409);

        $this->assertStringContainsString('USD is in use, so it was not removed', $response->json('message'));
        $this->assertStringContainsString('1 listing is priced in it (Harbour Loft)', $response->json('message'));
        $this->assertStringContainsString('1 property is priced in it', $response->json('message'));
        $this->assertTrue($this->has('USD'));
    }

    public function test_removing_the_base_currency_is_refused_saying_so(): void
    {
        $this->remove('CAD')
            ->assertStatus(409)
            ->assertJsonPath('message', 'CAD is in use, so it was not removed: it is the account’s base currency, which its books are kept in.');

        $this->assertTrue($this->has('CAD'));
    }

    public function test_removing_one_with_a_manual_rate_says_to_clear_it_first(): void
    {
        $this->asAdmin()->putJson('/api/v1/currencies/overrides', ['base_currency' => 'USD', 'quote_currency' => 'CAD', 'rate' => '1.30'])->assertOk();

        $this->remove('USD')
            ->assertStatus(409)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'a manual rate is set for USD→CAD (clear it first)'));
    }

    public function test_removing_an_unused_currency_works_and_it_stays_removed(): void
    {
        $this->remove('USD')->assertOk()->assertJsonPath('data.*.code', ['CAD']);

        // A preset is offered once: it does not come back on the next read.
        $this->asAdmin()->getJson('/api/v1/currencies')->assertOk()->assertJsonPath('data.*.code', ['CAD']);
        $this->assertFalse($this->has('USD'));
    }

    public function test_seeing_takes_the_calendar_and_changing_takes_the_account_settings(): void
    {
        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);

        $this->actingAsUser($agent, $this->organization)->getJson('/api/v1/currencies')->assertOk();
        $this->actingAsUser($agent, $this->organization)
            ->postJson('/api/v1/currencies', ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€'])
            ->assertForbidden();
        $this->actingAsUser($agent, $this->organization)
            ->patchJson('/api/v1/currencies/settings', ['rate_source' => 'manual'])
            ->assertForbidden();
        $this->actingAsUser($agent, $this->organization)->postJson('/api/v1/currencies/fetch')->assertForbidden();
        $this->actingAsUser($agent, $this->organization)
            ->putJson('/api/v1/currencies/overrides', ['base_currency' => 'USD', 'quote_currency' => 'CAD', 'rate' => 2])
            ->assertForbidden();

        $usd = OrganizationCurrency::query()->where('code', 'USD')->sole();
        $this->actingAsUser($agent, $this->organization)->deleteJson("/api/v1/currencies/{$usd->getKey()}")->assertForbidden();
    }

    public function test_another_accounts_currency_cannot_be_removed(): void
    {
        $other = $this->createOrganization(['base_currency' => 'CAD']);
        $otherAdmin = $this->createUser($other, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->actingAsUser($otherAdmin, $other)->getJson('/api/v1/currencies')->assertOk();
        $theirs = OrganizationCurrency::query()->forOrganization($other)->where('code', 'USD')->sole();

        $this->asAdmin()->deleteJson("/api/v1/currencies/{$theirs->getKey()}")->assertNotFound();
    }

    // ---------------------------------------------------------------------
    // Manual rates
    // ---------------------------------------------------------------------

    public function test_a_manual_rate_wins_over_a_fetched_one_until_it_is_cleared(): void
    {
        $this->fetched('USD', 'CAD', '1.4256', now()->subDay()->toDateString());

        $this->assertSame(['1.4256', 'bank_of_canada', false], $this->displayRate('USD', 'CAD'));

        $this->asAdmin()->putJson('/api/v1/currencies/overrides', ['base_currency' => 'USD', 'quote_currency' => 'CAD', 'rate' => '1.3'])
            ->assertOk()
            ->assertJsonPath('meta.overrides.0.rate', '1.3')
            ->assertJsonPath('meta.overrides.0.set_by', $this->admin->name);

        $this->assertSame(['1.3', 'manual', true], $this->displayRate('USD', 'CAD'));
        // The other direction follows it.
        $this->assertSame([sprintf('%.10F', 1 / 1.3), 'manual', true], [
            sprintf('%.10F', (float) $this->displayRate('CAD', 'USD')[0]),
            $this->displayRate('CAD', 'USD')[1],
            $this->displayRate('CAD', 'USD')[2],
        ]);

        // A fresher fetched rate does not unseat it.
        $this->fetched('USD', 'CAD', '1.4300', now()->toDateString());
        $this->assertSame(['1.3', 'manual', true], $this->displayRate('USD', 'CAD'));

        $override = ExchangeRateOverride::query()->sole();
        $this->asAdmin()->deleteJson("/api/v1/currencies/overrides/{$override->getKey()}")->assertOk();

        $this->assertSame(['1.43', 'bank_of_canada', false], $this->displayRate('USD', 'CAD'));
    }

    public function test_a_manual_rate_is_for_display_and_never_restates_the_books(): void
    {
        $this->fetched('USD', 'CAD', '1.4256', now()->toDateString());

        $this->asAdmin()->putJson('/api/v1/currencies/overrides', ['base_currency' => 'USD', 'quote_currency' => 'CAD', 'rate' => '1.10'])->assertOk();

        // The accounting converts at the dated, stored rate, as it always has.
        $this->assertSame(1.4256, $this->app->make(CurrencyConverter::class)->rateFor('USD', 'CAD'));
        $this->assertSame(1, ExchangeRate::query()->count());
    }

    public function test_a_pair_has_one_manual_rate_whichever_way_it_was_typed(): void
    {
        $this->asAdmin()->putJson('/api/v1/currencies/overrides', ['base_currency' => 'USD', 'quote_currency' => 'CAD', 'rate' => '1.30'])->assertOk();
        $this->asAdmin()->putJson('/api/v1/currencies/overrides', ['base_currency' => 'CAD', 'quote_currency' => 'USD', 'rate' => '0.75'])
            ->assertOk()
            ->assertJsonCount(1, 'meta.overrides')
            ->assertJsonPath('meta.overrides.0.base_currency', 'CAD');

        $this->assertSame(['0.75', 'manual', true], $this->displayRate('CAD', 'USD'));
    }

    public function test_a_manual_rate_needs_currencies_the_account_uses_and_a_positive_number(): void
    {
        $this->asAdmin()->putJson('/api/v1/currencies/overrides', ['base_currency' => 'JPY', 'quote_currency' => 'CAD', 'rate' => '100'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Add JPY to your currencies before setting a rate for it.');

        $this->asAdmin()->putJson('/api/v1/currencies/overrides', ['base_currency' => 'USD', 'quote_currency' => 'CAD', 'rate' => '0'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rate');

        $this->asAdmin()->putJson('/api/v1/currencies/overrides', ['base_currency' => 'USD', 'quote_currency' => 'USD', 'rate' => '1'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quote_currency');
    }

    public function test_an_unknown_pair_is_reported_as_unknown_rather_than_guessed(): void
    {
        $this->asAdmin()->getJson('/api/v1/currencies')
            ->assertOk()
            ->assertJsonPath('meta.rates.0.from', 'CAD')
            ->assertJsonPath('meta.rates.0.to', 'USD')
            ->assertJsonPath('meta.rates.0.known', false)
            ->assertJsonPath('meta.rates.0.rate', null);
    }

    public function test_a_listing_currency_outside_the_list_still_gets_a_rate_to_each_listed_one(): void
    {
        // The list is made on the first read; this listing comes after it.
        $this->asAdmin()->getJson('/api/v1/currencies')->assertOk();
        $this->listing('Harbour Loft', 'GBP');
        $this->fetched('GBP', 'CAD', '1.85', now()->toDateString());

        $response = $this->asAdmin()->getJson('/api/v1/currencies')->assertOk()->assertJsonPath('data.*.code', ['CAD', 'USD']);
        $rate = collect($response->json('meta.rates'))->firstWhere(fn (array $r): bool => $r['from'] === 'GBP' && $r['to'] === 'CAD');

        $this->assertSame('1.85', $rate['rate']);
        $this->assertSame(now()->toDateString(), $rate['rate_date']);
        $this->assertSame('Bank of Canada', $rate['source_label']);
        $this->assertNotNull(collect($response->json('meta.rates'))->firstWhere(fn (array $r): bool => $r['from'] === 'GBP' && $r['to'] === 'USD'));
    }

    // ---------------------------------------------------------------------

    private function asAdmin(): static
    {
        return $this->actingAsUser($this->admin, $this->organization);
    }

    private function remove(string $code): TestResponse
    {
        $this->asAdmin()->getJson('/api/v1/currencies')->assertOk();
        $currency = OrganizationCurrency::query()->forOrganization($this->organization)->where('code', $code)->sole();

        return $this->asAdmin()->deleteJson("/api/v1/currencies/{$currency->getKey()}");
    }

    private function has(string $code): bool
    {
        return OrganizationCurrency::query()->forOrganization($this->organization)->where('code', $code)->exists();
    }

    private function listing(string $name, string $currency): Listing
    {
        $property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'currency' => $currency,
        ]);

        return Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'name' => $name,
            'currency' => $currency,
        ]);
    }

    private function fetched(string $from, string $to, string $rate, string $on): void
    {
        ExchangeRate::query()->create([
            'base_currency' => $from, 'quote_currency' => $to, 'rate' => $rate, 'rate_date' => $on, 'source' => 'bank_of_canada',
        ]);
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: bool}
     */
    private function displayRate(string $from, string $to): array
    {
        $row = collect($this->asAdmin()->getJson('/api/v1/currencies')->assertOk()->json('meta.rates'))
            ->firstWhere(fn (array $r): bool => $r['from'] === $from && $r['to'] === $to);

        return [$row['rate'] ?? null, $row['source'] ?? null, $row['manual'] ?? false];
    }
}
