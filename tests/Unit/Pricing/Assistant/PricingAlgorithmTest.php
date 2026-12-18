<?php

declare(strict_types=1);

namespace Tests\Unit\Pricing\Assistant;

use App\Domain\Pricing\Assistant\Data\PropertyAnalysis;
use App\Domain\Pricing\Assistant\Data\Suggestion;
use App\Domain\Pricing\Assistant\PricingAlgorithm;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The pricing bot's algorithm on hand-built histories: what it reads from a
 * property's own past and what it suggests for the nights ahead.
 */
class PricingAlgorithmTest extends TestCase
{
    private const TODAY = '2026-03-02'; // a Monday

    public function test_a_weekend_premium_is_detected_and_suggested_when_prices_do_not_show_it(): void
    {
        $history = HistoryBuilder::on(self::TODAY)
            ->price(10000)
            ->pastYear(
                fn (CarbonImmutable $day): bool => in_array($day->dayOfWeek, [5, 6], true) ? $day->day % 10 !== 0 : $day->day % 3 === 0,
                fn (CarbonImmutable $day): int => 1 + $day->day % 4,
            )
            ->build();

        $analysis = (new PricingAlgorithm)->analyse($history);
        $premium = $analysis->insight->metrics['weekend_premium_observed'];

        $this->assertNotNull($premium);
        $this->assertGreaterThan(0.5, $premium, 'Weekends here book far more than weekdays.');

        $weekend = $this->ofKind($analysis, Suggestion::WEEKEND_ADJUSTMENT);
        $this->assertCount(1, $weekend);
        $this->assertStringContainsString('Raise weekend nights', $weekend[0]->title);
        $this->assertStringContainsString('Friday and Saturday nights', $weekend[0]->reason);

        foreach ($weekend[0]->changes as $change) {
            $this->assertSame('nightly_price', $change['type']);
            $this->assertContains(CarbonImmutable::parse($change['date'])->dayOfWeek, [5, 6]);
            $this->assertGreaterThan($change['from'], $change['to']);
        }

        $this->assertGreaterThan(0, $weekend[0]->effect?->revenueChange);
        $this->assertStringContainsString('assumption', (string) $weekend[0]->effect?->basis);
    }

    public function test_a_weekend_that_is_already_priced_in_gets_no_weekend_suggestion(): void
    {
        $history = HistoryBuilder::on(self::TODAY)
            ->price(10000, 15000)
            ->pastYear(
                fn (CarbonImmutable $day): bool => in_array($day->dayOfWeek, [5, 6], true) ? $day->day % 10 !== 0 : $day->day % 3 === 0,
                fn (CarbonImmutable $day): int => 1 + $day->day % 4,
            )
            ->build();

        $this->assertSame([], $this->ofKind((new PricingAlgorithm)->analyse($history), Suggestion::WEEKEND_ADJUSTMENT));
    }

    public function test_empty_nights_close_to_arrival_get_a_last_minute_discount_when_guests_book_late(): void
    {
        $history = HistoryBuilder::on(self::TODAY)
            ->pastYear(
                fn (CarbonImmutable $day): bool => $day->day % 2 === 0,
                // Three bookings in ten are made two days or less ahead.
                fn (CarbonImmutable $day): int => $day->day % 10 < 3 ? $day->day % 3 : 20 + $day->day % 15,
            )
            ->stayAhead(8, 4)
            ->stayAhead(15, 5)
            ->build();

        $analysis = (new PricingAlgorithm)->analyse($history);
        $lastMinute = $this->ofKind($analysis, Suggestion::LAST_MINUTE_DISCOUNT);

        $this->assertNotEmpty($lastMinute);
        $window = (int) $analysis->facts['last_minute']['window_days'];

        foreach ($lastMinute as $suggestion) {
            $this->assertStringContainsString('still empty', $suggestion->reason);
            $this->assertNotNull($suggestion->effect?->revenueChange);

            foreach ($suggestion->changes as $change) {
                $offset = (int) CarbonImmutable::parse(self::TODAY)->diffInDays(CarbonImmutable::parse($change['date']));
                $this->assertLessThan($window, $offset);
                $this->assertLessThan($change['from'], $change['to']);
                $this->assertTrue($analysis->nights[$change['date']]['open']);
            }
        }
    }

