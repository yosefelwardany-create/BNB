<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use App\Domain\Dashboard\Services\LocalWeather;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The strip across the top of the dashboard: one chip per place the account
 * has properties (city and timezone), each with the weather there now from
 * Open-Meteo, asked for by the server only, in one batched request, cached,
 * and never allowed to fail the page.
 *
 * Nothing here reaches the real service: every request is faked, and any
 * request that is not is refused.
 */
class DashboardLocationsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Cache::flush();

        $this->organization = $this->createOrganization(['timezone' => 'Europe/Lisbon', 'country_code' => 'PT']);
        $this->admin = $this->createUser($this->organization);
        $this->actingAsUser($this->admin, $this->organization);
    }

    public function test_properties_are_grouped_by_city_and_timezone_with_the_weather_in_one_batched_request(): void
    {
        $this->property('Lisbon', 'Europe/Lisbon', 38.7223, -9.1393);
        $this->property('lisbon ', 'Europe/Lisbon', 38.7101, -9.1500);
        $this->property('Porto', 'Europe/Lisbon', 41.1579, -8.6291);
        $this->property('Toronto', 'America/Toronto', 43.6532, -79.3832, 'CA');

        Http::fake([
            'api.open-meteo.com/*' => Http::response([
                $this->current(17.4, 3, 1),
                $this->current(15.2, 61, 1),
                $this->current(-4.0, 71, 0),
            ]),
        ]);

        $response = $this->getJson('/api/v1/dashboard/locations')->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_starts_with($request->url(), LocalWeather::FORECAST_URL)
                && $query['latitude'] === '38.72,41.16,43.65'
                && $query['longitude'] === '-9.14,-8.63,-79.38'
                && $query['current'] === 'temperature_2m,weather_code,is_day';
        });

        $locations = $response->json('data.locations');
        $this->assertSame(['Lisbon', 'Porto', 'Toronto'], array_column($locations, 'city'));
        $this->assertSame([2, 1, 1], array_column($locations, 'properties'));
        $this->assertSame(['Europe/Lisbon', 'Europe/Lisbon', 'America/Toronto'], array_column($locations, 'timezone'));
        $this->assertSame(['ok', 'ok', 'ok'], array_column($locations, 'weather_status'));

        $response->assertJsonPath('data.locations.0.weather.temperature_c', 17.4)
            ->assertJsonPath('data.locations.0.weather.condition', 'Overcast')
            ->assertJsonPath('data.locations.0.weather.is_day', true)
            ->assertJsonPath('data.locations.1.weather.condition', 'Rain')
            ->assertJsonPath('data.locations.2.weather.temperature_c', -4)
            ->assertJsonPath('data.locations.2.weather.condition', 'Snow')
            ->assertJsonPath('data.locations.2.weather.is_day', false)
            ->assertJsonPath('data.temperature_unit', 'c')
            ->assertJsonPath('data.temperature_unit_source', 'account')
            ->assertJsonPath('meta.weather_source.name', 'Open-Meteo');
    }

    public function test_the_weather_is_cached_so_the_next_load_does_not_ask_again(): void
    {
        $this->property('Lisbon', 'Europe/Lisbon', 38.72, -9.14);
        Http::fake(['api.open-meteo.com/*' => Http::response($this->current(18.0, 0, 1))]);

        $this->getJson('/api/v1/dashboard/locations')->assertOk()->assertJsonPath('data.locations.0.weather.condition', 'Clear');
        $this->getJson('/api/v1/dashboard/locations')->assertOk()->assertJsonPath('data.locations.0.weather.temperature_c', 18);

        Http::assertSentCount(1);

        // Twenty minutes on, it is asked for again.
        $this->travel(LocalWeather::WEATHER_MINUTES + 1)->minutes();
        $this->getJson('/api/v1/dashboard/locations')->assertOk();

        Http::assertSentCount(2);
    }

    public function test_a_failure_shows_the_time_only_and_is_not_asked_again_at_once(): void
    {
        $this->property('Lisbon', 'Europe/Lisbon', 38.72, -9.14);
        Http::fake(['api.open-meteo.com/*' => Http::response(['error' => true, 'reason' => 'Busy'], 503)]);

        $this->getJson('/api/v1/dashboard/locations')
            ->assertOk()
            ->assertJsonPath('data.locations.0.city', 'Lisbon')
            ->assertJsonPath('data.locations.0.timezone', 'Europe/Lisbon')
            ->assertJsonPath('data.locations.0.weather', null)
            ->assertJsonPath('data.locations.0.weather_status', 'unavailable');

        $this->getJson('/api/v1/dashboard/locations')->assertOk()->assertJsonPath('data.locations.0.weather_status', 'unavailable');

        Http::assertSentCount(1);
    }

    public function test_an_unreachable_service_never_fails_the_page(): void
    {
        $this->property('Lisbon', 'Europe/Lisbon', 38.72, -9.14);
        Http::fake(['api.open-meteo.com/*' => Http::failedConnection()]);

        $this->getJson('/api/v1/dashboard/locations')
            ->assertOk()
            ->assertJsonPath('data.locations.0.weather_status', 'unavailable');
    }

    public function test_a_city_saved_without_coordinates_is_found_by_name_and_remembered(): void
    {
        $this->property('Porto', 'Europe/Lisbon', null, null);

        Http::fake([
            'geocoding-api.open-meteo.com/*' => Http::response(['results' => [[
                'name' => 'Porto', 'latitude' => 41.14961, 'longitude' => -8.61099, 'country_code' => 'PT',
            ]]]),
            'api.open-meteo.com/*' => Http::response($this->current(14.0, 2, 1)),
        ]);

        $this->getJson('/api/v1/dashboard/locations')
            ->assertOk()
            ->assertJsonPath('data.locations.0.located_by', 'city')
            ->assertJsonPath('data.locations.0.weather.condition', 'Partly cloudy');

        Http::assertSent(function (Request $request): bool {
            if (! str_starts_with($request->url(), LocalWeather::GEOCODING_URL)) {
                return false;
            }
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['name'] === 'Porto' && $query['count'] === '1' && $query['countryCode'] === 'PT';
        });

        // The weather lapses; where Porto is does not.
        $this->travel(LocalWeather::WEATHER_MINUTES + 1)->minutes();
        $this->getJson('/api/v1/dashboard/locations')->assertOk();

        $geocoded = collect(Http::recorded())->filter(fn (array $pair): bool => str_starts_with($pair[0]->url(), LocalWeather::GEOCODING_URL));
        $this->assertCount(1, $geocoded);
    }

    public function test_a_place_with_neither_coordinates_nor_a_city_is_named_after_its_timezone_and_shows_its_time_only(): void
    {
        $this->property(null, 'America/New_York', null, null, 'US');

        $this->getJson('/api/v1/dashboard/locations')
            ->assertOk()
            ->assertJsonPath('data.locations.0.city', 'New York')
            ->assertJsonPath('data.locations.0.named_by', 'timezone')
            ->assertJsonPath('data.locations.0.weather_status', 'no_location');

        Http::assertNothingSent();
    }

    public function test_a_city_the_geocoder_does_not_know_shows_its_time_only(): void
    {
        $this->property('Nowhereville', 'Europe/Lisbon', null, null);
        Http::fake(['geocoding-api.open-meteo.com/*' => Http::response(['generationtime_ms' => 0.4])]);

        $this->getJson('/api/v1/dashboard/locations')
            ->assertOk()
            ->assertJsonPath('data.locations.0.city', 'Nowhereville')
            ->assertJsonPath('data.locations.0.weather_status', 'no_location');
    }

    public function test_the_unit_follows_the_account_s_country_unless_the_person_chose(): void
    {
        $this->property('Austin', 'America/Chicago', 30.27, -97.74, 'US');
        Http::fake(['api.open-meteo.com/*' => Http::response($this->current(30.0, 0, 1))]);

        $this->getJson('/api/v1/dashboard/locations')->assertJsonPath('data.temperature_unit', 'c');

        $this->organization->update(['country_code' => 'US']);
        $this->getJson('/api/v1/dashboard/locations')
            ->assertJsonPath('data.temperature_unit', 'f')
            ->assertJsonPath('data.temperature_unit_source', 'account')
            // Always sent in °C; the unit says how to show it.
            ->assertJsonPath('data.locations.0.weather.temperature_c', 30);

        $this->patchJson('/api/v1/auth/profile', ['display' => ['temperature_unit' => 'c']])->assertOk();
        $this->getJson('/api/v1/dashboard/locations')
            ->assertJsonPath('data.temperature_unit', 'c')
            ->assertJsonPath('data.temperature_unit_source', 'chosen');
    }

    public function test_an_account_without_a_country_reads_the_region_in_its_locale(): void
    {
        $this->organization->update(['country_code' => null, 'locale' => 'en-US']);
        $this->property('Austin', 'America/Chicago', 30.27, -97.74, 'US');
        Http::fake(['api.open-meteo.com/*' => Http::response($this->current(30.0, 0, 1))]);

        $this->getJson('/api/v1/dashboard/locations')->assertJsonPath('data.temperature_unit', 'f');
    }

    public function test_a_member_limited_to_some_properties_sees_only_their_places(): void
    {
        $this->property('Lisbon', 'Europe/Lisbon', 38.72, -9.14);
        $porto = $this->property('Porto', 'Europe/Lisbon', 41.16, -8.63);
        Http::fake(['api.open-meteo.com/*' => Http::response($this->current(14.0, 2, 1))]);

        $limited = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($porto->getKey());
        $this->actingAsUser($limited, $this->organization);

        $response = $this->getJson('/api/v1/dashboard/locations')->assertOk();
        $this->assertSame(['Porto'], array_column($response->json('data.locations'), 'city'));
    }

    public function test_archived_properties_are_not_places_the_account_is(): void
    {
        $this->property('Lisbon', 'Europe/Lisbon', null, null)->forceFill(['status' => 'archived'])->save();

        $this->getJson('/api/v1/dashboard/locations')->assertOk()->assertJsonPath('data.locations', []);
        Http::assertNothingSent();
    }

    public function test_somebody_who_sees_neither_properties_nor_bookings_is_refused(): void
    {
        $client = $this->createUser($this->organization, [RoleRegistry::CLIENT]);
        $this->actingAsUser($client, $this->organization);

        $this->getJson('/api/v1/dashboard/locations')->assertForbidden();
    }

    public function test_the_places_are_read_in_one_statement_however_many_properties(): void
    {
        foreach (range(1, 8) as $i) {
            $this->property('Lisbon', 'Europe/Lisbon', 38.72, -9.14);
        }
        Http::fake(['api.open-meteo.com/*' => Http::response($this->current(18.0, 0, 1))]);

        DB::enableQueryLog();
        $this->getJson('/api/v1/dashboard/locations')->assertOk()->assertJsonPath('data.locations.0.properties', 8);
        $queries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from "properties"'));
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
    }

    private function property(?string $city, string $timezone, ?float $latitude, ?float $longitude, string $country = 'PT'): Property
    {
        return Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'city' => $city,
            'timezone' => $timezone,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'country_code' => $country,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function current(float $temperature, int $code, int $isDay): array
    {
        return [
            'latitude' => 38.72,
            'longitude' => -9.14,
            'current' => [
                'time' => '2030-03-10T09:00',
                'interval' => 900,
                'temperature_2m' => $temperature,
                'weather_code' => $code,
                'is_day' => $isDay,
            ],
        ];
    }
}
