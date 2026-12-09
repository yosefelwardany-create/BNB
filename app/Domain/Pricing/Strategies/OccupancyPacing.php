<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Strategies;

use App\Domain\Pricing\Models\PricingRule;
use App\Domain\Pricing\Services\RevenueAnalytics;
use Illuminate\Validation\ValidationException;

/**
 * Raise prices when the coming weeks are filling faster than planned, lower
 * them when slower.
 *
 * Pace is read from {@see RevenueAnalytics::pace()}: the occupancy already on
 * the books for the next `window_days` nights. Compared with the target a
 * person sets (60% by default): at least `band_percent` points above it, the
 * nights in the window go up by `raise_percent`; at least that far below, they
 * come down by `lower_percent`; in between, nothing moves. The band keeps a
 * single booking from flipping every price up and down.
 *
 * A target is used rather than last year's pace because most properties here
 * have no comparable history in Habitat yet, and a comparison with nothing
 * would read as "far behind" everywhere.
 *
 * When the figures cannot be read (mixed currencies, bookings awaiting
 * accounting review) pacing does nothing and says why.
 */
class OccupancyPacing implements PricingStrategy
{
    public const KEY = 'occupancy_pacing';

    /** @var array<string, float|string> pace per property and day, read once per run */
    private array $paces = [];

    public function __construct(private readonly RevenueAnalytics $analytics) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Occupancy pacing';
    }

    public function group(): string
    {
        return self::GROUP_MARKET;
    }

    public function adjust(StrategyInput $input, array $config): StrategyResult
    {
        $window = max(1, (int) ($config['window_days'] ?? 30));
        $target = (float) ($config['target_percent'] ?? 60);
        $band = (float) ($config['band_percent'] ?? 10);

        $occupancy = $this->occupancy($input, $window);

        if (is_string($occupancy)) {
            return new StrategyResult(notes: ['Occupancy pacing did nothing: '.$occupancy]);
        }

        $points = match (true) {
            $occupancy >= $target + $band => (int) round((float) ($config['raise_percent'] ?? 0) * 100),
            $occupancy <= $target - $band => -(int) round((float) ($config['lower_percent'] ?? 0) * 100),
            default => 0,
        };

        if ($points === 0) {
            return new StrategyResult;
        }

        $detail = sprintf(
            '%s%% booked for the next %d days against a %s%% target',
            rtrim(rtrim(number_format($occupancy, 1, '.', ''), '0'), '.'),
            $window,
            rtrim(rtrim(number_format($target, 1, '.', ''), '0'), '.'),
        );

        $end = $input->today->addDays($window);
        $adjustments = [];

        foreach ($input->nights as $night) {
            if ($night->day->greaterThanOrEqualTo($end)) {
                break;
            }

            $adjustments[$night->date] = new StrategyAdjustment(
                key: self::KEY,
                kind: PricingRule::KIND_OCCUPANCY,
                label: $points > 0 ? 'Pacing ahead' : 'Pacing behind',
                basisPoints: $points,
                detail: $detail,
            );
        }

        return new StrategyResult($adjustments);
    }

    /**
     * Occupancy on the books for the window, or why it could not be read.
     */
    private function occupancy(StrategyInput $input, int $window): float|string
    {
        $key = $input->property->getKey().'|'.$input->today->toDateString().'|'.$window;

        if (! array_key_exists($key, $this->paces)) {
            try {
                $pace = $this->analytics->pace(
                    $input->today,
                    $input->today->addDays($window - 1),
                    [(string) $input->property->getKey()],
                );

                $this->paces[$key] = (float) $pace['occupancy_on_the_books'];
            } catch (ValidationException $exception) {
                $this->paces[$key] = (string) collect($exception->errors())->flatten()->first();
            }
        }

        return $this->paces[$key];
    }
}