    public function test_no_last_minute_discount_when_guests_never_book_late(): void
    {
        $history = HistoryBuilder::on(self::TODAY)
            ->pastYear(fn (CarbonImmutable $day): bool => $day->day % 2 === 0, 40)
            ->build();

        $analysis = (new PricingAlgorithm)->analyse($history);

        $this->assertSame([], $this->ofKind($analysis, Suggestion::LAST_MINUTE_DISCOUNT));
        $this->assertNotEmpty(array_filter($analysis->notes, fn (string $note): bool => str_contains($note, 'last-minute discount is unlikely')));
    }

    public function test_nights_booking_well_ahead_of_their_usual_pace_are_raised(): void
    {
        $builder = HistoryBuilder::on(self::TODAY)
            ->pastYear(fn (CarbonImmutable $day): bool => $day->day % 2 === 0, fn (CarbonImmutable $day): int => 3 + $day->day % 8);

        // Nights 30 to 59 are already two thirds booked, far ahead of the
        // usual nothing at this distance.
        foreach ([30, 34, 38, 42, 46, 50, 54] as $offset) {
            $builder->stayAhead($offset, 3, 25);
        }

        $analysis = (new PricingAlgorithm)->analyse($builder->build());

        $this->assertSame('ahead', $analysis->pace[1]['status']);

        $raises = array_filter(
            $this->ofKind($analysis, Suggestion::NIGHT_PRICE),
            fn (Suggestion $suggestion): bool => str_starts_with($suggestion->title, 'Raise'),
        );
        $this->assertNotEmpty($raises);

        foreach ($raises as $suggestion) {
            $this->assertStringContainsString('ahead of normal', $suggestion->reason);

            foreach ($suggestion->changes as $change) {
                $offset = (int) CarbonImmutable::parse(self::TODAY)->diffInDays(CarbonImmutable::parse($change['date']));
                $this->assertGreaterThanOrEqual(30, $offset);
                $this->assertLessThan(60, $offset);
                $this->assertGreaterThan($change['from'], $change['to']);
            }
        }
    }

    public function test_an_orphan_gap_shorter_than_the_minimum_stay_gets_a_lower_minimum_stay(): void
    {
        $history = HistoryBuilder::on(self::TODAY)
            ->minStay(3)
            ->pastYear(fn (CarbonImmutable $day): bool => $day->day % 2 === 0, 10)
            ->stayAhead(10, 5)
            ->stayAhead(17, 4)
            ->build();

        $analysis = (new PricingAlgorithm)->analyse($history);
        $gaps = $this->ofKind($analysis, Suggestion::GAP_NIGHT);

        $this->assertCount(1, $gaps);
        $this->assertSame(['from' => '2026-03-17', 'to' => '2026-03-18'], $gaps[0]->dates);
        $this->assertStringContainsString('minimum stay is 3 nights', $gaps[0]->reason);

        $stays = array_values(array_filter($gaps[0]->changes, fn (array $change): bool => $change['type'] === 'min_stay'));
        $this->assertSame(['2026-03-17', '2026-03-18'], array_column($stays, 'date'));
        $this->assertSame([3, 3], array_column($stays, 'from'));
        $this->assertSame([2, 2], array_column($stays, 'to'));
        $this->assertSame(2, $analysis->insight->metrics['gap_nights_next_60']);

        // Two nights soon: a modest discount too.
        $prices = array_values(array_filter($gaps[0]->changes, fn (array $change): bool => $change['type'] === 'nightly_price'));
        $this->assertCount(2, $prices);
        $this->assertSame(90.0, $prices[0]['to']);
    }

    public function test_the_floor_is_never_crossed(): void
    {
        $history = HistoryBuilder::on(self::TODAY)
            ->price(10000)
            ->floor(9500)
            ->minStay(3)
            ->pastYear(
                fn (CarbonImmutable $day): bool => $day->day % 2 === 0,
                fn (CarbonImmutable $day): int => $day->day % 10 < 3 ? $day->day % 3 : 20 + $day->day % 15,
            )
            ->stayAhead(10, 5)
            ->stayAhead(16, 4)
            ->build();

        $analysis = (new PricingAlgorithm)->analyse($history);
        $prices = $this->priceChanges($analysis);

        $this->assertNotEmpty($prices, 'There are discounts to clamp.');

        foreach ($prices as $change) {
            $this->assertGreaterThanOrEqual(9500, $change['apply']['to']);
            $this->assertNotSame($change['apply']['from'], $change['apply']['to']);
        }

        $this->assertSame([], array_filter($analysis->suggestions, fn (Suggestion $suggestion): bool => str_contains($suggestion->title, 'minimum nightly price')));
    }

