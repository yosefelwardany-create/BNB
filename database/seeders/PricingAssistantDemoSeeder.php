<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Availability\Services\AvailabilityEngine;
use App\Domain\Guests\Models\Guest;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\Services\AutomaticPricing;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Money\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A year of booking history for the pricing bot to read, on the demo
 * properties of the first organization: past stays with their booking
 * dates and nightly rates, future stays as far as they would be booked by
 * now, and two one-night gaps too short for the minimum stay.
 *
 * Each property gets its own pattern (a busy city flat with late bookers, a
 * weekend favourite, early planners, a seaside place with strong summers),
 * so the bot's suggestions differ from property to property.
 *
 * The bookings are written straight to the tables, as an import of past
 * bookings would be: no events, so nothing is sent to any guest or channel,
 * no tasks or messages are created, and no channel is marked for a push.
 * Nights already taken (by other bookings or blocks) are left alone.
 *
 * Not called by DatabaseSeeder or DemoSeeder. Run it on its own:
 *
 *     php artisan db:seed --class=PricingAssistantDemoSeeder
 *
 * It runs once per organization; a second run changes nothing.
 */
class PricingAssistantDemoSeeder extends Seeder
{
    public const MARK = 'pricing-assistant-demo';

    /** How busy each month is, January first, against the year's average. */
    private const CITY_SEASON = [0.6, 0.65, 0.8, 0.95, 1.05, 1.15, 1.25, 1.3, 1.15, 1.0, 0.7, 0.85];

    private const SEASIDE_SEASON = [0.35, 0.4, 0.6, 0.8, 1.0, 1.35, 1.6, 1.7, 1.3, 0.85, 0.45, 0.6];

    /**
     * The patterns, used in turn.
     *
     * @var list<array{occupancy: float, weekend: float, late: float, early: float, lengths: list<int>, seaside: bool, gap_at: int|null}>
     */
    private const PATTERNS = [
        // A busy city flat: guests book late and stay two or three nights.
        ['occupancy' => 0.68, 'weekend' => 1.3, 'late' => 0.35, 'early' => 0.15, 'lengths' => [2, 2, 2, 3, 3, 4], 'seaside' => false, 'gap_at' => 12],
        // A weekend favourite: weekends sell far better than weekdays.
        ['occupancy' => 0.55, 'weekend' => 1.9, 'late' => 0.18, 'early' => 0.25, 'lengths' => [2, 2, 2, 3], 'seaside' => false, 'gap_at' => 19],
        // Early planners on longer stays.
        ['occupancy' => 0.6, 'weekend' => 1.1, 'late' => 0.05, 'early' => 0.55, 'lengths' => [3, 4, 4, 5, 6, 7], 'seaside' => false, 'gap_at' => null],
        // A seaside house with strong summers and quiet winters.
        ['occupancy' => 0.5, 'weekend' => 1.4, 'late' => 0.12, 'early' => 0.45, 'lengths' => [3, 4, 5, 7], 'seaside' => true, 'gap_at' => null],
    ];

    private const SOURCES = ['airbnb', 'airbnb', 'booking_com', 'direct'];

    /** @var list<string> */
    private array $guests = [];

    private int $created = 0;

    public function run(): void
    {
        $tenancy = app(TenantContext::class);

        $organization = $tenancy->withoutScope(
            fn (): ?Organization => Organization::query()->orderBy('created_at')->orderBy('id')->first(),
        );

        if ($organization === null) {
            $this->command?->warn('There is no organization to add booking history to.');

            return;
        }

        $tenancy->runAs($organization, function () use ($organization): void {
            if (Reservation::query()->where('metadata->seeded_by', self::MARK)->exists()) {
                $this->command?->warn(sprintf('%s already has the pricing bot\'s demo history. Nothing was changed.', $organization->name));

                return;
            }

            $this->guests = Guest::query()->orderBy('created_at')->limit(40)->pluck('id')->all();

            $properties = Property::query()
                ->where('status', '!=', 'archived')
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            foreach ($properties->values() as $index => $property) {
                $this->seedProperty($property, self::PATTERNS[$index % count(self::PATTERNS)], $index);
            }

            $this->command?->info(sprintf('Added %d bookings to %d properties of %s.', $this->created, $properties->count(), $organization->name));
        });
    }

