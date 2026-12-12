<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Services;

use App\Domain\Dashboard\Support\WeatherCode;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The weather now, and where a city is, from Open-Meteo.
 *
 * Open-Meteo (open-meteo.com) is free and needs no key. It is only ever asked
 * from the server, never from a browser, and every answer is cached:
 *
 *  - The weather now, per point rounded to two decimals (about a kilometre),
 *    for twenty minutes. Every point not already cached is asked for in one
 *    request: the forecast API takes comma-separated coordinates.
 *
 *        GET https://api.open-meteo.com/v1/forecast
 *            ?latitude=38.72,41.15&longitude=-9.14,-8.61
 *            &current=temperature_2m,weather_code,is_day
 *
 *  - Where a city is, for a property saved without coordinates, for a month
 *    (a day when the city is not found). Asked for concurrently, at most a few
 *    per request so a first load of a large account stays short.
 *
 *        GET https://geocoding-api.open-meteo.com/v1/search?name=Lisbon&count=1
 *
 * A short timeout, and a failure is remembered for a few minutes: when the
 * service is down the dashboard says "Weather unavailable" at once rather
 * than waiting on it again at every load. Nothing here ever throws.
 */
final class LocalWeather
{
    public const FORECAST_URL = 'https://api.open-meteo.com/v1/forecast';

    public const GEOCODING_URL = 'https://geocoding-api.open-meteo.com/v1/search';

    public const WEATHER_MINUTES = 20;

    private const FAILURE_MINUTES = 5;

    private const GEOCODE_DAYS = 30;

    private const GEOCODE_MISS_HOURS = 24;

    private const TIMEOUT_SECONDS = 4;

    /** Points asked for in one forecast request. */
    private const BATCH = 50;

    /** Cities looked up in one dashboard load; the rest on the next. */
    private const GEOCODES_PER_REQUEST = 6;

    /** What a failed answer is remembered as, so it is not asked again at once. */
    private const UNAVAILABLE = ['unavailable' => true];

    /**
     * The weather now at each point, keyed by {@see key()}; null where the
     * weather could not be had.
     *
     * @param  list<array{0: float, 1: float}>  $points  latitude, longitude
     * @return array<string, array{temperature_c: float, weather_code: int, is_day: bool, condition: string, observed_at: string|null}|null>
     */
    public function current(array $points): array
    {
        $answers = [];
        $missing = [];

        foreach ($points as [$latitude, $longitude]) {
            $key = self::key($latitude, $longitude);

            if (array_key_exists($key, $answers) || isset($missing[$key])) {
                continue;
            }

            $cached = Cache::get($this->weatherCacheKey($key));

            if ($cached === null) {
                $missing[$key] = [round($latitude, 2), round($longitude, 2)];
            } else {
                $answers[$key] = $cached === self::UNAVAILABLE ? null : $cached;
            }
        }

        foreach (array_chunk($missing, self::BATCH, preserve_keys: true) as $batch) {
            $answers = array_merge($answers, $this->ask($batch));
        }

        return $answers;
    }