    public function test_every_step_is_bounded_and_rounded_to_the_minor_unit(): void
    {
        $histories = [
            HistoryBuilder::on(self::TODAY)->price(13399)->pastYear(fn (CarbonImmutable $day): bool => in_array($day->dayOfWeek, [5, 6], true), 2)->build(),
            HistoryBuilder::on(self::TODAY)->price(9999)->minStay(4)->pastYear(fn (CarbonImmutable $day): bool => $day->day % 3 !== 0, fn (CarbonImmutable $day): int => $day->day % 5)->stayAhead(6, 2)->stayAhead(9, 6)->build(),
        ];

        $checked = 0;

        foreach ($histories as $history) {
            foreach ($this->priceChanges((new PricingAlgorithm)->analyse($history)) as $change) {
                $ratio = $change['apply']['to'] / $change['apply']['from'];
                $this->assertLessThanOrEqual(1.2001, $ratio);
                $this->assertGreaterThanOrEqual(0.7999, $ratio);
                $this->assertIsInt($change['apply']['to']);
                $this->assertSame(round($change['apply']['to'] / 100, 2), $change['to']);
                $checked++;
            }
        }

        $this->assertGreaterThan(0, $checked);
    }

    public function test_sparse_history_gives_notes_and_no_invented_numbers(): void
    {
        $history = HistoryBuilder::on(self::TODAY)
            ->minStay(3)
            ->stay('2025-11-14', 2, 12)
            ->stay('2026-01-09', 3, 30)
            ->stay('2026-02-06', 2, 5)
            ->stayAhead(10, 4)
            ->stayAhead(16, 3)
            ->build();

        $analysis = (new PricingAlgorithm)->analyse($history);
        $notes = implode("\n", $analysis->insight->dataNotes);

        $this->assertStringContainsString('no market or competitor data', $notes);
        $this->assertStringContainsString('Only 3 bookings', $notes);
        $this->assertStringContainsString('no price changes are suggested', $notes);
        $this->assertStringContainsString('seasonality (month by month) is not estimated', $notes);
        $this->assertNull($analysis->insight->metrics['weekend_premium_observed']);
        $this->assertSame([], $this->priceChanges($analysis));
        $this->assertSame([], $analysis->facts['months']);

        // The gap still gets its minimum stay, with no made-up estimate.
        $gaps = $this->ofKind($analysis, Suggestion::GAP_NIGHT);
        $this->assertCount(1, $gaps);
        $this->assertNull($gaps[0]->effect);
        $this->assertStringContainsString('Too few past stays', (string) $gaps[0]->dataMissing);
    }

    public function test_a_property_with_no_history_at_all_is_described_honestly(): void
    {
        $analysis = (new PricingAlgorithm)->analyse(HistoryBuilder::on(self::TODAY)->build());

        $this->assertSame([], $analysis->suggestions);
        $this->assertSame(0.0, $analysis->insight->metrics['occupancy_last_90']);
        $this->assertNull($analysis->insight->metrics['avg_lead_time_days']);
        $this->assertNull($analysis->insight->metrics['adr_last_90']);
        $this->assertStringContainsString('No past bookings', implode("\n", $analysis->insight->dataNotes));
    }

    public function test_the_same_method_gives_each_property_its_own_suggestions(): void
    {
        $weekendy = HistoryBuilder::on(self::TODAY, 'prop-weekend', 'Weekend Loft')
            ->pastYear(
                fn (CarbonImmutable $day): bool => in_array($day->dayOfWeek, [5, 6], true) ? $day->day % 10 !== 0 : $day->day % 3 === 0,
                fn (CarbonImmutable $day): int => 1 + $day->day % 4,
            )
            ->build();
        $gappy = HistoryBuilder::on(self::TODAY, 'prop-gaps', 'Gap House')
            ->minStay(3)
            ->pastYear(fn (CarbonImmutable $day): bool => $day->day % 2 === 0, 10)
            ->stayAhead(10, 5)
            ->stayAhead(17, 4)
            ->build();

        $algorithm = new PricingAlgorithm;
        $first = $algorithm->analyse($weekendy);
        $second = $algorithm->analyse($gappy);
        $combined = $algorithm->combine([$first, $second]);

        $this->assertNotEmpty($this->ofKind($first, Suggestion::WEEKEND_ADJUSTMENT));
        $this->assertSame([], $this->ofKind($first, Suggestion::GAP_NIGHT));
        $this->assertNotEmpty($this->ofKind($second, Suggestion::GAP_NIGHT));
        $this->assertSame([], $this->ofKind($second, Suggestion::WEEKEND_ADJUSTMENT));

        $ids = array_map(fn (Suggestion $suggestion): string => $suggestion->id, $combined['suggestions']);
        $this->assertSame($ids, array_values(array_unique($ids)));
        $this->assertSame(range(1, count($ids)), array_map(fn (Suggestion $suggestion): int => $suggestion->priority, $combined['suggestions']));
        $this->assertEqualsCanonicalizing(['prop-weekend', 'prop-gaps'], array_values(array_unique(array_map(fn (Suggestion $suggestion): string => $suggestion->propertyId, $combined['suggestions']))));
    }

