<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Services;

use App\Domain\Properties\Enums\PropertyStatus;
use App\Domain\Properties\Models\Property;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where the account's properties are: one entry per city and timezone, with
 * the weather there now.
 *
 * Read in one grouped statement whatever the number of properties. The point
 * the weather is asked for is the middle of the properties' own coordinates;
 * a city whose properties were saved without any is looked up by name
 * (Open-Meteo's geocoding, cached for a month), and one with no city at all
 * is named after its timezone and shows its time only.
 */
final class PropertyLocations
{
    /** More than this and a strip of chips stops being scannable. */
    public const MAX_LOCATIONS = 12;

    public function __construct(private readonly LocalWeather $weather) {}

    /**
     * @param  list<string>|null  $restricted  the member's properties, null for all
     * @return array{locations: list<array<string, mixed>>, more: int}
     */
    public function for(?array $restricted): array
    {
        $groups = Property::query()
            ->where('status', '!=', PropertyStatus::Archived->value)
            ->when($restricted !== null, fn (Builder $q) => $q->whereIn('id', $restricted ?? []))
            ->toBase()
            ->selectRaw("lower(trim(coalesce(city, ''))) as city_key")
            // One spelling for the group: compared byte by byte, so a
            // capitalised "Lisbon" wins over "lisbon" whatever the
            // database's own collation would put first.
            ->selectRaw("min(nullif(trim(city), '') collate \"C\") as city")
            ->selectRaw('timezone')
            ->selectRaw('count(*) as properties')
            ->selectRaw('avg(latitude) as latitude')
            ->selectRaw('avg(longitude) as longitude')
            ->selectRaw('mode() within group (order by country_code) as country_code')
            ->groupByRaw("lower(trim(coalesce(city, ''))), timezone")
            ->orderByDesc('properties')
            ->orderByRaw("lower(trim(coalesce(city, ''))) asc")
            ->orderBy('timezone')
            ->get();

        $shown = $groups->take(self::MAX_LOCATIONS);

        // Cities with no coordinates on any of their properties, by name.
        $places = $shown
            ->filter(fn (object $group): bool => $group->latitude === null && $group->city !== null)
            ->map(fn (object $group): array => ['city' => (string) $group->city, 'country' => $group->country_code])
            ->values()
            ->all();
        $located = $places === [] ? [] : $this->weather->locate($places);

        $points = [];

        foreach ($shown as $group) {
            $group->point = $this->point($group, $located);

            if ($group->point !== null) {
                $points[] = $group->point;
            }
        }

        $weather = $points === [] ? [] : $this->weather->current($points);

        return [
            'locations' => $shown->map(function (object $group) use ($weather): array {
                $point = $group->point;
                $reading = $point === null ? null : ($weather[LocalWeather::key($point[0], $point[1])] ?? null);

                return [
                    'key' => $group->city_key.'|'.$group->timezone,
                    'city' => $group->city ?? self::cityOfZone((string) $group->timezone),
                    'named_by' => $group->city !== null ? 'city' : 'timezone',
                    'country_code' => $group->country_code,
                    'timezone' => $group->timezone,
                    'properties' => (int) $group->properties,
                    'located_by' => $point === null ? null : ($group->latitude !== null ? 'properties' : 'city'),
                    'weather' => $reading,
                    'weather_status' => match (true) {
                        $point === null => 'no_location',
                        $reading === null => 'unavailable',
                        default => 'ok',
                    },
                ];
            })->values()->all(),
            'more' => max(0, $groups->count() - self::MAX_LOCATIONS),
        ];
    }

    /**
     * @param  array<string, array{0: float, 1: float}|null>  $located
     * @return array{0: float, 1: float}|null
     */
    private function point(object $group, array $located): ?array
    {
        if ($group->latitude !== null && $group->longitude !== null) {
            return [(float) $group->latitude, (float) $group->longitude];
        }

        if ($group->city === null) {
            return null;
        }

        return $located[LocalWeather::placeKey((string) $group->city, $group->country_code)] ?? null;
    }

    /** "America/New_York" reads "New York". */
    private static function cityOfZone(string $zone): string
    {
        $last = strrchr($zone, '/');

        return str_replace('_', ' ', $last === false ? $zone : substr($last, 1));
    }
}