    /**
     * Where a city is, or null when it cannot be found (or the lookup failed).
     *
     * @param  list<array{city: string, country: string|null}>  $places
     * @return array<string, array{0: float, 1: float}|null> keyed by {@see placeKey()}
     */
    public function locate(array $places): array
    {
        $found = [];
        $lookups = [];

        foreach ($places as $place) {
            $key = self::placeKey($place['city'], $place['country']);

            if (array_key_exists($key, $found) || isset($lookups[$key])) {
                continue;
            }

            $cached = Cache::get($this->geocodeCacheKey($key));

            if ($cached !== null) {
                $found[$key] = $cached === self::UNAVAILABLE ? null : $cached;
            } elseif (count($lookups) < self::GEOCODES_PER_REQUEST) {
                $lookups[$key] = $place;
            } else {
                // Looked up on a later load; time only until then.
                $found[$key] = null;
            }
        }

        if ($lookups === []) {
            return $found;
        }

        try {
            $responses = Http::pool(fn (Pool $pool): array => array_map(
                fn (string $key, array $place) => $pool->as($key)
                    ->acceptJson()
                    ->timeout(self::TIMEOUT_SECONDS)
                    ->get(self::GEOCODING_URL, array_filter([
                        'name' => $place['city'],
                        'count' => 1,
                        'language' => 'en',
                        'format' => 'json',
                        'countryCode' => $place['country'],
                    ], fn (mixed $value): bool => $value !== null)),
                array_keys($lookups),
                array_values($lookups),
            ));
        } catch (Throwable $e) {
            Log::info('Open-Meteo geocoding could not be reached.', ['error' => $e->getMessage()]);
            $responses = [];
        }

        foreach ($lookups as $key => $place) {
            $response = $responses[$key] ?? null;

            if (! $response instanceof Response || $response->failed()) {
                // Not found is not the same as not answered: an outage is
                // tried again shortly, a city that does not exist tomorrow.
                Cache::put($this->geocodeCacheKey($key), self::UNAVAILABLE, now()->addMinutes(self::FAILURE_MINUTES));
                $found[$key] = null;

                continue;
            }

            $latitude = $response->json('results.0.latitude');
            $longitude = $response->json('results.0.longitude');

            if (! is_numeric($latitude) || ! is_numeric($longitude)) {
                Cache::put($this->geocodeCacheKey($key), self::UNAVAILABLE, now()->addHours(self::GEOCODE_MISS_HOURS));
                $found[$key] = null;

                continue;
            }

            $found[$key] = [(float) $latitude, (float) $longitude];
            Cache::put($this->geocodeCacheKey($key), $found[$key], now()->addDays(self::GEOCODE_DAYS));
        }

        return $found;
    }

    public static function key(float $latitude, float $longitude): string
    {
        return sprintf('%.2f,%.2f', round($latitude, 2), round($longitude, 2));
    }

    public static function placeKey(string $city, ?string $country): string
    {
        return mb_strtolower(trim($city)).'|'.strtoupper((string) $country);
    }

    /**
     * One forecast request for every point in the batch.
     *
     * @param  array<string, array{0: float, 1: float}>  $batch
     * @return array<string, array<string, mixed>|null>
     */
    private function ask(array $batch): array
    {
        $answers = array_fill_keys(array_keys($batch), null);

        try {
            $response = Http::acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->get(self::FORECAST_URL, [
                    'latitude' => implode(',', array_map(fn (array $point): string => sprintf('%.2f', $point[0]), $batch)),
                    'longitude' => implode(',', array_map(fn (array $point): string => sprintf('%.2f', $point[1]), $batch)),
                    'current' => 'temperature_2m,weather_code,is_day',
                ]);
        } catch (Throwable $e) {
            Log::info('Open-Meteo could not be reached.', ['error' => $e->getMessage()]);
            $response = null;
        }

        $rows = $response?->successful() ? $response->json() : null;

        // One point is answered with an object, several with a list of them
        // in the order asked.
        if (is_array($rows) && ! array_is_list($rows)) {
            $rows = [$rows];
        }

        $keys = array_keys($batch);

        foreach ($keys as $index => $key) {
            $current = is_array($rows) ? ($rows[$index]['current'] ?? null) : null;
            $reading = is_array($current) ? $this->reading($current) : null;

            $answers[$key] = $reading;
            Cache::put(
                $this->weatherCacheKey($key),
                $reading ?? self::UNAVAILABLE,
                now()->addMinutes($reading === null ? self::FAILURE_MINUTES : self::WEATHER_MINUTES),
            );
        }

        return $answers;
    }

    /**
     * @param  array<string, mixed>  $current
     * @return array{temperature_c: float, weather_code: int, is_day: bool, condition: string, observed_at: string|null}|null
     */
    private function reading(array $current): ?array
    {
        $temperature = $current['temperature_2m'] ?? null;
        $code = $current['weather_code'] ?? null;

        if (! is_numeric($temperature) || ! is_numeric($code)) {
            return null;
        }

        return [
            'temperature_c' => round((float) $temperature, 1),
            'weather_code' => (int) $code,
            'is_day' => (bool) ($current['is_day'] ?? true),
            'condition' => WeatherCode::condition((int) $code),
            // Open-Meteo's own clock, in GMT unless asked otherwise.
            'observed_at' => is_string($current['time'] ?? null) ? $current['time'].'Z' : null,
        ];
    }

    private function weatherCacheKey(string $key): string
    {
        return 'weather:open-meteo:now:'.$key;
    }

    private function geocodeCacheKey(string $key): string
    {
        return 'weather:open-meteo:place:'.sha1($key);
    }
}