    public function test_a_price_a_person_set_is_left_alone_and_one_the_bot_set_may_move(): void
    {
        $history = HistoryBuilder::on(self::TODAY)
            ->pastYear(
                fn (CarbonImmutable $day): bool => $day->day % 2 === 0,
                fn (CarbonImmutable $day): int => $day->day % 10 < 3 ? $day->day % 3 : 20 + $day->day % 15,
            )
            ->manualPrice(0, 12000)
            ->manualPrice(1, 11000, byAssistant: true)
            ->build();

        $analysis = (new PricingAlgorithm)->analyse($history);
        $dates = array_column($this->priceChanges($analysis), 'date');

        $this->assertNotContains('2026-03-02', $dates);
        $this->assertContains('2026-03-03', $dates);
        $this->assertStringContainsString('manual price a person set', implode("\n", $analysis->insight->dataNotes));
    }

    public function test_a_discount_the_bot_already_made_is_not_stacked_by_the_next_run(): void
    {
        $builder = fn (): HistoryBuilder => HistoryBuilder::on(self::TODAY)
            ->pastYear(
                fn (CarbonImmutable $day): bool => $day->day % 2 === 0,
                fn (CarbonImmutable $day): int => $day->day % 10 < 3 ? $day->day % 3 : 20 + $day->day % 15,
            )
            ->stayAhead(8, 4)
            ->stayAhead(15, 5);

        $first = (new PricingAlgorithm)->analyse($builder()->build());
        $discount = $this->ofKind($first, Suggestion::LAST_MINUTE_DISCOUNT)[0];

        // Accepted: those nights now carry the bot's own manual price.
        $accepted = $builder();
        $dates = [];

        foreach ($discount->changes as $change) {
            $offset = (int) CarbonImmutable::parse(self::TODAY)->diffInDays(CarbonImmutable::parse($change['date']));
            $accepted->manualPrice($offset, (int) round($change['to'] * 100), byAssistant: true);
            $dates[] = $change['date'];
        }

        $second = (new PricingAlgorithm)->analyse($accepted->build());
        $again = [];

        foreach ($this->ofKind($second, Suggestion::LAST_MINUTE_DISCOUNT) as $suggestion) {
            $again = array_merge($again, array_column($suggestion->changes, 'date'));
        }

        $this->assertNotEmpty($dates);
        $this->assertSame([], array_values(array_intersect($dates, $again)), 'The same discount is not suggested again on top of itself.');

        foreach ($this->priceChanges($second) as $change) {
            if (in_array($change['date'], $dates, true)) {
                $this->assertGreaterThanOrEqual(80.0, $change['to'], 'Never more than one step below the usual price.');
            }
        }

        // A night the bot took 10% off, now close enough for 15% off, goes
        // to 15% off its usual price, not 15% off the reduced one.
        $closer = (new PricingAlgorithm)->analyse($builder()->manualPrice(1, 9000, byAssistant: true)->build());
        $night = collect($this->priceChanges($closer))->firstWhere('date', '2026-03-03');

        $this->assertNotNull($night);
        $this->assertSame(90.0, (float) $night['from']);
        $this->assertSame(85.0, (float) $night['to']);
    }

