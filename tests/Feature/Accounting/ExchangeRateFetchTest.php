<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Domain\Accounting\Models\CurrencySettings;
use App\Domain\Accounting\Models\ExchangeRate;
use App\Domain\Accounting\Services\CurrencyConverter;
use App\Domain\Organization\Models\Organization;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The daily fetch that makes stored rates live.
 *
 * `StoredRateProvider` answers every conversion from `exchange_rates`, and
 * nothing filled that table: every rate in it was typed. Each account now
 * chooses a free, keyless source — the Bank of Canada or the ECB through
 * Frankfurter — and a scheduled command records the day's rates with their
 * source and their own date.
 *
 * What these protect: the source and date are recorded; a failure keeps every
 * stored rate and says so; a second fetch on the same day adds nothing; a rate
 * typed for that day is never overwritten; and conversions for existing data
 * change only by becoming fresher.
 *
 * The network is never touched: every request is faked, and a stray one fails.
 */
class ExchangeRateFetchTest extends TestCase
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

    public function test_the_bank_of_canada_rate_is_stored_with_its_source_and_its_date(): void
    {
        Http::fake(['www.bankofcanada.ca/valet/observations/FXUSDCAD/json*' => Http::response($this->boc('USD', '1.4256', '2026-12-08'))]);

        $this->artisan('currencies:fetch-rates')->assertSuccessful();

        $rate = ExchangeRate::query()->sole();
        $this->assertSame(['USD', 'CAD'], [$rate->base_currency, $rate->quote_currency]);
        $this->assertSame('1.4256000000', $rate->rate);
        $this->assertSame('2026-12-08', $rate->rate_date->toDateString());
        $this->assertSame('bank_of_canada', $rate->source);

        // Asked for the latest observation only, and nothing else.
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/valet/observations/FXUSDCAD/json?recent=1'));
        Http::assertSentCount(1);

        $settings = $this->settings();
        $this->assertNotNull($settings->last_fetched_at);
        $this->assertNull($settings->last_error);

        // And the converter, unchanged, now has a rate to convert at.
        $this->assertSame(1.4256, $this->app->make(CurrencyConverter::class)->rateFor('USD', 'CAD'));
    }

    public function test_the_ecb_rate_comes_through_frankfurter_with_its_source_and_its_date(): void
    {
        $this->asAdmin()->patchJson('/api/v1/currencies/settings', ['rate_source' => 'ecb'])->assertOk();

        Http::fake(['api.frankfurter.dev/v1/latest*' => Http::response([
            'amount' => 1.0, 'base' => 'USD', 'date' => '2026-12-08', 'rates' => ['CAD' => 1.4262],
        ])]);

        $this->artisan('currencies:fetch-rates')->assertSuccessful();

        $rate = ExchangeRate::query()->sole();
        $this->assertSame(['USD', 'CAD'], [$rate->base_currency, $rate->quote_currency]);
        $this->assertSame('1.4262000000', $rate->rate);
        $this->assertSame('2026-12-08', $rate->rate_date->toDateString());
        $this->assertSame('ecb', $rate->source);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.frankfurter.dev/v1/latest?base=USD&symbols=CAD');
    }

    public function test_fetch_now_answers_with_what_it_did_and_the_last_updated_time(): void
    {
        Http::fake(['www.bankofcanada.ca/*' => Http::response($this->boc('USD', '1.4256', '2026-12-08'))]);

        $this->asAdmin()->postJson('/api/v1/currencies/fetch')
            ->assertOk()
            ->assertJsonPath('outcome.recorded.0.rate', '1.4256')
            ->assertJsonPath('outcome.recorded.0.rate_date', '2026-12-08')
            ->assertJsonPath('meta.settings.last_fetched_at', fn (?string $at): bool => $at !== null)
            ->assertJsonPath('meta.settings.last_error', null);
    }

    public function test_a_failed_fetch_keeps_the_stored_rates_and_records_the_error(): void
    {
        $this->storedRate('USD', 'CAD', '1.3900', '2026-12-01', 'bank_of_canada');

        Http::fake(['www.bankofcanada.ca/*' => Http::response(['message' => 'Service unavailable'], 503)]);

        $this->artisan('currencies:fetch-rates')->assertSuccessful();

        // Nothing thrown away, nothing replaced.
        $this->assertSame(1, ExchangeRate::query()->count());
        $this->assertSame('1.3900000000', ExchangeRate::query()->sole()->rate);

        $settings = $this->settings();
        $this->assertStringContainsString('The Bank of Canada answered 503 for USD.', (string) $settings->last_error);
        $this->assertNotNull($settings->last_error_at);
        $this->assertNotNull($settings->last_attempted_at);
        $this->assertNull($settings->last_fetched_at, 'A run that recorded nothing is not a last update.');

        // Visible in Settings.
        $this->asAdmin()->getJson('/api/v1/currencies')
            ->assertOk()
            ->assertJsonPath('meta.settings.last_error', fn (?string $error): bool => str_contains((string) $error, '503'));

        // And conversions carry on at the last good rate.
        $this->assertSame(1.39, $this->app->make(CurrencyConverter::class)->rateFor('USD', 'CAD'));
    }

    public function test_an_unreachable_source_is_recorded_rather_than_thrown(): void
    {
        $this->storedRate('USD', 'CAD', '1.3900', '2026-12-01', 'bank_of_canada');

        Http::fake(fn () => throw new ConnectionException('Connection timed out'));

        $this->artisan('currencies:fetch-rates')->assertSuccessful();

        $this->assertSame(1, ExchangeRate::query()->count());
        $this->assertStringContainsString('could not be reached', (string) $this->settings()->last_error);
    }

    public function test_a_later_success_clears_the_error_and_moves_the_last_updated_time(): void
    {
        Http::fakeSequence('www.bankofcanada.ca/*')
            ->push(['message' => 'nope'], 500)
            ->push($this->boc('USD', '1.4256', '2026-12-08'));

        $this->artisan('currencies:fetch-rates')->assertSuccessful();
        $this->assertNotNull($this->settings()->last_error);

        $this->artisan('currencies:fetch-rates')->assertSuccessful();
        $settings = $this->settings();
        $this->assertNull($settings->last_error);
        $this->assertNotNull($settings->last_fetched_at);
        $this->assertSame(1, ExchangeRate::query()->count());
    }

    public function test_fetching_twice_on_the_same_day_adds_no_rows(): void
    {
        Http::fake(['www.bankofcanada.ca/*' => Http::response($this->boc('USD', '1.4256', '2026-12-08'))]);

        $this->artisan('currencies:fetch-rates')->assertSuccessful();
        $this->artisan('currencies:fetch-rates')->assertSuccessful();
        $this->asAdmin()->postJson('/api/v1/currencies/fetch')->assertOk();

        $this->assertSame(1, ExchangeRate::query()->count());
        $this->assertSame('1.4256000000', ExchangeRate::query()->sole()->rate);
    }

    public function test_a_rate_recorded_by_hand_for_that_day_is_never_overwritten(): void
    {
        $this->storedRate('USD', 'CAD', '1.5000', '2026-12-08', 'manual');

        Http::fake(['www.bankofcanada.ca/*' => Http::response($this->boc('USD', '1.4256', '2026-12-08'))]);

        $this->asAdmin()->postJson('/api/v1/currencies/fetch')
            ->assertOk()
            ->assertJsonPath('outcome.kept.0', fn (string $why): bool => str_contains($why, 'Manual'));

        $rate = ExchangeRate::query()->sole();
        $this->assertSame('1.5000000000', $rate->rate);
        $this->assertSame('manual', $rate->source);
    }

    public function test_existing_conversions_change_only_by_becoming_fresher(): void
    {
        $converter = $this->app->make(CurrencyConverter::class);
        $this->storedRate('USD', 'CAD', '1.3500', '2026-11-01', 'manual');

        $november = CarbonImmutable::parse('2026-11-15');
        $before = $converter->rateFor('USD', 'CAD', $november);

        Http::fake(['www.bankofcanada.ca/*' => Http::response($this->boc('USD', '1.4256', '2026-12-08'))]);
        $this->artisan('currencies:fetch-rates')->assertSuccessful();

        // A stay in November still converts at November's rate.
        $this->assertSame($before, $converter->rateFor('USD', 'CAD', $november));
        $this->assertSame(1.35, $converter->rateFor('USD', 'CAD', $november));

        // Today converts at today's.
        $this->assertSame(1.4256, $converter->rateFor('USD', 'CAD', CarbonImmutable::parse('2026-12-09')));
    }

    public function test_a_pair_is_kept_in_the_direction_it_is_already_stored(): void
    {
        // An older import kept CAD→USD. A fresh USD→CAD row beside it would
        // never be read for CAD→USD, because the direct row wins.
        $this->storedRate('CAD', 'USD', '0.7400', '2026-11-01', 'manual');

        Http::fake(['www.bankofcanada.ca/*' => Http::response($this->boc('USD', '1.2500', '2026-12-08'))]);
        $this->artisan('currencies:fetch-rates')->assertSuccessful();

        $fresh = ExchangeRate::query()->where('rate_date', '2026-12-08')->sole();
        $this->assertSame(['CAD', 'USD'], [$fresh->base_currency, $fresh->quote_currency]);
        $this->assertSame('0.8000000000', $fresh->rate);
        $this->assertSame(0.8, $this->app->make(CurrencyConverter::class)->rateFor('CAD', 'USD'));
    }

    public function test_a_pair_without_the_canadian_dollar_is_crossed_through_it(): void
    {
        $this->asAdmin()->postJson('/api/v1/currencies', ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€'])->assertCreated();

        Http::fake([
            'www.bankofcanada.ca/valet/observations/FXUSDCAD/json*' => Http::response($this->boc('USD', '1.4400', '2026-12-08')),
            'www.bankofcanada.ca/valet/observations/FXEURCAD/json*' => Http::response($this->boc('EUR', '1.6200', '2026-12-08')),
        ]);

        $this->artisan('currencies:fetch-rates')->assertSuccessful();

        $this->assertSame('1.6200000000', $this->stored('EUR', 'CAD')->rate);
        $this->assertSame('1.4400000000', $this->stored('USD', 'CAD')->rate);
        // EUR→USD = 1.62 / 1.44.
        $this->assertSame('1.1250000000', $this->stored('EUR', 'USD')->rate);
        $this->assertSame('bank_of_canada', $this->stored('EUR', 'USD')->source);

        // One request per series, however many pairs use it.
        Http::assertSentCount(2);
    }

    public function test_a_currency_the_source_does_not_publish_is_named_and_the_rest_still_fetched(): void
    {
        $this->asAdmin()->postJson('/api/v1/currencies', ['code' => 'XCG', 'name' => 'Caribbean guilder', 'symbol' => 'Cg'])->assertCreated();

        Http::fake([
            'www.bankofcanada.ca/valet/observations/FXUSDCAD/json*' => Http::response($this->boc('USD', '1.4256', '2026-12-08')),
            'www.bankofcanada.ca/valet/observations/FXXCGCAD/json*' => Http::response(['message' => 'Series FXXCGCAD not found.'], 404),
        ]);

        $this->artisan('currencies:fetch-rates')->assertSuccessful();

        $this->assertSame('1.4256000000', $this->stored('USD', 'CAD')->rate);
        $this->assertSame('The Bank of Canada publishes no daily rate for XCG.', $this->settings()->last_error);
        $this->assertNotNull($this->settings()->last_fetched_at);
    }

    public function test_an_account_on_manual_rates_fetches_nothing(): void
    {
        $this->asAdmin()->patchJson('/api/v1/currencies/settings', ['rate_source' => 'manual'])
            ->assertOk()
            ->assertJsonPath('meta.settings.rate_source', 'manual')
            ->assertJsonPath('meta.settings.is_live', false);

        Http::fake();

        $this->artisan('currencies:fetch-rates')->assertSuccessful();
        $this->asAdmin()->postJson('/api/v1/currencies/fetch')
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'typed by hand'));

        Http::assertNothingSent();
        $this->assertSame(0, ExchangeRate::query()->count());
    }

    public function test_one_accounts_failure_does_not_stop_the_next(): void
    {
        $other = $this->createOrganization(['base_currency' => 'CAD']);
        $this->actingForOrganization($this->organization);
        $this->asAdmin()->patchJson('/api/v1/currencies/settings', ['rate_source' => 'ecb'])->assertOk();

        Http::fake([
            'api.frankfurter.dev/*' => Http::response(['message' => 'down'], 500),
            'www.bankofcanada.ca/*' => Http::response($this->boc('USD', '1.4256', '2026-12-08')),
        ]);

        $this->artisan('currencies:fetch-rates')->assertSuccessful();

        $this->assertStringContainsString('500', (string) $this->settings()->last_error);
        $this->assertNull($this->settingsOf($other)->last_error);
        $this->assertSame('bank_of_canada', $this->stored('USD', 'CAD')->source);
    }

    public function test_the_fetch_is_on_the_schedule(): void
    {
        // Listing the schedule loads routes/schedule.php, as the scheduler does.
        Artisan::call('schedule:list');

        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'currencies:fetch-rates'));

        $this->assertNotNull($event, 'currencies:fetch-rates is not on the schedule.');
        $this->assertSame('17 10,22 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    // ------------------------------------------------------------------

    /**
     * A Valet API answer, shaped as the Bank publishes it.
     *
     * @return array<string, mixed>
     */
    private function boc(string $code, string $value, string $date): array
    {
        $series = 'FX'.$code.'CAD';

        return [
            'terms' => ['url' => 'https://www.bankofcanada.ca/terms/'],
            'seriesDetail' => [$series => [
                'label' => $code.'/CAD',
                'description' => 'Daily average exchange rate.',
                'dimension' => ['key' => 'd', 'name' => 'Date'],
            ]],
            'observations' => [['d' => $date, $series => ['v' => $value]]],
        ];
    }

    private function storedRate(string $from, string $to, string $rate, string $on, string $source): ExchangeRate
    {
        return ExchangeRate::query()->create([
            'base_currency' => $from, 'quote_currency' => $to, 'rate' => $rate, 'rate_date' => $on, 'source' => $source,
        ]);
    }

    private function stored(string $from, string $to): ExchangeRate
    {
        return ExchangeRate::query()->forPair($from, $to)->orderByDesc('rate_date')->firstOrFail();
    }

    private function settings(): CurrencySettings
    {
        return $this->settingsOf($this->organization);
    }

    private function settingsOf(Organization $organization): CurrencySettings
    {
        return CurrencySettings::query()->forOrganization($organization)->sole();
    }

    private function asAdmin(): static
    {
        return $this->actingAsUser($this->admin, $this->organization);
    }
}
