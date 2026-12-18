<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant;

use App\Domain\Pricing\Assistant\Data\FutureNight;
use App\Domain\Pricing\Assistant\Data\PropertyAnalysis;
use App\Domain\Pricing\Assistant\Data\PropertyHistory;
use App\Domain\Pricing\Assistant\Data\PropertyInsight;
use App\Domain\Pricing\Assistant\Data\Suggestion;
use App\Domain\Pricing\Assistant\Data\SuggestionEffect;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One property read the pricing bot's way. The method is described on
 * {@see PricingAlgorithm}; this is where it is worked through.
 *
 * Every night is claimed by at most one price suggestion and one minimum
 * stay suggestion, in this order: gaps, last-minute nights, booking pace,
 * weekends, far-out nights. So two suggestions never write the same night,
 * and accepting any selection of them applies each exactly as shown.
 */
final class PropertyAnalyser
{
    /** The largest step one suggestion moves a price, in percent. */
    public const MAX_STEP = 20;

    /** Pace windows, in nights. */
    private const WINDOW = 30;

    private const WINDOWS = 3;

    private readonly DemandModel $model;

    /** @var list<FutureNight> */
    private readonly array $future;

    private readonly int $horizon;

    private readonly string $currency;

    /** @var array<int, float> */
    private array $chances = [];

    /** @var list<array<string, mixed>> */
    private array $pace = [];

    /** @var list<array<string, mixed>> */
    private array $gaps = [];

    /** @var array<string, true> */
    private array $priceClaimed = [];

    /** @var array<string, true> */
    private array $stayClaimed = [];

    /** @var list<Suggestion> */
    private array $suggestions = [];

    /** @var list<string> */
    private array $notes = [];

    /** How close to arrival counts as last-minute here, in days; null without lead times. */
    private ?int $lastMinute = null;

    public function __construct(private readonly PropertyHistory $history, int $horizon)
    {
        $this->model = new DemandModel($history);
        $this->future = array_values($history->future);
        $this->horizon = max(0, min($horizon, count($this->future)));
        $this->currency = $history->currency;
    }

    public function analyse(): PropertyAnalysis
    {
        $this->readPace();
        $this->readGaps();
        $this->lastMinute = $this->model->leads === []
            ? null
            : (int) DemandModel::clamp((float) $this->model->leadPercentile(0.25), 3, 14);

        if ($this->history->hasListing() && $this->horizon > 0) {
            $this->suggestGaps();

            if ($this->model->supportsPrices()) {
                $this->suggestLastMinute();
                $this->suggestPace();
                $this->suggestWeekend();
                $this->suggestFarOut();
            }

            $this->suggestMinimumStays();
            $this->suggestSettings();
        }

        return new PropertyAnalysis(
            history: $this->history,
            insight: $this->insight(),
            suggestions: $this->ordered(),
            pace: $this->pace,
            gaps: $this->gaps,
            nights: $this->nightsTable(),
            facts: $this->facts(),
            notes: $this->notes,
        );
    }

    // -----------------------------------------------------------------
    // Reading the calendar
    // -----------------------------------------------------------------

    /**
     * How full each 30-night window ahead is now, against how full the same
     * nights usually are this far out.
     */
    private function readPace(): void
    {
        if ($this->model->occupancy === null || $this->model->nightLeads === []) {
            return;
        }

        for ($window = 0; $window < self::WINDOWS; $window++) {
            $start = $window * self::WINDOW;
            $end = min($start + self::WINDOW, count($this->future));

            if ($start >= $end) {
                break;
            }

            $sold = 0;
            $sellable = 0;
            $expected = 0.0;
            $open = 0;

            for ($i = $start; $i < $end; $i++) {
                $night = $this->future[$i];
                $units = $night->sellable();

                if ($units <= 0) {
                    continue;
                }

                $sold += $night->sold;
                $sellable += $units;
                $open += $night->open;
                $expected += $units * ($this->model->finalOccupancy($night->date) ?? 0.0) * ($this->model->bookedBy($i) ?? 0.0);
            }

            if ($sellable === 0) {
                continue;
            }

            $booked = $sold / $sellable;
            $usual = $expected / $sellable;

            $status = match (true) {
                $booked >= $usual + 0.15 && $booked >= 1.3 * $usual => 'ahead',
                $booked <= $usual - 0.15 && $booked <= 0.7 * $usual => 'behind',
                default => 'normal',
            };

            $this->pace[$window] = [
                'window' => $window,
                'from' => $this->future[$start]->date,
                'to' => $this->future[$end - 1]->date,
                'booked' => round($booked, 3),
                'usual' => round($usual, 3),
                'status' => $status,
                'open_nights' => $open,
                'factor' => DemandModel::clamp(($booked + 0.05) / ($usual + 0.05), 0.5, 1.6),
            ];
        }
    }

    /**
     * Runs of open nights shut in by booked or closed nights on both sides
     * (tonight counts as shut in on the left: the night before is over).
     */
    private function readGaps(): void
    {
        $count = count($this->future);
        $i = 0;

        while ($i < $count) {
            if (! $this->future[$i]->isOpen()) {
                $i++;

                continue;
            }

            $start = $i;

            while ($i < $count && $this->future[$i]->isOpen()) {
                $i++;
            }

            $end = $i - 1;

            // Open up to the last night read: not shut in on the right.
            if ($i >= $count) {
                break;
            }

            $length = $end - $start + 1;
            $first = $this->future[$start];

            $this->gaps[] = [
                'start' => $start,
                'from' => $first->date,
                'to' => $this->future[$end]->date,
                'nights' => $length,
                'min_stay' => $first->minStay,
                'orphan' => $length < $first->minStay,
                'closed_to_arrival' => $first->closedToArrival,
            ];
        }
    }

    // -----------------------------------------------------------------
    // Suggestions
    // -----------------------------------------------------------------