    public function test_pricing_rules_that_already_do_the_job_are_not_doubled(): void
    {
        $history = HistoryBuilder::on(self::TODAY)
            ->pastYear(
                fn (CarbonImmutable $day): bool => $day->day % 2 === 0,
                fn (CarbonImmutable $day): int => $day->day % 10 < 3 ? $day->day % 3 : 20 + $day->day % 15,
            )
            ->minStay(3)
            ->stayAhead(4, 3)
            ->stayAhead(9, 4)
            ->rule('last_minute', 'Last-minute', 7)
            ->rule('gap_night', 'Gap filler')
            ->build();

        $analysis = (new PricingAlgorithm)->analyse($history);
        $notes = implode("\n", $analysis->notes);

        $this->assertSame([], $this->ofKind($analysis, Suggestion::LAST_MINUTE_DISCOUNT));
        $this->assertStringContainsString('The pricing rule "Last-minute" already lowers prices close to arrival (within 7 days)', $notes);

        // The gap still gets its shorter minimum stay, without a discount.
        $gap = $this->ofKind($analysis, Suggestion::GAP_NIGHT);
        $this->assertNotEmpty($gap);
        $this->assertSame(['min_stay'], array_values(array_unique(array_column($gap[0]->changes, 'type'))));
        $this->assertStringContainsString('The pricing rule "Gap filler" already prices gap nights', $notes);
    }

    public function test_settings_come_last_and_a_floor_is_suggested_only_under_every_price(): void
    {
        $history = HistoryBuilder::on(self::TODAY)
            ->pastYear(
                fn (CarbonImmutable $day): bool => $day->day % 2 === 0,
                fn (CarbonImmutable $day): int => $day->day % 10 < 3 ? $day->day % 3 : 20 + $day->day % 15,
            )
            ->build();

        $analysis = (new PricingAlgorithm)->analyse($history);
        $kinds = array_map(fn (Suggestion $suggestion): string => $suggestion->kind, $analysis->suggestions);
        $floor = $this->ofKind($analysis, Suggestion::SETTING);

        $this->assertNotEmpty($floor);
        $this->assertSame(Suggestion::SETTING, end($kinds));
        $this->assertSame('minimum_nightly_rate', $floor[0]->changes[0]['key']);
        $this->assertNull($floor[0]->changes[0]['from']);

        $lowest = min(array_map(fn (array $change): int => $change['apply']['to'], $this->priceChanges($analysis)));
        $this->assertLessThanOrEqual($lowest, $floor[0]->changes[0]['apply']['to']);
        $this->assertSame(0, $floor[0]->changes[0]['apply']['to'] % 100, 'A floor is a whole amount.');
    }

    public function test_automatic_strategies_that_already_do_the_job_are_not_doubled(): void
    {
        $history = HistoryBuilder::on(self::TODAY)
            ->mode('automatic', ['last_minute_decay' => ['enabled' => true]])
            ->pastYear(
                fn (CarbonImmutable $day): bool => $day->day % 2 === 0,
                fn (CarbonImmutable $day): int => $day->day % 10 < 3 ? $day->day % 3 : 20 + $day->day % 15,
            )
            ->build();

        $analysis = (new PricingAlgorithm)->analyse($history);

        $this->assertSame([], $this->ofKind($analysis, Suggestion::LAST_MINUTE_DISCOUNT));
        $this->assertStringContainsString('last-minute decay already', implode("\n", $analysis->notes));
    }

    public function test_the_api_shape_leaves_out_what_only_applying_needs(): void
    {
        $history = HistoryBuilder::on(self::TODAY)
            ->minStay(3)
            ->pastYear(fn (CarbonImmutable $day): bool => $day->day % 2 === 0, 10)
            ->stayAhead(10, 5)
            ->stayAhead(17, 4)
            ->build();

        $shown = (new PricingAlgorithm)->analyse($history)->suggestions[0]->toArray();

        $this->assertSame(['id', 'property_id', 'property_name', 'currency', 'kind', 'title', 'reason', 'dates', 'changes', 'effect', 'data_missing', 'priority'], array_keys($shown));

        foreach ($shown['changes'] as $change) {
            $this->assertArrayNotHasKey('apply', $change);
        }
    }

    /**
     * @return list<Suggestion>
     */
    private function ofKind(PropertyAnalysis $analysis, string $kind): array
    {
        return array_values(array_filter($analysis->suggestions, fn (Suggestion $suggestion): bool => $suggestion->kind === $kind));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function priceChanges(PropertyAnalysis $analysis): array
    {
        $changes = [];

        foreach ($analysis->suggestions as $suggestion) {
            foreach ($suggestion->changes as $change) {
                if ($change['type'] === 'nightly_price') {
                    $changes[] = $change;
                }
            }
        }

        return $changes;
    }
}