    /**
     * @param  array{occupancy: float, weekend: float, late: float, early: float, lengths: list<int>, seaside: bool, gap_at: int|null}  $pattern
     */
    private function seedProperty(Property $property, array $pattern, int $index): void
    {
        $listing = app(AutomaticPricing::class)->listings($property)->first();

        if (! $listing instanceof Listing) {
            return;
        }

        // The same history every time for the same property.
        mt_srand(crc32((string) $property->getKey()));

        $zone = $property->timezone ?: 'UTC';
        $today = CarbonImmutable::parse(CarbonImmutable::now($zone)->toDateString());
        $from = $today->subDays(365);
        $to = $today->addDays(120);
        $minimum = $listing->minimumNights();
        $base = max(5000, $listing->baseRate()->minorUnits);
        $free = [];

        foreach (app(AvailabilityEngine::class)->calendar($listing, $from, $to) as $day) {
            $free[$day->date] = $day->isAvailable && $day->remainingUnits > 0;
        }

        // Two short gaps ahead first, shut in by bookings on both sides: a
        // night the minimum stay leaves nobody able to book.
        if ($pattern['gap_at'] !== null && $minimum >= 2) {
            $this->gap($property, $listing, $today, $today->addDays($pattern['gap_at']), $minimum, $base, $pattern, $free);
        }

        $lengths = array_values(array_filter($pattern['lengths'], fn (int $length): bool => $length >= $minimum)) ?: [$minimum];
        $average = array_sum($lengths) / count($lengths);

        for ($day = $from; $day->lessThan($to); $day = $day->addDay()) {
            if (! ($free[$day->toDateString()] ?? false)) {
                continue;
            }

            $wanted = $this->demand($day, $pattern);

            // A stay starts on a free night about as often as it takes for
            // its nights to fill the wanted share.
            if (mt_rand() / mt_getrandmax() > min(0.9, $wanted / $average * 1.6)) {
                continue;
            }

            $length = $lengths[mt_rand(0, count($lengths) - 1)];

            while ($length > $minimum && ! $this->fits($free, $day, $length)) {
                $length--;
            }

            if (! $this->fits($free, $day, $length)) {
                continue;
            }

            $lead = $this->lead($pattern);

            // A stay ahead is only there if it would have been booked by now.
            if ($day->greaterThanOrEqualTo($today) && $lead < (int) $today->diffInDays($day)) {
                continue;
            }

            $this->book($property, $listing, $day, $length, $lead, $base, $pattern, $today, $free);
        }
    }

    /**
     * @param  array<string, mixed>  $pattern
     * @param  array<string, bool>  $free
     */
    private function gap(Property $property, Listing $listing, CarbonImmutable $today, CarbonImmutable $night, int $minimum, int $base, array $pattern, array &$free): void
    {
        $before = $night->subDays($minimum);
        $after = $night->addDay();

        if (! $this->fits($free, $before, $minimum) || ! ($free[$night->toDateString()] ?? false) || ! $this->fits($free, $after, $minimum)) {
            return;
        }

        $this->book($property, $listing, $before, $minimum, (int) $today->diffInDays($before) + 9, $base, $pattern, $today, $free);
        $this->book($property, $listing, $after, $minimum, (int) $today->diffInDays($after) + 4, $base, $pattern, $today, $free);

        // Keep the night itself open for the bot to find.
        $free[$night->toDateString()] = false;
    }

    /**
     * The share of nights wanted around a date: the pattern's occupancy,
     * the season and the day of the week.
     *
     * @param  array<string, mixed>  $pattern
     */
    private function demand(CarbonImmutable $day, array $pattern): float
    {
        $season = ($pattern['seaside'] ? self::SEASIDE_SEASON : self::CITY_SEASON)[$day->month - 1];
        $weekend = in_array($day->dayOfWeek, [CarbonImmutable::FRIDAY, CarbonImmutable::SATURDAY], true);
        $week = $weekend ? $pattern['weekend'] : (7 - 2 * $pattern['weekend']) / 5;

        return max(0.02, min(0.97, $pattern['occupancy'] * $season * $week));
    }

    /**
     * Days between booking and arrival.
     *
     * @param  array<string, mixed>  $pattern
     */
    private function lead(array $pattern): int
    {
        $roll = mt_rand() / mt_getrandmax();

        return match (true) {
            $roll < $pattern['late'] => mt_rand(0, 6),
            $roll < $pattern['late'] + $pattern['early'] => mt_rand(45, 150),
            default => mt_rand(7, 44),
        };
    }