    /**
     * Gaps shorter than the minimum stay can never be booked as they are:
     * lower the minimum stay on them to the gap's length and, for one or
     * two nights soon, take a little off.
     */
    private function suggestGaps(): void
    {
        $gapRule = $this->history->rule('gap_night', 'orphan_night');
        $automaticFill = ($this->history->isAutomatic() && $this->history->strategyEnabled('gap_fill')) || $gapRule !== null;
        $ruleNoted = false;

        foreach ($this->gaps as $gap) {
            if (! $gap['orphan'] || $gap['start'] >= $this->horizon) {
                continue;
            }

            $length = $gap['nights'];
            $first = $this->future[$gap['start']];
            $span = Wording::span($gap['from'], $gap['to']);

            if ($gap['closed_to_arrival']) {
                $this->notes[] = sprintf('The %s gap on %s is closed to arrival, so the bot leaves it.', Wording::nights($length), $span);

                continue;
            }

            if ($first->hasPersonMinStay()) {
                $this->notes[] = sprintf('The %s gap on %s has a minimum stay a person set by hand, so the bot leaves it.', Wording::nights($length), $span);

                continue;
            }

            $stays = [];
            $moves = [];
            $discount = $length <= 2 && $gap['start'] <= 45 && $this->model->supportsPrices() && ! $automaticFill
                ? ($length === 1 ? 15 : 10)
                : 0;

            for ($i = $gap['start']; $i < $gap['start'] + $length; $i++) {
                $night = $this->future[$i];

                if ($night->minStay > $length && ! $night->hasPersonMinStay() && ! isset($this->stayClaimed[$night->date])) {
                    $stays[] = $i;
                }

                if ($discount > 0 && $this->priceable($night)) {
                    $to = $this->target($night, -$discount);

                    if ($to !== null) {
                        $moves[] = [$i, $to];
                    }
                }
            }

            if ($stays === []) {
                continue;
            }

            if ($gapRule !== null && ! $ruleNoted) {
                $this->notes[] = sprintf('The pricing rule "%s" already prices gap nights, so the bot only lowers the minimum stay on them.', $gapRule['name']);
                $ruleNoted = true;
            }

            $changes = array_merge(
                array_map(fn (int $i): array => $this->stayChange($i, $length), $stays),
                array_map(fn (array $move): array => $this->priceChange($move[0], $move[1]), $moves),
            );

            $title = $length === 1
                ? sprintf('Open the 1-night gap on %s', Wording::day($gap['from']))
                : sprintf('Fill the %d-night gap, %s', $length, $span);

            if ($moves !== []) {
                $title .= sprintf(' with %d%% off', $discount);
            }

            $reason = $length === 1
                ? sprintf(
                    'The night of %s sits between two bookings, but the minimum stay is %d nights, so nobody can book it. '
                    .'Lowering the minimum stay to 1 for that night lets a 1-night stay fill the gap%s',
                    $span,
                    $gap['min_stay'],
                    $moves === [] ? '.' : sprintf(', and %d%% off makes that likelier.', $discount),
                )
                : sprintf(
                    'The %s from %s sit between two bookings, but the minimum stay is %d nights, so nobody can book them. '
                    .'Lowering the minimum stay to %d for these nights lets a %d-night stay fill the gap%s',
                    Wording::nights($length),
                    $span,
                    $gap['min_stay'],
                    $length,
                    $length,
                    $moves === [] ? '.' : sprintf(', and %d%% off makes that likelier.', $discount),
                );

            [$effect, $missing] = $this->gapEffect($gap, $moves, $discount);
            $score = $this->urgency($gap['start']) * max(
                $effect?->revenueChange ?? 0.0,
                // A night nobody can book earns nothing: opening it is worth
                // a good share of its price even without an estimate.
                0.5 * $this->sumMajor(array_map(fn (int $i): int => $this->future[$i]->price, range($gap['start'], $gap['start'] + $length - 1))),
            );

            foreach ($stays as $i) {
                $this->stayClaimed[$this->future[$i]->date] = true;
            }

            foreach ($moves as [$i]) {
                $this->priceClaimed[$this->future[$i]->date] = true;
            }

            $this->add(Suggestion::GAP_NIGHT, $title, $reason, ['from' => $gap['from'], 'to' => $gap['to']], $changes, $effect, $missing, $score);
        }
    }

    /**
     * @param  array<string, mixed>  $gap
     * @param  list<array{0: int, 1: int}>  $moves
     * @return array{0: SuggestionEffect|null, 1: string|null}
     */
    private function gapEffect(array $gap, array $moves, int $discount): array
    {
        $length = (int) $gap['nights'];
        $short = $this->model->staysAtMost($length);
        $total = $this->model->pastStays;
        $pct = $moves === [] ? null : (float) -$discount;

        if ($short >= 3 && $total > 0 && $this->model->supportsPrices()) {
            // The gap sells as one short stay: the chance an open night this
            // close sells, times the share of stays that are this short.
            $chance = $this->chance($gap['start']) * ($short / $total);
            $chance = $discount > 0 ? DemandModel::chanceAfter($chance, -$discount / 100) : $chance;
            $prices = [];

            for ($i = $gap['start']; $i < $gap['start'] + $length; $i++) {
                $prices[$i] = $this->future[$i]->price;
            }

            foreach ($moves as [$i, $to]) {
                $prices[$i] = $to;
            }

            $revenue = $chance * array_sum($prices);

            return [new SuggestionEffect(
                priceChangePct: $pct,
                occupancyChangePts: round($chance * 100, 1),
                revenueChange: round($revenue / 10 ** Money::exponent($this->currency), 2),
                confidence: $this->model->dataLevel() === 'high' ? SuggestionEffect::MEDIUM : SuggestionEffect::LOW,
                basis: sprintf(
                    'No stay fits these nights now, so they earn nothing as they are. %d of %d past stays here were %s or shorter; '
                    .'with the usual chance of an open night this close selling, that gives about %s for the gap.%s',
                    $short,
                    $total,
                    Wording::nights($length),
                    Wording::percent($chance),
                    $discount > 0 ? ' The effect of the discount is an assumption (elasticity -1.5), not measured here.' : '',
                ),
            ), null];
        }

        $missing = sprintf(
            'Too few past stays of %s or less here (%d) to estimate how likely the gap is to sell.',
            Wording::nights($length),
            $short,
        );

        if ($pct === null) {
            return [null, $missing];
        }

        return [new SuggestionEffect(
            priceChangePct: $pct,
            occupancyChangePts: null,
            revenueChange: null,
            confidence: SuggestionEffect::LOW,
            basis: 'No stay fits these nights now, so they earn nothing as they are. There is no estimate of how likely they are to sell.',
        ), $missing];
    }

