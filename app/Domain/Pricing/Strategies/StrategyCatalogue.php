<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Strategies;

/**
 * The strategies a property can pick, their defaults and what may be saved.
 *
 * Defaults: last-minute decay is ticked, with Yasser's numbers (14 days; 5%,
 * 5%, 5%, then 10%, 15%, 20%…), so choosing Suggest only shows something
 * straight away. Every other strategy starts unticked. None of it does
 * anything until the property's mode is Suggest only (shows) or Automatic
 * (applies), and the mode is Off until a person changes it.
 *
 * `ORDER` is the order strategies are listed and combined in. Market
 * strategies multiply; of the fill strategies, the deepest discount wins
 * (see {@see PricingStrategy}).
 */
final class StrategyCatalogue
{
    public const ORDER = [
        SeasonalWindows::KEY,
        DayOfWeekPremiums::KEY,
        EarlyBookingPremium::KEY,
        OccupancyPacing::KEY,
        GapNightFill::KEY,
        LastMinuteDecay::KEY,
    ];

    /** How far ahead automatic pricing looks, in nights. */
    public const HORIZON_DAYS = 180;

    /**
     * @return array<string, class-string<PricingStrategy>>
     */
    public static function classes(): array
    {
        return [
            SeasonalWindows::KEY => SeasonalWindows::class,
            DayOfWeekPremiums::KEY => DayOfWeekPremiums::class,
            EarlyBookingPremium::KEY => EarlyBookingPremium::class,
            OccupancyPacing::KEY => OccupancyPacing::class,
            GapNightFill::KEY => GapNightFill::class,
            LastMinuteDecay::KEY => LastMinuteDecay::class,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function defaults(): array
    {
        return [
            SeasonalWindows::KEY => [
                'enabled' => false,
                'windows' => [],
            ],
            DayOfWeekPremiums::KEY => [
                'enabled' => false,
                // Friday and Saturday nights.
                'weekend_days' => [5, 6],
                'weekend_percent' => 10,
                'weekday_percent' => 0,
            ],
            EarlyBookingPremium::KEY => [
                'enabled' => false,
                'days_ahead' => 60,
                'percent' => 10,
            ],
            OccupancyPacing::KEY => [
                'enabled' => false,
                'window_days' => 30,
                'target_percent' => 60,
                'band_percent' => 10,
                'raise_percent' => 10,
                'lower_percent' => 10,
            ],
            GapNightFill::KEY => [
                'enabled' => false,
                'max_gap_nights' => 3,
                'gap_percent' => 10,
                'orphan_percent' => 20,
            ],
            LastMinuteDecay::KEY => [
                'enabled' => true,
                'window_days' => 14,
                'steps_percent' => [5, 5, 5, 10, 15, 20, 25, 30],
            ],
        ];
    }

    /**
     * Stored settings over the defaults, unknown keys dropped, numbers as
     * numbers.
     *
     * @param  array<string, mixed>|null  $stored
     * @return array<string, array<string, mixed>>
     */
    public static function normalise(?array $stored): array
    {
        $result = [];

        foreach (self::defaults() as $key => $defaults) {
            $given = is_array($stored[$key] ?? null) ? $stored[$key] : [];
            $merged = [];

            foreach ($defaults as $field => $default) {
                $value = array_key_exists($field, $given) ? $given[$field] : $default;

                $merged[$field] = match (true) {
                    $field === 'enabled' => (bool) $value,
                    $field === 'windows' => array_values(array_map(fn (array $window): array => [
                        'name' => (string) ($window['name'] ?? ''),
                        'from' => (string) ($window['from'] ?? ''),
                        'to' => (string) ($window['to'] ?? ''),
                        'percent' => self::number($window['percent'] ?? 0),
                    ], array_filter((array) $value, 'is_array'))),
                    $field === 'weekend_days' => array_values(array_unique(array_map('intval', (array) $value))),
                    $field === 'steps_percent' => array_values(array_map(fn ($step): int|float => self::number($step), (array) $value)),
                    default => self::number($value),
                };
            }

            $result[$key] = $merged;
        }

        return $result;
    }

    /**
     * Validation for a settings save, under `strategies.`.
     *
     * Discounts stop at 90%: a strategy is never meant to give a night away,
     * and the floor is the real guard. A far-out threshold stops short of the
     * horizon, past which it could never apply.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        $percent = fn (int $min, int $max): array => ['sometimes', 'numeric', 'min:'.$min, 'max:'.$max];
        $flag = ['sometimes', 'boolean'];

        return [
            'strategies' => ['sometimes', 'array'],

            'strategies.seasonal' => ['sometimes', 'array'],
            'strategies.seasonal.enabled' => $flag,
            'strategies.seasonal.windows' => ['sometimes', 'array', 'max:20'],
            'strategies.seasonal.windows.*.name' => ['required', 'string', 'max:80'],
            'strategies.seasonal.windows.*.from' => ['required', 'date_format:Y-m-d'],
            'strategies.seasonal.windows.*.to' => ['required', 'date_format:Y-m-d', 'after_or_equal:strategies.seasonal.windows.*.from'],
            'strategies.seasonal.windows.*.percent' => ['required', 'numeric', 'min:-90', 'max:300'],

            'strategies.weekday_premiums' => ['sometimes', 'array'],
            'strategies.weekday_premiums.enabled' => $flag,
            'strategies.weekday_premiums.weekend_days' => ['sometimes', 'array', 'max:7'],
            'strategies.weekday_premiums.weekend_days.*' => ['integer', 'between:0,6'],
            'strategies.weekday_premiums.weekend_percent' => $percent(-50, 200),
            'strategies.weekday_premiums.weekday_percent' => $percent(-50, 200),

            'strategies.early_booking' => ['sometimes', 'array'],
            'strategies.early_booking.enabled' => $flag,
            'strategies.early_booking.days_ahead' => ['sometimes', 'integer', 'min:7', 'max:'.(self::HORIZON_DAYS - 1)],
            'strategies.early_booking.percent' => $percent(-50, 200),

            'strategies.occupancy_pacing' => ['sometimes', 'array'],
            'strategies.occupancy_pacing.enabled' => $flag,
            'strategies.occupancy_pacing.window_days' => ['sometimes', 'integer', 'min:7', 'max:90'],
            'strategies.occupancy_pacing.target_percent' => $percent(1, 100),
            'strategies.occupancy_pacing.band_percent' => $percent(0, 50),
            'strategies.occupancy_pacing.raise_percent' => $percent(0, 100),
            'strategies.occupancy_pacing.lower_percent' => $percent(0, 90),

            'strategies.gap_fill' => ['sometimes', 'array'],
            'strategies.gap_fill.enabled' => $flag,
            'strategies.gap_fill.max_gap_nights' => ['sometimes', 'integer', 'min:1', 'max:7'],
            'strategies.gap_fill.gap_percent' => $percent(0, 90),
            'strategies.gap_fill.orphan_percent' => $percent(0, 90),

            'strategies.last_minute_decay' => ['sometimes', 'array'],
            'strategies.last_minute_decay.enabled' => $flag,
            'strategies.last_minute_decay.window_days' => ['sometimes', 'integer', 'min:1', 'max:60'],
            'strategies.last_minute_decay.steps_percent' => ['sometimes', 'array', 'min:1', 'max:30'],
            'strategies.last_minute_decay.steps_percent.*' => ['numeric', 'min:0', 'max:90'],
        ];
    }

    /**
     * What the Pricing page lists, in order.
     *
     * @return list<array{key: string, label: string, group: string, description: string}>
     */
    public static function describe(): array
    {
        $descriptions = [
            SeasonalWindows::KEY => 'Named date windows with their own percentage: a season, a festival, a conference week.',
            DayOfWeekPremiums::KEY => 'A percentage on weekend nights (Friday and Saturday unless you choose others), and optionally on weekdays.',
            EarlyBookingPremium::KEY => 'A surcharge on nights far enough ahead. It goes away as the night comes closer.',
            OccupancyPacing::KEY => 'Compares how booked the coming weeks already are with your target: higher when ahead, lower when behind.',
            GapNightFill::KEY => 'A discount on short gaps between two bookings, and a deeper one on a single orphan night.',
            LastMinuteDecay::KEY => 'In the next few days, the first unbooked nights drop a little, then a step more each night until one is booked.',
        ];

        $labels = [
            SeasonalWindows::KEY => 'Seasons and events',
            DayOfWeekPremiums::KEY => 'Weekend and weekday premiums',
            EarlyBookingPremium::KEY => 'Far-out surcharge',
            OccupancyPacing::KEY => 'Occupancy pacing',
            GapNightFill::KEY => 'Gap and orphan nights',
            LastMinuteDecay::KEY => 'Last-minute decay',
        ];

        return array_map(fn (string $key): array => [
            'key' => $key,
            'label' => $labels[$key],
            'group' => in_array($key, [GapNightFill::KEY, LastMinuteDecay::KEY], true) ? PricingStrategy::GROUP_FILL : PricingStrategy::GROUP_MARKET,
            'description' => $descriptions[$key],
        ], self::ORDER);
    }

    private static function number(mixed $value): int|float
    {
        $number = is_numeric($value) ? $value + 0 : 0;

        return is_float($number) && floor($number) === $number ? (int) $number : $number;
    }
}