    /**
     * @param  array<string, bool>  $free
     */
    private function fits(array $free, CarbonImmutable $checkIn, int $nights): bool
    {
        for ($i = 0; $i < $nights; $i++) {
            if (! ($free[$checkIn->addDays($i)->toDateString()] ?? false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * One stay, written as an import would write it.
     *
     * @param  array<string, mixed>  $pattern
     * @param  array<string, bool>  $free
     */
    private function book(Property $property, Listing $listing, CarbonImmutable $checkIn, int $nights, int $lead, int $base, array $pattern, CarbonImmutable $today, array &$free): void
    {
        $checkOut = $checkIn->addDays($nights);
        $zone = $property->timezone ?: 'UTC';
        $bookedAt = CarbonImmutable::parse($checkIn->subDays($lead)->toDateString().' '.sprintf('%02d:%02d', mt_rand(8, 22), mt_rand(0, 59)), $zone)->utc();
        $now = CarbonImmutable::now();

        if ($bookedAt->greaterThan($now)) {
            $bookedAt = $now->subHours(mt_rand(1, 20));
        }

        $status = match (true) {
            $checkOut->lessThanOrEqualTo($today) => 'checked_out',
            $checkIn->lessThanOrEqualTo($today) => 'checked_in',
            default => 'confirmed',
        };

        $rates = [];

        for ($i = 0; $i < $nights; $i++) {
            $rates[$checkIn->addDays($i)->toDateString()] = $this->rate($checkIn->addDays($i), $base, $pattern + ['currency' => (string) $listing->currency]);
        }

        $accommodation = array_sum($rates);
        $fees = $listing->cleaningFee()->minorUnits;
        $total = $accommodation + $fees;
        $source = self::SOURCES[mt_rand(0, count(self::SOURCES) - 1)];
        $payout = (int) round($total * match ($source) {
            'airbnb' => 0.85,
            'booking_com' => 0.82,
            default => 1.0,
        });
        $paid = $status === 'confirmed' && $checkIn->diffInDays($today, true) > 14 ? 0 : $total;
        $id = (string) Str::ulid();

        DB::table('reservations')->insert([
            'id' => $id,
            'organization_id' => $property->organization_id,
            'confirmation_code' => 'PB'.strtoupper(Str::random(8)),
            'property_id' => $property->getKey(),
            'listing_id' => $listing->getKey(),
            'guest_id' => $this->guests === [] ? null : $this->guests[$this->created % count($this->guests)],
            'status' => $status,
            'source' => $source,
            'check_in_date' => $checkIn->toDateString(),
            'check_out_date' => $checkOut->toDateString(),
            'nights' => $nights,
            'adults' => mt_rand(1, max(1, min(4, (int) ($listing->maxOccupancy() ?: 2)))),
            'currency' => $listing->currency,
            'accommodation_total' => $accommodation,
            'fees_total' => $fees,
            'grand_total' => $total,
            'channel_commission' => $total - $payout,
            'expected_payout' => $payout,
            'paid_total' => $paid,
            'balance_due' => $total - $paid,
            'base_currency' => $listing->currency,
            'base_grand_total' => $total,
            'booked_at' => $bookedAt,
            'confirmed_at' => $bookedAt,
            'checked_in_at' => $status === 'confirmed' ? null : CarbonImmutable::parse($checkIn->toDateString().' 16:00', $zone)->utc(),
            'checked_out_at' => $status === 'checked_out' ? CarbonImmutable::parse($checkOut->toDateString().' 10:30', $zone)->utc() : null,
            'metadata' => json_encode(['seeded_by' => self::MARK]),
            'created_at' => $bookedAt,
            'updated_at' => $now,
        ]);

        $nightRows = [];

        foreach ($rates as $date => $rate) {
            $nightRows[] = [
                'id' => (string) Str::ulid(),
                'organization_id' => $property->organization_id,
                'reservation_id' => $id,
                'stay_date' => $date,
                'rate_amount' => $rate,
                'currency' => $listing->currency,
                'created_at' => $bookedAt,
                'updated_at' => $now,
            ];
            $free[$date] = false;
        }

        DB::table('reservation_nights')->insert($nightRows);
        $this->created++;
    }

    /**
     * What a night sold for: the listing's rate, up in high season and at
     * weekends, in whole units of the currency.
     *
     * @param  array<string, mixed>  $pattern
     */
    private function rate(CarbonImmutable $night, int $base, array $pattern): int
    {
        $season = ($pattern['seaside'] ? self::SEASIDE_SEASON : self::CITY_SEASON)[$night->month - 1];
        $weekend = in_array($night->dayOfWeek, [CarbonImmutable::FRIDAY, CarbonImmutable::SATURDAY], true) ? 1.1 : 1.0;
        $rate = $base * (0.8 + 0.25 * $season) * $weekend;
        $unit = 10 ** Money::exponent($pattern['currency'] ?? 'EUR');

        return (int) (round($rate / $unit) * $unit);
    }
}