    /**
     * Empty nights inside the window when guests here still book late: a
     * modest discount, a step deeper for the last three nights.
     */
    private function suggestLastMinute(): void
    {
        if ($this->lastMinute === null) {
            return;
        }

        if ($this->history->isAutomatic() && $this->history->strategyEnabled('last_minute_decay')) {
            $this->notes[] = 'Automatic pricing\'s last-minute decay already lowers empty nights close to arrival, so the bot adds no last-minute discount.';

            return;
        }

        $rule = $this->history->rule('last_minute');

        if ($rule !== null) {
            $this->notes[] = sprintf(
                'The pricing rule "%s" already lowers prices close to arrival%s, so the bot adds no last-minute discount of its own.',
                $rule['name'],
                $rule['window_days'] === null ? '' : sprintf(' (within %d days)', $rule['window_days']),
            );

            return;
        }

        $window = $this->lastMinute;
        $late = $this->model->countBookedWithin($window);
        $share = (float) $this->model->shareBookedWithin($window);

        if ($late < 2 || $share < 0.10) {
            $this->notes[] = sprintf(
                'Only %s of bookings here (%d of %d) were made %d days or less before arrival, so a last-minute discount is unlikely to win one; none is suggested.',
                Wording::percent($share),
                $late,
                count($this->model->leads),
                $window,
            );

            return;
        }

        $tiers = [15 => [], 10 => []];

        for ($i = 0; $i < min($window, $this->horizon); $i++) {
            $night = $this->future[$i];

            if (! $this->priceable($night)) {
                continue;
            }

            $tiers[$i <= 2 ? 15 : 10][] = $i;
        }

        foreach ($tiers as $percent => $indices) {
            foreach ($this->runs($indices, 14) as $run) {
                $moves = $this->moves($run, -$percent);

                if ($moves === []) {
                    continue;
                }

                $from = $this->future[$moves[0][0]]->date;
                $to = $this->future[$moves[count($moves) - 1][0]]->date;

                $this->priceSuggestion(
                    Suggestion::LAST_MINUTE_DISCOUNT,
                    $moves,
                    sprintf('Last-minute: %d%% off %s, %s', $percent, Wording::nights(count($moves)), Wording::span($from, $to)),
                    sprintf(
                        'These nights are still empty and arrival is %d days away or less. Here, %s of bookings (%d of %d) were made that late, '
                        .'so a lower price can still win one before the nights are lost.',
                        $window,
                        Wording::percent($share),
                        $late,
                        count($this->model->leads),
                    ),
                );
            }
        }
    }

    /**
     * Windows well ahead of their usual pace: raise what is still open.
     * Windows well behind it as arrival comes closer: lower.
     */
    private function suggestPace(): void
    {
        if ($this->history->isAutomatic() && $this->history->strategyEnabled('occupancy_pacing')) {
            $this->notes[] = 'Automatic pricing\'s occupancy pacing already moves prices with the booking pace, so the bot adds no pace changes.';

            return;
        }

        $reach = max(21, (int) ($this->model->leadPercentile(0.75) ?? 0));

        foreach ($this->pace as $row) {
            if ($row['status'] === 'normal') {
                continue;
            }

            $ahead = $row['status'] === 'ahead';
            $distance = abs((float) $row['booked'] - (float) $row['usual']);
            $percent = (int) min(self::MAX_STEP, max(5, 5 * round($distance * 10)));
            $candidates = [];
            $start = $row['window'] * self::WINDOW;
            $end = min($start + self::WINDOW, $this->horizon);

            for ($i = $start; $i < $end; $i++) {
                $night = $this->future[$i];

                if (! $this->priceable($night)) {
                    continue;
                }

                if ($ahead ? $this->chance($i) >= 0.5 : ($i <= $reach && $this->chance($i) <= 0.45)) {
                    $candidates[] = $i;
                }
            }

            // One suggestion per window: its open nights move together.
            foreach ($this->runs($candidates, self::WINDOW) as $run) {
                $moves = $this->moves($run, $ahead ? $percent : -$percent);

                if ($moves === []) {
                    continue;
                }

                $from = $this->future[$moves[0][0]]->date;
                $to = $this->future[$moves[count($moves) - 1][0]]->date;
                $label = count($moves) === 1 ? Wording::day($from) : Wording::nights(count($moves)).', '.Wording::span($from, $to);

                $this->priceSuggestion(
                    Suggestion::NIGHT_PRICE,
                    $moves,
                    sprintf('%s %s by %d%%', $ahead ? 'Raise' : 'Lower', count($moves) === 1 ? $label : $label.',', $percent),
                    $ahead
                        ? sprintf(
                            'Nights from %s are already %s booked. At this point they are usually about %s booked, so they are selling well ahead of normal. '
                            .'A higher price on the nights still open should still fill them and earn more for each.',
                            Wording::span($row['from'], $row['to']),
                            Wording::percent((float) $row['booked']),
                            Wording::percent((float) $row['usual']),
                        )
                        : sprintf(
                            'Nights from %s are only %s booked; by now they are usually about %s booked. '
                            .'With arrival getting closer, a lower price gives the open nights a better chance to sell.',
                            Wording::span($row['from'], $row['to']),
                            Wording::percent((float) $row['booked']),
                            Wording::percent((float) $row['usual']),
                        ),
                );
            }
        }
    }

