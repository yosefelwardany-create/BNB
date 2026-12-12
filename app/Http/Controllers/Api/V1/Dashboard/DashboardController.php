<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Dashboard;

use App\Domain\Dashboard\Services\DashboardSummary;
use App\Domain\Dashboard\Services\LocalWeather;
use App\Domain\Dashboard\Services\PropertyLocations;
use App\Domain\Dashboard\Support\TemperatureUnit;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * The dashboard's own two answers.
 *
 * `summary` is every status card at once: a short-cached, permission-aware
 * set of counts, each null where the person may not see that card. The inbox
 * counts are not repeated here; the dashboard reads the inbox summary the
 * layout already polls.
 *
 * `locations` is the strip across the top: where the properties are, each
 * place's timezone and its weather now. Asked for separately and after the
 * page has drawn, because the weather comes from outside (Open-Meteo, from
 * the server only, cached) and must never hold the page up.
 */
class DashboardController extends Controller
{
    public function __construct(private readonly AccessControl $access) {}

    public function summary(DashboardSummary $summary): JsonResponse
    {
        return response()->json([
            'data' => $summary->for($this->currentUser(), $this->organization()),
        ]);
    }

    public function locations(PropertyLocations $locations): JsonResponse
    {
        $user = $this->currentUser();
        $organization = $this->organization();
        $temperature = TemperatureUnit::for($user, $organization);

        return response()->json([
            'data' => [
                // Temperatures arrive in °C; this is how this person reads them.
                'temperature_unit' => $temperature['unit'],
                'temperature_unit_source' => $temperature['source'],
                'weather_minutes' => LocalWeather::WEATHER_MINUTES,
                ...$locations->for($this->access->restrictedPropertyIds($user, $organization)),
            ],
            'meta' => [
                // Open-Meteo's data is CC BY 4.0, which asks for the credit.
                'weather_source' => ['name' => 'Open-Meteo', 'url' => 'https://open-meteo.com/'],
            ],
        ]);
    }
}