    /**
     * When weekends book clearly more (or less) than weekdays and prices do
     * not show it, move the open weekend nights beyond the last-minute
     * window.
     */
    private function suggestWeekend(): void
    {
        $premium = $this->model->weekendPremium;

        if ($premium === null) {
            return;
        }

        if ($this->history->isAutomatic() && $this->history->strategyEnabled('weekday_premiums')) {
            return;
        }

        $pricePremium = $this->weekendPricePremium();

        if ($pricePremium === null) {
            return;
        }

        $days = $this->history->weekendDays();
        $from = max($this->lastMinute ?? 7, 1);

        if ($premium >= 0.15) {
            $target = min(self::MAX_STEP / 100, $premium / 2);
            $gap = $target - $pricePremium;

            if ($gap < 0.05) {
                return;
            }

            $percent = (int) min(self::MAX_STEP, max(5, 5 * round($gap * 20)));
        } elseif ($premium <= -0.15 && $pricePremium >= 0.05) {
            $percent = -(int) min(self::MAX_STEP, max(5, 5 * round(min($pricePremium, abs($premium) / 2) * 20)));
        } else {
            return;
        }

        $candidates = [];

        for ($i = $from; $i < $this->horizon; $i++) {
            $night = $this->future[$i];

            if (! in_array((int) CarbonImmutable::parse($night->date)->dayOfWeek, $days, true) || ! $this->priceable($night)) {
                continue;
            }

            $after = $this->target($night, $percent);

            if ($after === null) {
                continue;
            }

            $q0 = $this->chance($i);
            $q1 = DemandModel::chanceAfter($q0, $night->price > 0 ? $after / $night->price - 1 : 0.0);

            // Only nights where the move is expected to pay on its own.
            if ($after * $q1 > $night->price * $q0) {
                $candidates[] = $i;
            }
        }

        $moves = $this->moves($candidates, $percent);

        if ($moves === []) {
            if ($percent > 0) {
                $this->notes[] = sprintf(
                    '%s book %s more than other nights here, but at the occupancy expected for the open ones a higher price is not expected to earn more, so none is suggested.',
                    Wording::weekend($days),
                    Wording::percent($premium),
                );
            }

            return;
        }

        $first = $this->future[$moves[0][0]]->date;
        $last = $this->future[$moves[count($moves) - 1][0]]->date;
        $raise = $percent > 0;

        $this->priceSuggestion(
            Suggestion::WEEKEND_ADJUSTMENT,
            $moves,
            sprintf('%s weekend nights by %d%%', $raise ? 'Raise' : 'Lower', abs($percent)),
            sprintf(
                'Over the past year, %s were %s booked against %s on other nights (%s %s), but weekend prices are %s %s weekday prices now. '
                .'This %s the %s open from %s.',
                Wording::weekend($days),
                Wording::percent($this->model->weekendOccupancy),
                Wording::percent($this->model->weekdayOccupancy),
                Wording::percent(abs($premium)),
                $raise ? 'more' : 'less',
                Wording::percent(abs($pricePremium)),
                $pricePremium >= 0 ? 'above' : 'below',
                $raise ? 'charges for that demand on' : 'brings down',
                Wording::nights(count($moves)),
                Wording::span($first, $last),
            ),
        );
    }

    /**
     * Nights further out than guests usually book: a premium when they are
     * already selling early, otherwise leave them (and say why).
     */
    private function suggestFarOut(): void
    {
        $far = max(30, (int) ($this->model->leadPercentile(0.9) ?? 0));

        if ($far + 1 >= count($this->future)) {
            return;
        }

        if ($this->history->isAutomatic() && $this->history->strategyEnabled('early_booking')) {
            return;
        }

        if ($this->history->rule('early_booking') !== null) {
            return;
        }

        $sold = 0;
        $sellable = 0;
        $expected = 0.0;

        for ($i = $far + 1; $i < count($this->future); $i++) {
            $night = $this->future[$i];
            $sold += $night->sold;
            $sellable += $night->sellable();
            $expected += $night->sellable() * ($this->model->finalOccupancy($night->date) ?? 0.0) * ($this->model->bookedBy($i) ?? 0.0);
        }

        if ($sellable === 0) {
            return;
        }

        $booked = $sold / $sellable;
        $usual = $expected / $sellable;

        if ($sold < 2 || $booked < $usual + 0.10 || $booked < 1.5 * $usual) {
            $this->notes[] = sprintf(
                'Nights more than %d days ahead usually book later here, so the bot leaves their prices alone for now.',
                $far,
            );

            return;
        }

        $candidates = [];

        for ($i = $far + 1; $i < $this->horizon; $i++) {
            if ($this->priceable($this->future[$i]) && $this->chance($i) >= 0.5) {
                $candidates[] = $i;
            }
        }

        $moves = $this->moves($candidates, 10);

        if ($moves === []) {
            return;
        }

        $this->priceSuggestion(
            Suggestion::FAR_OUT_PREMIUM,
            $moves,
            sprintf('Raise far-out nights by 10%% (%s)', Wording::nights(count($moves))),
            sprintf(
                'Nights more than %d days ahead are already %s booked, where usually about %s are by now: guests are booking them early. '
                .'10%% more on the open ones should still sell them.',
                $far,
                Wording::percent($booked),
                Wording::percent($usual),
            ),
        );
    }

    /**
     * Minimum stays the stay lengths here argue for: shorter in the next
     * two weeks when guests mostly book the minimum and book late; two
     * nights for weekend arrivals when weekend stays are mostly longer.
     */
    private function suggestMinimumStays(): void
    {
        $minimum = $this->history->defaultMinStay;
        $stays = $this->model->pastStays;

        if ($stays < 8) {
            return;
        }

        if ($minimum >= 2) {
            $atMinimum = $this->model->staysOf($minimum);
            $share = $atMinimum / $stays;
            $late = $this->lastMinute !== null ? (float) $this->model->shareBookedWithin($this->lastMinute) : 0.0;

            if ($share < 0.40 || $late < 0.10) {
                return;
            }

            $shorter = $minimum - 1;
            $candidates = [];

            for ($i = 0; $i < min(14, $this->horizon); $i++) {
                $night = $this->future[$i];

                if (! $night->isOpen() || $night->closedToArrival || $night->minStayOverride !== null
                    || $night->minStay !== $minimum || isset($this->stayClaimed[$night->date])
                    || $this->openRun($i) < $shorter) {
                    continue;
                }

                $candidates[] = $i;
            }

            if ($candidates === []) {
                return;
            }

            $changes = array_map(fn (int $i): array => $this->stayChange($i, $shorter), $candidates);
            $from = $this->future[$candidates[0]]->date;
            $to = $this->future[$candidates[count($candidates) - 1]]->date;

            foreach ($candidates as $i) {
                $this->stayClaimed[$this->future[$i]->date] = true;
            }

            $this->add(
                Suggestion::MIN_STAY,
                sprintf('Allow %d-night stays in the next 14 days', $shorter),
                sprintf(
                    '%s of stays here (%d of %d) are exactly the %d-night minimum, so the minimum may be turning shorter stays away, '
                    .'and %s of bookings are made %d days or less before arrival. %s, '
                    .'a %d-night minimum gives shorter stays a chance before the nights are lost.',
                    Wording::percent($share),
                    $atMinimum,
                    $stays,
                    $minimum,
                    Wording::percent($late),
                    (int) $this->lastMinute,
                    count($candidates) === 1
                        ? sprintf('For arrivals on %s, the one night still open for it', Wording::day($from))
                        : sprintf('For arrivals on the %s still open from %s', Wording::nights(count($candidates)), Wording::span($from, $to)),
                    $shorter,
                ),
                ['from' => $from, 'to' => $to],
                $changes,
                null,
                'Habitat cannot see how many shorter stays the current minimum turned away, so there is no estimate.',
                0.015 * $this->urgency($candidates[0]) * $this->sumMajor(array_map(fn (int $i): int => $this->future[$i]->price, $candidates)),
            );

            return;
        }

        $premium = $this->model->weekendPremium;
        $weekendStays = $this->model->weekendStays($this->history->stays);
        $longer = count(array_filter($weekendStays, fn ($stay): bool => $stay->nights() >= 2));

        if ($premium === null || $premium < 0.15 || count($weekendStays) < 8 || $longer / count($weekendStays) < 0.70) {
            return;
        }

        $days = $this->history->weekendDays();
        $candidates = [];

        for ($i = max($this->lastMinute ?? 7, 1); $i < $this->horizon; $i++) {
            $night = $this->future[$i];

            if (! $night->isOpen() || $night->minStayOverride !== null || $night->minStay !== 1
                || isset($this->stayClaimed[$night->date])
                || ! in_array((int) CarbonImmutable::parse($night->date)->dayOfWeek, $days, true)
                || $this->openRun($i) < 2) {
                continue;
            }

            $candidates[] = $i;
        }

        if ($candidates === []) {
            return;
        }

        foreach ($candidates as $i) {
            $this->stayClaimed[$this->future[$i]->date] = true;
        }

        $from = $this->future[$candidates[0]]->date;
        $to = $this->future[$candidates[count($candidates) - 1]]->date;

        $this->add(
            Suggestion::MIN_STAY,
            'Minimum 2 nights for weekend arrivals',
            sprintf(
                '%s are the busiest here, and %s of stays that include one (%d of %d) were 2 nights or more. '
                .'A 1-night booking can block a longer stay; a 2-night minimum on the %s open for arrival from %s protects them.',
                Wording::weekend($days),
                Wording::percent($longer / count($weekendStays)),
                $longer,
                count($weekendStays),
                Wording::nights(count($candidates)),
                Wording::span($from, $to),
            ),
            ['from' => $from, 'to' => $to],
            array_map(fn (int $i): array => $this->stayChange($i, 2), $candidates),
            null,
            'Habitat cannot see the longer stays a 1-night booking turned away, so there is no estimate.',
            0.02 * $this->sumMajor(array_map(fn (int $i): int => $this->future[$i]->price, $candidates)),
        );
    }

    /**
     * Settings worth turning on, only ones the Pricing page has: a minimum
     * nightly price when discounts are suggested and there is none, and the
     * automatic strategies that match what the data shows.
     */
    private function suggestSettings(): void
    {
        $lowered = array_filter($this->suggestions, fn (Suggestion $suggestion): bool => $this->lowers($suggestion));

        if ($this->history->floor === null && $lowered !== []) {
            $this->suggestFloor($lowered);
        }

        if ($this->history->mode === 'off') {
            return;
        }

        $late = $this->lastMinute !== null ? (float) $this->model->shareBookedWithin($this->lastMinute) : 0.0;
        $orphans = array_filter($this->gaps, fn (array $gap): bool => $gap['orphan'] && $gap['start'] < $this->horizon);
        $automatic = $this->history->isAutomatic();
        $effect = $automatic
            ? 'With Automatic on, it starts changing prices from its next run.'
            : 'In Suggest only, it shows its prices on the Pricing page without changing any.';

        $candidates = [
            'gap_fill' => [
                $orphans !== [],
                'Gap and orphan nights',
                sprintf('There %s %d gap%s ahead too short to book as things are. This strategy prices short gaps lower on its own. %s', count($orphans) === 1 ? 'is' : 'are', count($orphans), count($orphans) === 1 ? '' : 's', $effect),
            ],
            'last_minute_decay' => [
                $late >= 0.10 && $this->model->countBookedWithin((int) $this->lastMinute) >= 2,
                'Last-minute decay',
                sprintf('%s of bookings here are made %d days or less before arrival. This strategy lowers empty nights step by step as they get close. %s', Wording::percent($late), (int) $this->lastMinute, $effect),
            ],
            'weekday_premiums' => [
                ($this->model->weekendPremium ?? 0.0) >= 0.15,
                'Weekend and weekday premiums',
                sprintf('%s book %s more than other nights here. This strategy adds a premium on them. %s', Wording::weekend($this->history->weekendDays()), Wording::percent($this->model->weekendPremium), $effect),
            ],
        ];

        $covered = [
            'gap_fill' => $this->history->rule('gap_night', 'orphan_night') !== null,
            'last_minute_decay' => $this->history->rule('last_minute') !== null,
        ];

        foreach ($candidates as $key => [$wanted, $label, $reason]) {
            if (! $wanted || $this->history->strategyEnabled($key) || ($covered[$key] ?? false)) {
                continue;
            }

            $this->add(
                Suggestion::SETTING,
                sprintf('Turn on %s', strtolower($label)),
                $reason,
                null,
                [[
                    'type' => 'setting',
                    'key' => 'strategies.'.$key.'.enabled',
                    'label' => $label.' (automatic pricing)',
                    'from' => false,
                    'to' => true,
                    'apply' => ['property_id' => $this->history->propertyId, 'key' => 'strategies.'.$key.'.enabled', 'from' => false, 'to' => true],
                ]],
                null,
                null,
                0.0,
            );
        }
    }

    /**
     * @param  array<int, Suggestion>  $lowered
     */
    private function suggestFloor(array $lowered): void
    {
        $paid = [];

        foreach ($this->history->past as $night) {
            if ($night->sold > 0 && $night->revenue > 0) {
                $paid[] = intdiv($night->revenue, $night->sold);
            }
        }

        if (count($paid) < 10) {
            $this->notes[] = 'There is no minimum nightly price. The bot would suggest one from what guests paid, but there are too few paid nights to go on.';

            return;
        }

        sort($paid);
        $floor = (int) DemandModel::percentile($paid, 0.10);

        // Never above a price suggested here or charged for an open night
        // ahead now, so setting it moves nothing by itself.
        foreach ($lowered as $suggestion) {
            foreach ($suggestion->changes as $change) {
                if ($change['type'] === 'nightly_price') {
                    $floor = min($floor, (int) $change['apply']['to']);
                }
            }
        }

        for ($i = 0; $i < $this->horizon; $i++) {
            if ($this->future[$i]->isOpen()) {
                $floor = min($floor, $this->future[$i]->price);
            }
        }

        $unit = 10 ** Money::exponent($this->currency);
        $floor = intdiv($floor, $unit) * $unit;

        if ($floor <= 0) {
            return;
        }

        $this->add(
            Suggestion::SETTING,
            sprintf('Set a minimum nightly price of %s', Wording::money($floor, $this->currency)),
            sprintf(
                'There is no minimum nightly price here, and some suggestions lower prices. A minimum stops any discount, by hand, by the bot or by automatic pricing, '
                .'from going below it. %s is below 90%% of the nightly rates guests paid here in the past year, and below every price open or suggested in the next %d days, '
                .'so setting it changes no price now.',
                Wording::money($floor, $this->currency),
                $this->horizon,
            ),
            null,
            [[
                'type' => 'setting',
                'key' => 'minimum_nightly_rate',
                'label' => 'Minimum nightly price',
                'from' => null,
                'to' => Wording::major($floor, $this->currency),
                'apply' => ['property_id' => $this->history->propertyId, 'key' => 'minimum_nightly_rate', 'from' => null, 'to' => $floor],
            ]],
            null,
            null,
            0.0,
        );
    }

    // -----------------------------------------------------------------
    // Building suggestions
    // -----------------------------------------------------------------

    /**
     * A price suggestion, kept only when it is expected to earn more.
     *
     * @param  list<array{0: int, 1: int}>  $moves
     */
    private function priceSuggestion(string $kind, array $moves, string $title, string $reason): void
    {
        $revenue = 0.0;
        $points = 0.0;
        $units = 0;
        $change = 0.0;

        foreach ($moves as [$i, $to]) {
            $night = $this->future[$i];
            $q0 = $this->chance($i);
            $step = $night->price > 0 ? $to / $night->price - 1 : 0.0;
            $q1 = DemandModel::chanceAfter($q0, $step);

            $revenue += $night->open * ($to * $q1 - $night->price * $q0);
            $points += $night->open * ($q1 - $q0);
            $units += $night->open;
            $change += $step;
        }

        if ($revenue <= 0 || $units === 0) {
            return;
        }

        $major = $revenue / 10 ** Money::exponent($this->currency);
        $level = $this->model->dataLevel();

        foreach ($moves as [$i]) {
            if ($this->future[$i]->basis() !== $this->future[$i]->price) {
                $reason .= ' Nights whose price an accepted suggestion already set are measured from their usual price, so changes do not pile up.';

                break;
            }
        }
        $effect = new SuggestionEffect(
            priceChangePct: round($change / count($moves) * 100, 1),
            occupancyChangePts: round($points / $units * 100, 1),
            revenueChange: round($major, 2),
            confidence: $level === 'high' ? SuggestionEffect::MEDIUM : SuggestionEffect::LOW,
            basis: sprintf(
                'Expected bookings come from this property\'s own occupancy by day of the week%s and its booking pace (%s, %s nights on the market in the past year). '
                .'How much a price change moves bookings is an assumption (elasticity -1.5), not measured here.',
                $this->model->seasonal ? ' and month' : '',
                Wording::stays(count($this->model->leads)),
                $this->model->observedNights,
            ),
        );

        foreach ($moves as [$i]) {
            $this->priceClaimed[$this->future[$i]->date] = true;
        }

        $this->add(
            $kind,
            $title,
            $reason,
            ['from' => $this->future[$moves[0][0]]->date, 'to' => $this->future[$moves[count($moves) - 1][0]]->date],
            array_map(fn (array $move): array => $this->priceChange($move[0], $move[1]), $moves),
            $effect,
            null,
            $major * $this->urgency($moves[0][0]),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $changes
     * @param  array{from: string, to: string}|null  $dates
     */
    private function add(
        string $kind,
        string $title,
        string $reason,
        ?array $dates,
        array $changes,
        ?SuggestionEffect $effect,
        ?string $missing,
        float $score,
    ): void {
        $shown = array_map(function (array $change): array {
            unset($change['apply']);

            return $change;
        }, $changes);

        $id = 's_'.substr(sha1($this->history->propertyId.'|'.$kind.'|'.json_encode($shown)), 0, 12);

        $this->suggestions[] = new Suggestion(
            id: $id,
            propertyId: $this->history->propertyId,
            propertyName: $this->history->propertyName,
            currency: $this->currency,
            kind: $kind,
            title: $title,
            reason: $reason,
            dates: $dates,
            changes: array_values($changes),
            effect: $effect,
            dataMissing: $missing,
            score: $kind === Suggestion::SETTING ? 0.0 : max(0.0, $score),
        );
    }

    /**
     * A night's price change as stored: shown in major units, applied in
     * minor units over the manual price that is there now (or none).
     *
     * @return array<string, mixed>
     */
    private function priceChange(int $i, int $to): array
    {
        $night = $this->future[$i];

        return [
            'type' => 'nightly_price',
            'date' => $night->date,
            'from' => Wording::major($night->price, $this->currency),
            'to' => Wording::major($to, $this->currency),
            'listing_id' => $this->history->listingId,
            'apply' => [
                'listing_id' => $this->history->listingId,
                'date' => $night->date,
                'from' => $night->price,
                'override' => $night->override,
                'to' => $to,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stayChange(int $i, int $to): array
    {
        $night = $this->future[$i];

        return [
            'type' => 'min_stay',
            'date' => $night->date,
            'from' => $night->minStay,
            'to' => $to,
            'listing_id' => $this->history->listingId,
            'apply' => [
                'listing_id' => $this->history->listingId,
                'date' => $night->date,
                'from' => $night->minStay,
                'override' => $night->minStayOverride,
                'to' => $to,
            ],
        ];
    }

    /**
     * Each night's new price for a move of `$percent`, leaving out nights
     * the floor (or rounding) keeps where they are.
     *
     * @param  list<int>  $indices
     * @return list<array{0: int, 1: int}>
     */
    private function moves(array $indices, int $percent): array
    {
        $moves = [];

        foreach ($indices as $i) {
            $to = $this->target($this->future[$i], $percent);

            if ($to !== null) {
                $moves[] = [$i, $to];
            }
        }

        return $moves;
    }

    /**
     * Where a night's price goes for a step of `$percent`, or null when it
     * would not move that way. The step is measured from the night's usual
     * price ({@see FutureNight::basis()}), so a night an accepted suggestion
     * already moved is not moved again by the same reasoning, and it stays
     * within {@see self::MAX_STEP} of what the night costs now.
     */
    private function target(FutureNight $night, int $percent): ?int
    {
        $to = $this->moved($night->basis(), $percent, $night->price);

        return ($percent < 0 ? $to < $night->price : $to > $night->price) ? $to : null;
    }

    /**
     * A price moved by `$percent`, rounded the way the app rounds prices
     * (half up to the minor unit), at most {@see self::MAX_STEP} away from
     * `$now` (the price now, when the step is measured from another), and
     * never below the floor: a cut stops at the floor, and a night already
     * under it (a manual price set before the floor existed) stays where it
     * is.
     */
    private function moved(int $price, int $percent, ?int $now = null): int
    {
        $now ??= $price;
        $to = Money::of($price, $this->currency)->multiply(1 + $percent / 100)->minorUnits;
        $to = max(
            Money::of($now, $this->currency)->multiply(1 - self::MAX_STEP / 100)->minorUnits,
            min(Money::of($now, $this->currency)->multiply(1 + self::MAX_STEP / 100)->minorUnits, $to),
        );
        $floor = $this->history->floor;

        if ($floor !== null && $to < $floor) {
            return $now < $floor ? $now : $floor;
        }

        return max(0, $to);
    }

    /** Whether the bot may set this night's price now. */
    private function priceable(FutureNight $night): bool
    {
        return $night->isOpen()
            && $night->price > 0
            && ! $night->hasPersonPrice()
            && ! isset($this->priceClaimed[$night->date]);
    }

    /** The chance an open night ahead still sells, with its window's pace. */
    private function chance(int $i): float
    {
        if (isset($this->chances[$i])) {
            return $this->chances[$i];
        }

        $night = $this->future[$i];
        $final = ($this->model->finalOccupancy($night->date) ?? 0.0) * $this->paceFactor($i);

        return $this->chances[$i] = $this->model->saleChance($final, $i);
    }

    private function paceFactor(int $i): float
    {
        $row = $this->pace[intdiv($i, self::WINDOW)] ?? null;

        return $row !== null && $this->model->supportsPrices() ? (float) $row['factor'] : 1.0;
    }

    /** Open nights in a row from `$i`, counting it. */
    private function openRun(int $i): int
    {
        $run = 0;

        while (isset($this->future[$i + $run]) && $this->future[$i + $run]->isOpen()) {
            $run++;
        }

        return $run;
    }

    /** Nights soon first: up to three times the weight for tonight. */
    private function urgency(int $i): float
    {
        return 1 + 2 * exp(-$i / 14);
    }

    /**
     * @param  list<int>  $amounts
     */
    private function sumMajor(array $amounts): float
    {
        return array_sum($amounts) / 10 ** Money::exponent($this->currency);
    }

    /**
     * Indices split where more than `$gap` days pass between two.
     *
     * @param  list<int>  $indices
     * @return list<list<int>>
     */
    private function runs(array $indices, int $gap): array
    {
        $runs = [];
        $current = [];

        foreach ($indices as $i) {
            if ($current !== [] && $i - $current[count($current) - 1] > $gap) {
                $runs[] = $current;
                $current = [];
            }

            $current[] = $i;
        }

        if ($current !== []) {
            $runs[] = $current;
        }

        return $runs;
    }

    private function lowers(Suggestion $suggestion): bool
    {
        foreach ($suggestion->changes as $change) {
            if ($change['type'] === 'nightly_price' && $change['apply']['to'] < $change['apply']['from']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Weekend prices over weekday prices, minus one, for the nights ahead.
     */
    private function weekendPricePremium(): ?float
    {
        $days = $this->history->weekendDays();
        $weekend = [];
        $weekday = [];

        for ($i = 0; $i < $this->horizon; $i++) {
            $night = $this->future[$i];

            if ($night->price <= 0) {
                continue;
            }

            if (in_array((int) CarbonImmutable::parse($night->date)->dayOfWeek, $days, true)) {
                $weekend[] = $night->price;
            } else {
                $weekday[] = $night->price;
            }
        }

        if ($weekend === [] || $weekday === []) {
            return null;
        }

        return (array_sum($weekend) / count($weekend)) / (array_sum($weekday) / count($weekday)) - 1;
    }

    /**
     * Most important first: expected gain weighted by how soon, settings
     * last; at most {@see PricingAlgorithm::MAX_PER_PROPERTY}.
     *
     * @return list<Suggestion>
     */
    private function ordered(): array
    {
        $suggestions = $this->suggestions;

        usort($suggestions, function (Suggestion $a, Suggestion $b): int {
            $settings = ($a->kind === Suggestion::SETTING) <=> ($b->kind === Suggestion::SETTING);

            return $settings !== 0 ? $settings : $b->score <=> $a->score;
        });

        if (count($suggestions) > PricingAlgorithm::MAX_PER_PROPERTY) {
            $this->notes[] = sprintf(
                '%d smaller suggestions were left out; the %d that matter most are listed.',
                count($suggestions) - PricingAlgorithm::MAX_PER_PROPERTY,
                PricingAlgorithm::MAX_PER_PROPERTY,
            );
            $suggestions = array_slice($suggestions, 0, PricingAlgorithm::MAX_PER_PROPERTY);
        }

        return array_values(array_map(
            fn (Suggestion $suggestion, int $index): Suggestion => $suggestion->withPriority($index + 1),
            $suggestions,
            array_keys($suggestions),
        ));
    }

    // -----------------------------------------------------------------
    // What the property looks like
    // -----------------------------------------------------------------

    private function insight(): PropertyInsight
    {
        $since = $this->history->today->subDays(90)->toDateString();
        $sold = 0;
        $sellable = 0;
        $revenue = 0;

        foreach ($this->history->past as $night) {
            if ($night->date < $since || $night->sellable() <= 0) {
                continue;
            }

            $sold += $night->sold;
            $sellable += $night->sellable();
            $revenue += $night->revenue;
        }

        $unit = 10 ** Money::exponent($this->currency);

        $metrics = [
            'occupancy_next_30' => $this->aheadOccupancy(30),
            'occupancy_next_90' => $this->aheadOccupancy(90),
            'occupancy_last_90' => $sellable > 0 ? round($sold / $sellable, 3) : null,
            'adr_last_90' => $sold > 0 ? round($revenue / $sold / $unit, 2) : null,
            'revpar_last_90' => $sellable > 0 ? round($revenue / $sellable / $unit, 2) : null,
            'avg_lead_time_days' => ($lead = $this->model->averageLead()) === null ? null : round($lead, 1),
            'avg_length_of_stay' => ($length = $this->model->averageLength()) === null ? null : round($length, 1),
            'weekend_premium_observed' => $this->model->weekendPremium === null ? null : round($this->model->weekendPremium, 3),
            'gap_nights_next_60' => $this->history->hasListing() ? $this->gapNights(60) : null,
        ];

        return new PropertyInsight(
            $this->history->propertyId,
            $this->history->propertyName,
            $this->currency,
            $metrics,
            $this->dataNotes(),
        );
    }

    private function aheadOccupancy(int $nights): ?float
    {
        $sold = 0;
        $sellable = 0;

        foreach (array_slice($this->future, 0, $nights) as $night) {
            $sold += $night->sold;
            $sellable += $night->sellable();
        }

        return $sellable > 0 ? round($sold / $sellable, 3) : null;
    }

    private function gapNights(int $within): int
    {
        $count = 0;

        foreach ($this->gaps as $gap) {
            if ($gap['orphan'] && $gap['start'] < $within) {
                $count += min($gap['nights'], $within - $gap['start']);
            }
        }

        return $count;
    }

    /**
     * @return list<string>
     */
    private function dataNotes(): array
    {
        $notes = ['Habitat has no market or competitor data, so these figures come only from this property\'s own bookings, calendar and prices.'];
        $model = $this->model;

        if (! $this->history->hasListing()) {
            $notes[] = 'This property has no listing in its own currency, so there are no prices to work on.';
        }

        if ($model->pastStays === 0) {
            $notes[] = 'No past bookings in the last 12 months: occupancy, lead times and stay lengths cannot be estimated yet, and no price changes are suggested.';
        } elseif (! $model->supportsPrices()) {
            $notes[] = sprintf(
                'Only %s with a booking date and %d nights on the market in the last 12 months: too few to estimate demand by date, so no price changes are suggested yet (that needs %d bookings and %d nights).',
                Wording::stays(count($model->leads)),
                $model->observedNights,
                DemandModel::MIN_STAYS_FOR_PRICES,
                DemandModel::MIN_NIGHTS_FOR_PRICES,
            );
        }

        if ($model->pastStays > 0 && ! $model->seasonal) {
            $notes[] = sprintf(
                'Under 6 months of history or fewer than %d bookings: seasonality (month by month) is not estimated.',
                DemandModel::SEASONAL_MIN_STAYS,
            );
        } elseif ($model->seasonal) {
            $notes[] = 'Month by month figures come from the past year only, so each month rests on one season.';
        }

        if ($model->unknownLeadStays > 0) {
            $notes[] = sprintf(
                '%s have no booking date (often imported ones), so they are left out of lead times.',
                Wording::stays($model->unknownLeadStays),
            );
        }

        $manual = count(array_filter(
            array_slice($this->future, 0, $this->horizon),
            fn (FutureNight $night): bool => $night->isOpen() && $night->hasPersonPrice(),
        ));

        if ($manual > 0) {
            $notes[] = sprintf('%s ahead have a manual price a person set; the bot leaves those alone.', Wording::nights($manual));
        }

        return array_values(array_merge($notes, $this->history->notes));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function nightsTable(): array
    {
        $nights = [];

        foreach ($this->future as $night) {
            $nights[$night->date] = [
                'price' => $night->price,
                'open' => $night->isOpen(),
                'booked' => $night->sold > 0,
                'min_stay' => $night->minStay,
                'manual' => $night->hasPersonPrice(),
            ];
        }

        return $nights;
    }

    /**
     * @return array<string, mixed>
     */
    private function facts(): array
    {
        $model = $this->model;
        $months = [];

        if ($model->seasonal) {
            foreach ($model->monthOccupancy as $month => $occupancy) {
                $months[$month] = round($occupancy, 3);
            }
            ksort($months);
        }

        $late = $this->lastMinute !== null ? $model->shareBookedWithin($this->lastMinute) : null;

        return [
            'data_level' => $model->dataLevel(),
            'supports_prices' => $model->supportsPrices(),
            'past_stays' => $model->pastStays,
            'stays_with_lead' => count($model->leads),
            'observed_nights' => $model->observedNights,
            'occupancy_past_year' => $model->occupancy === null ? null : round($model->occupancy, 3),
            'lead' => [
                'p25' => $model->leadPercentile(0.25),
                'median' => $model->leadPercentile(0.5),
                'p75' => $model->leadPercentile(0.75),
                'p90' => $model->leadPercentile(0.9),
            ],
            'last_minute' => ['window_days' => $this->lastMinute, 'share' => $late === null ? null : round($late, 3)],
            'stay_lengths' => [
                'default_min_stay' => $this->history->defaultMinStay,
                'share_at_min' => $model->pastStays > 0 ? round($model->staysOf($this->history->defaultMinStay) / $model->pastStays, 3) : null,
            ],
            'weekend' => [
                'days' => $this->history->weekendDays(),
                'occupancy' => $model->weekendOccupancy === null ? null : round($model->weekendOccupancy, 3),
                'weekday_occupancy' => $model->weekdayOccupancy === null ? null : round($model->weekdayOccupancy, 3),
                'price_premium_now' => ($premium = $this->weekendPricePremium()) === null ? null : round($premium, 3),
            ],
            'months' => $months,
            'settings' => [
                'mode' => $this->history->mode,
                'floor' => $this->history->floor === null ? null : Wording::major($this->history->floor, $this->currency),
                'strategies_on' => array_values(array_keys(array_filter(
                    $this->history->strategies,
                    fn (array $strategy): bool => (bool) ($strategy['enabled'] ?? false),
                ))),
                'pricing_rules_doing_part_of_the_job' => array_map(
                    fn (array $rule): string => sprintf('%s (%s)', $rule['name'], str_replace('_', ' ', $rule['kind'])),
                    $this->history->rules,
                ),
            ],
            'horizon_days' => $this->horizon,
        ];
    }
}
