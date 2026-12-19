<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant;

use App\Domain\Pricing\Assistant\Data\PropertyAnalysis;
use App\Domain\Pricing\Assistant\Data\Suggestion;
use Carbon\CarbonImmutable;

/**
 * The pricing bot's answers written straight from the figures, for when no
 * language model is connected (or it fails). It answers what was asked:
 * how a property is doing, occupancy, pace, gaps, prices on dates, minimum
 * stays, weekends, last-minute, lead times, seasons, the floor, settings,
 * the method, and what to do and what is needed.
 */
final class ReplyWriter
{
    /** Topics in the order their answers are written. */
    private const TOPICS = [
        'help' => '/^\s*(hi|hello|hey|help|good (morning|afternoon|evening))\b|what can you do|who are you|how do i use/',
        'suggest' => '/suggest|recommend|what should|what (can|do) (i|we) do|what to do|advice|advise|optimi[sz]|maximi[sz]|improve|more (revenue|money|bookings|income)|increase|boost|next step|to-?do|actions?\b|fix\b|how (can|do|could) (i|we) (earn|make|fill|get|sell)/',
        'needed' => '/need(ed|s)?\b|missing|what would help|what else/',
        'dates' => '/\bprices? (on|for)\b|\bhow much\b|\bcost\b|\brate (on|for)\b/',
        'overview' => '/how (is|are|was|\'s)\b|doing|perform|overview|summary|status|report|update|going|look(s|ing)? like/',
        'occupancy' => '/occupan|booked|full\b|empty|vacan|fill rate/',
        'pace' => '/\bpace|pacing|on track|ahead|behind|pick ?up|booking speed/',
        'gaps' => '/\bgaps?\b|orphan|between (two )?bookings|holes?\b/',
        'price' => '/\bprices?\b|\brates?\b|charg|\badr\b|nightly|pricing/',
        'min_stay' => '/min(imum)?[ -]?stay|minimum nights?|min nights|length of stay|stay length|how long/',
        'weekend' => '/weekend|friday|saturday/',
        'last_minute' => '/last[- ]minute|late booking|short notice/',
        'lead' => '/lead time|how far (ahead|in advance)|in advance|booking window/',
        'season' => '/season|month|summer|winter|spring|autumn|\bfall\b|holiday/',
        'floor' => '/\bfloor\b|minimum (nightly )?price|lowest price|min price/',
        'settings' => '/strateg|automatic|setting|turn on|enable/',
        'method' => '/how do you (work|decide|calculate|know)|method|algorithm|\bwhy\b|based on|\bdata\b|market|competitor|compet/',
        'undo' => '/\bundo\b|revert|roll ?back|history|accepted|batch/',
        'revenue' => '/revenue|earn|income|money|revpar|sales/',
    ];

    /** The season topic without "month", which also names dates ("this month"). */
    private const SEASON_WORDS = '/season|summer|winter|spring|autumn|\bfall\b|holiday/';

    /**
     * @param  list<PropertyAnalysis>  $analyses
     * @param  list<Suggestion>|null  $suggestions  Attached to the reply, when asked what to do.
     * @param  array{from: string, to: string}|null  $dates
     */
    public function write(string $question, array $analyses, ?array $suggestions, ?array $dates): string
    {
        if ($analyses === []) {
            return 'There are no properties I can look at for you. Pricing needs a property with a listing.';
        }

        $topics = self::topics($question);

        if ($dates !== null && preg_match(self::SEASON_WORDS, strtolower($question)) !== 1) {
            // "This month" names the dates; it is not a question about seasons.
            $topics = array_values(array_diff($topics, ['season']));
        }

        if ($dates !== null && $suggestions !== null) {
            // "What should I change this month?" asks what to do about those
            // nights, not for each night's price: the suggestions for them
            // are the answer, first.
            $topics = array_values(array_unique(array_merge(['suggest'], array_diff($topics, ['suggest', 'dates', 'price', 'weekend', 'overview', 'occupancy']))));
        } elseif ($dates !== null) {
            // The nights asked about answer the price, occupancy and weekend
            // of those dates themselves.
            $topics = array_values(array_unique(array_merge(['dates'], array_diff($topics, ['dates', 'price', 'weekend', 'overview', 'occupancy']))));
        } else {
            $topics = array_values(array_diff($topics, ['dates']));
        }

        if ($suggestions !== null && ! in_array('suggest', $topics, true)) {
            array_unshift($topics, 'suggest');
        }

        if ($topics === []) {
            $topics = ['overview'];
        }

        $sections = [];

        foreach (array_slice($topics, 0, 3) as $topic) {
            $sections[] = match ($topic) {
                'help' => $this->help($analyses),
                'suggest' => $this->suggestions($analyses, $suggestions ?? [], $dates),
                'needed' => $this->needed($analyses, $suggestions ?? []),
                'dates' => $this->each($analyses, fn (PropertyAnalysis $analysis): string => $this->dates($analysis, (array) $dates)),
                'overview', 'occupancy', 'revenue' => $this->overview($analyses),
                'pace' => $this->each($analyses, fn (PropertyAnalysis $analysis): string => $this->pace($analysis)),
                'gaps' => $this->each($analyses, fn (PropertyAnalysis $analysis): string => $this->gaps($analysis)),
                'price' => $this->each($analyses, fn (PropertyAnalysis $analysis): string => $this->prices($analysis)),
                'min_stay' => $this->each($analyses, fn (PropertyAnalysis $analysis): string => $this->minimumStay($analysis)),
                'weekend' => $this->each($analyses, fn (PropertyAnalysis $analysis): string => $this->weekend($analysis)),
                'last_minute' => $this->each($analyses, fn (PropertyAnalysis $analysis): string => $this->lastMinute($analysis)),
                'lead' => $this->each($analyses, fn (PropertyAnalysis $analysis): string => $this->lead($analysis)),
                'season' => $this->each($analyses, fn (PropertyAnalysis $analysis): string => $this->season($analysis)),
                'floor' => $this->each($analyses, fn (PropertyAnalysis $analysis): string => $this->floor($analysis)),
                'settings' => $this->each($analyses, fn (PropertyAnalysis $analysis): string => $this->settings($analysis)),
                'method' => $this->method(),
                'undo' => $this->undo(),
                default => '',
            };
        }

        $reply = trim(implode("\n\n", array_filter($sections)));

        if ($suggestions === null && ! in_array('help', $topics, true)) {
            $reply .= "\n\nAsk me what to do and I will list suggestions you can tick and accept.";
        }

        return $reply;
    }

    /**
     * What a question is about, in the order answers are written.
     *
     * @return list<string>
     */
    public static function topics(string $question): array
    {
        $text = strtolower($question);
        $topics = [];

        foreach (self::TOPICS as $topic => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $topics[] = $topic;
            }
        }

        return $topics;
    }

    /** Whether a question asks for suggestions or what to do. */
    public static function wantsSuggestions(string $question): bool
    {
        $topics = self::topics($question);

        return in_array('suggest', $topics, true) || in_array('needed', $topics, true);
    }

    // -----------------------------------------------------------------
    // Answers
    // -----------------------------------------------------------------

    /**
     * @param  list<PropertyAnalysis>  $analyses
     */
    private function help(array $analyses): string
    {
        $name = count($analyses) === 1 ? $analyses[0]->history->propertyName : 'your properties';

        return "I am the Pricing bot. I read {$name} from Habitat's own bookings, calendar and prices (there is no market or competitor data in Habitat) and suggest changes that should earn more from revenue and occupancy together.\n"
            ."You can ask me, for example:\n"
            ."- How is it doing?\n"
            ."- What should I do? (you get suggestions to tick and accept)\n"
            ."- What are the prices next weekend?\n"
            ."- Are there gaps I should fill?\n"
            .'- What is needed to price better?';
    }

    /**
     * @param  list<PropertyAnalysis>  $analyses
     * @param  list<Suggestion>  $suggestions
     * @param  array{from: string, to: string}|null  $dates  The nights asked about, if any.
     */
    private function suggestions(array $analyses, array $suggestions, ?array $dates = null): string
    {
        $parts = array_filter([
            count($analyses) === 1 ? $analyses[0]->history->propertyName : null,
            $dates !== null ? Wording::span($dates['from'], $dates['to']) : null,
        ]);
        $scope = $parts === [] ? '' : ' for '.implode(', ', $parts);

        if ($suggestions === []) {
            $lines = ["I have nothing to suggest{$scope} right now."];

            foreach ($analyses as $analysis) {
                $why = $this->quietReason($analysis);
                $lines[] = '- '.(count($analyses) > 1 ? $analysis->history->propertyName.': ' : '').$why;
            }

            return implode("\n", array_slice($lines, 0, 8));
        }

        $lines = [sprintf('Here is what I suggest%s, most important first:', $scope)];
        $named = count($analyses) > 1;

        foreach (array_slice($suggestions, 0, 6) as $suggestion) {
            $lines[] = sprintf(
                '- %s%s: %s',
                $named ? $suggestion->propertyName.', ' : '',
                $suggestion->title,
                $this->effect($suggestion),
            );
        }

        if (count($suggestions) > 6) {
            $lines[] = sprintf('- and %d more in the list below.', count($suggestions) - 6);
        }

        $gain = 0.0;
        $currencies = [];

        foreach ($suggestions as $suggestion) {
            if ($suggestion->effect?->revenueChange !== null) {
                $gain += $suggestion->effect->revenueChange;
                $currencies[$suggestion->currency] = true;
            }
        }

        if ($gain > 0 && count($currencies) === 1) {
            $lines[] = sprintf(
                'Together the estimated ones add about %s %s over their dates. The estimates assume how guests react to price; they are not measured here.',
                number_format($gain, 2, '.', ''),
                array_key_first($currencies),
            );
        }

        $lines[] = 'Tick the ones you want and press Accept. Only those are applied, and you can undo a batch afterwards.';

        return implode("\n", $lines);
    }

    /**
     * @param  list<PropertyAnalysis>  $analyses
     * @param  list<Suggestion>  $suggestions
     */
    private function needed(array $analyses, array $suggestions): string
    {
        $lines = ['What would help:'];

        foreach ($analyses as $analysis) {
            $name = count($analyses) > 1 ? $analysis->history->propertyName.': ' : '';
            $facts = $analysis->facts;

            if ($analysis->history->floor === null) {
                $floor = array_filter($suggestions, fn (Suggestion $suggestion): bool => $suggestion->propertyId === $analysis->history->propertyId
                    && $suggestion->kind === Suggestion::SETTING && str_contains($suggestion->title, 'minimum nightly price'));
                $lines[] = '- '.$name.'A minimum nightly price: none is set'.($floor === [] ? '.' : ', and one is in the suggestions.');
            }

            if (! ($facts['supports_prices'] ?? false)) {
                $lines[] = sprintf('- %sMore booking history with booking dates: there are %d so far, and price changes need %d.', $name, (int) $facts['stays_with_lead'], DemandModel::MIN_STAYS_FOR_PRICES);
            }

            if (($analysis->insight->metrics['gap_nights_next_60'] ?? 0) > 0) {
                $lines[] = sprintf('- %sOpening %s in gaps too short to book (see the gap suggestions).', $name, Wording::nights((int) $analysis->insight->metrics['gap_nights_next_60']));
            }

            foreach ($analysis->insight->dataNotes as $note) {
                if (str_contains($note, 'no booking date')) {
                    $lines[] = '- '.$name.'Booking dates on imported bookings: '.lcfirst($note);
                }
            }

            if (! $analysis->history->hasListing()) {
                $lines[] = '- '.$name.'A listing in the property\'s currency, so it has prices to work on.';
            }
        }

        $lines[] = '- Market and competitor data are not in Habitat, so I work only from your own bookings and prices.';

        return implode("\n", array_slice($lines, 0, 12));
    }

    /**
     * @param  list<PropertyAnalysis>  $analyses
     */
    private function overview(array $analyses): string
    {
        if (count($analyses) > 1) {
            $lines = ['How your properties are doing:'];

            foreach (array_slice($analyses, 0, 12) as $analysis) {
                $metrics = $analysis->insight->metrics;
                $pace = $this->paceWords($analysis);
                $lines[] = sprintf(
                    '- %s: next 30 nights %s booked%s; last 90 nights %s%s.',
                    $analysis->history->propertyName,
                    Wording::percent($metrics['occupancy_next_30']),
                    $pace === null ? '' : ' ('.$pace.')',
                    Wording::percent($metrics['occupancy_last_90']),
                    ($metrics['gap_nights_next_60'] ?? 0) > 0 ? sprintf('; %s in gaps too short to book', Wording::nights((int) $metrics['gap_nights_next_60'])) : '',
                );
            }

            if (count($analyses) > 12) {
                $lines[] = sprintf('- and %d more.', count($analyses) - 12);
            }

            return implode("\n", $lines);
        }

        $analysis = $analyses[0];
        $metrics = $analysis->insight->metrics;
        $currency = $analysis->history->currency;
        $lines = [$analysis->history->propertyName.':'];
        $pace = $this->paceWords($analysis);

        $lines[] = sprintf('- Next 30 nights: %s booked%s.', Wording::percent($metrics['occupancy_next_30']), $pace === null ? '' : ' ('.$pace.')');
        $lines[] = sprintf('- Next 90 nights: %s booked.', Wording::percent($metrics['occupancy_next_90']));

        if ($metrics['occupancy_last_90'] !== null) {
            $lines[] = sprintf(
                '- Last 90 nights: %s booked%s.',
                Wording::percent($metrics['occupancy_last_90']),
                $metrics['adr_last_90'] === null ? '' : sprintf(
                    ', at %s a night on average (%s per night available)',
                    $this->amount((float) $metrics['adr_last_90'], $currency),
                    $this->amount((float) $metrics['revpar_last_90'], $currency),
                ),
            );
        } else {
            $lines[] = '- No nights on the market in the last 90 days to measure.';
        }

        $premium = $metrics['weekend_premium_observed'];

        if ($premium !== null && abs($premium) >= 0.1) {
            $lines[] = sprintf('- %s book %s %s than other nights.', Wording::weekend($analysis->history->weekendDays()), Wording::percent(abs($premium)), $premium > 0 ? 'more' : 'less');
        }

        if (($metrics['gap_nights_next_60'] ?? 0) > 0) {
            $lines[] = sprintf(
                '- %s in the next 60 days %s in gaps too short to book.',
                Wording::nights((int) $metrics['gap_nights_next_60']),
                (int) $metrics['gap_nights_next_60'] === 1 ? 'sits' : 'sit',
            );
        }

        if ($metrics['avg_lead_time_days'] !== null) {
            $lines[] = sprintf(
                '- Bookings come %s days ahead on average; stays average %s.',
                $this->number((float) $metrics['avg_lead_time_days']),
                $this->nightsAverage((float) ($metrics['avg_length_of_stay'] ?? 0)),
            );
        }

        foreach ($analysis->insight->dataNotes as $note) {
            if (str_starts_with($note, 'Only ') || str_starts_with($note, 'No past bookings')) {
                $lines[] = '- '.$note;
            }
        }

        return implode("\n", $lines);
    }

    private function pace(PropertyAnalysis $analysis): string
    {
        if ($analysis->pace === [] || ! ($analysis->facts['supports_prices'] ?? false)) {
            return 'There is no booking pace to compare yet: it needs at least '.DemandModel::MIN_STAYS_FOR_PRICES.' past bookings with booking dates.';
        }

        $lines = ['Booking pace, booked now against what is usually booked by this point:'];

        foreach ($analysis->pace as $row) {
            $lines[] = sprintf(
                '- %s: %s booked, usually about %s (%s).',
                Wording::span($row['from'], $row['to']),
                Wording::percent((float) $row['booked']),
                Wording::percent((float) $row['usual']),
                match ($row['status']) {
                    'ahead' => 'ahead',
                    'behind' => 'behind',
                    default => 'on pace',
                },
            );
        }

        return implode("\n", $lines);
    }

    private function gaps(PropertyAnalysis $analysis): string
    {
        $gaps = array_filter($analysis->gaps, fn (array $gap): bool => $gap['orphan'] && $gap['start'] < ($analysis->facts['horizon_days'] ?? 90));

        if ($gaps === []) {
            return sprintf('No gaps shorter than the minimum stay in the next %d days.', (int) ($analysis->facts['horizon_days'] ?? 90));
        }

        $lines = ['Gaps nobody can book as things are:'];

        foreach (array_slice($gaps, 0, 8) as $gap) {
            $lines[] = sprintf(
                '- %s: %s between bookings, but the minimum stay is %d.',
                Wording::span($gap['from'], $gap['to']),
                Wording::nights((int) $gap['nights']),
                (int) $gap['min_stay'],
            );
        }

        $lines[] = 'The gap suggestions lower the minimum stay on these nights so a short stay can fill them.';

        return implode("\n", $lines);
    }

    private function prices(PropertyAnalysis $analysis): string
    {
        $currency = $analysis->history->currency;
        $open = [];
        $weekend = [];
        $weekday = [];
        $manual = 0;
        $days = $analysis->history->weekendDays();

        foreach (array_slice($analysis->nights, 0, 30, true) as $date => $night) {
            if (! $night['open'] || $night['price'] <= 0) {
                continue;
            }

            $open[] = $night['price'];
            $manual += $night['manual'] ? 1 : 0;

            if (in_array((int) CarbonImmutable::parse($date)->dayOfWeek, $days, true)) {
                $weekend[] = $night['price'];
            } else {
                $weekday[] = $night['price'];
            }
        }

        if ($open === []) {
            return 'Every night in the next 30 days is booked or closed, so there is no open price to show.';
        }

        $lines = [sprintf(
            '- Open nights in the next 30 days cost %s to %s, %s on average.',
            Wording::money(min($open), $currency),
            Wording::money(max($open), $currency),
            Wording::money((int) round(array_sum($open) / count($open)), $currency),
        )];

        if ($weekend !== [] && $weekday !== []) {
            $difference = (array_sum($weekend) / count($weekend)) / (array_sum($weekday) / count($weekday)) - 1;
            $lines[] = abs($difference) < 0.01
                ? '- Weekend and weekday nights cost the same.'
                : sprintf('- Weekend nights cost %s %s than weekdays.', Wording::percent(abs($difference)), $difference > 0 ? 'more' : 'less');
        }

        if ($analysis->insight->metrics['adr_last_90'] !== null) {
            $lines[] = sprintf('- Guests paid %s a night on average over the last 90 days.', $this->amount((float) $analysis->insight->metrics['adr_last_90'], $currency));
        }

        if ($manual > 0) {
            $lines[] = sprintf('- %s have a manual price a person set; I leave those alone.', Wording::nights($manual));
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array{from: string, to: string}  $dates
     */
    private function dates(PropertyAnalysis $analysis, array $dates): string
    {
        $currency = $analysis->history->currency;
        $lines = [sprintf('%s:', Wording::span($dates['from'], $dates['to']))];
        $shown = 0;
        $last = array_key_last($analysis->nights);

        for ($day = CarbonImmutable::parse($dates['from']); $day->toDateString() <= $dates['to']; $day = $day->addDay()) {
            $date = $day->toDateString();
            $night = $analysis->nights[$date] ?? null;

            if ($night === null) {
                if ($date < $analysis->history->today->toDateString()) {
                    $lines[] = sprintf('- %s is over.', Wording::day($date));

                    continue;
                }

                $lines[] = $last === null ? '- No prices to show.' : sprintf('- I can see prices up to %s.', Wording::day((string) $last));

                break;
            }

            if ($shown === 14) {
                $lines[] = '- and more nights after these.';

                break;
            }

            $state = match (true) {
                $night['booked'] => 'booked',
                ! $night['open'] => 'closed',
                default => 'open, minimum stay '.Wording::nights((int) $night['min_stay']),
            };

            $lines[] = sprintf(
                '- %s: %s, %s%s.',
                Wording::day($date),
                Wording::money((int) $night['price'], $currency),
                $state,
                $night['manual'] ? ', a manual price' : '',
            );
            $shown++;
        }

        $titles = [];

        foreach ($analysis->suggestions as $suggestion) {
            if ($suggestion->dates !== null && $suggestion->dates['from'] <= $dates['to'] && $suggestion->dates['to'] >= $dates['from']) {
                $titles[] = $suggestion->title;
            }
        }

        $lines = array_slice($lines, 0, 19);

        if ($titles !== []) {
            $lines[] = 'Suggested for these dates: '.implode('; ', array_slice($titles, 0, 4)).'.';
        }

        return implode("\n", $lines);
    }

    private function minimumStay(PropertyAnalysis $analysis): string
    {
        $stays = $analysis->facts['stay_lengths'];
        $lines = [sprintf('- The usual minimum stay is %s.', Wording::nights((int) $stays['default_min_stay']))];

        if ($stays['share_at_min'] !== null) {
            $lines[] = sprintf(
                '- %s of past stays were exactly that; stays average %s.',
                Wording::percent((float) $stays['share_at_min']),
                $this->nightsAverage((float) ($analysis->insight->metrics['avg_length_of_stay'] ?? 0)),
            );
        }

        foreach ($analysis->suggestions as $suggestion) {
            if (in_array($suggestion->kind, [Suggestion::MIN_STAY, Suggestion::GAP_NIGHT], true)) {
                $lines[] = '- Suggested: '.$suggestion->title.'.';
            }
        }

        return implode("\n", $lines);
    }

    private function weekend(PropertyAnalysis $analysis): string
    {
        $weekend = $analysis->facts['weekend'];

        if ($weekend['occupancy'] === null || $weekend['weekday_occupancy'] === null) {
            return 'There are too few past nights to compare weekends with weekdays yet.';
        }

        $premium = $analysis->insight->metrics['weekend_premium_observed'];
        $lines = [sprintf(
            '- Over the past year, %s were %s booked and other nights %s%s.',
            Wording::weekend($weekend['days']),
            Wording::percent((float) $weekend['occupancy']),
            Wording::percent((float) $weekend['weekday_occupancy']),
            $premium === null ? '' : sprintf(' (%s %s)', Wording::percent(abs($premium)), $premium >= 0 ? 'more' : 'less'),
        )];

        if ($weekend['price_premium_now'] !== null) {
            $lines[] = sprintf(
                '- Weekend prices are %s %s weekday prices now.',
                Wording::percent(abs((float) $weekend['price_premium_now'])),
                $weekend['price_premium_now'] >= 0 ? 'above' : 'below',
            );
        }

        $suggested = array_filter($analysis->suggestions, fn (Suggestion $suggestion): bool => $suggestion->kind === Suggestion::WEEKEND_ADJUSTMENT);
        $lines[] = $suggested === []
            ? '- I have no weekend change to suggest: the difference is already priced in, or a change is not expected to earn more.'
            : '- Suggested: '.array_values($suggested)[0]->title.'.';

        return implode("\n", $lines);
    }

    private function lastMinute(PropertyAnalysis $analysis): string
    {
        $late = $analysis->facts['last_minute'];

        if ($late['window_days'] === null) {
            return 'There are no booking dates to see how late guests book here.';
        }

        $window = (int) $late['window_days'];
        $open = 0;

        foreach (array_slice($analysis->nights, 0, $window, true) as $night) {
            $open += $night['open'] ? 1 : 0;
        }

        $lines = [
            sprintf('- %s of bookings here are made %d days or less before arrival.', Wording::percent((float) $late['share']), $window),
            sprintf('- %s in the next %d days are still open.', Wording::nights($open), $window),
        ];

        $suggested = array_filter($analysis->suggestions, fn (Suggestion $suggestion): bool => $suggestion->kind === Suggestion::LAST_MINUTE_DISCOUNT);

        foreach ($suggested as $suggestion) {
            $lines[] = '- Suggested: '.$suggestion->title.'.';
        }

        if ($suggested === []) {
            foreach ($analysis->notes as $note) {
                if (str_contains($note, 'last-minute') || str_contains($note, 'last-minute decay')) {
                    $lines[] = '- '.$note;
                }
            }
        }

        return implode("\n", $lines);
    }

    private function lead(PropertyAnalysis $analysis): string
    {
        $lead = $analysis->facts['lead'];

        if ($lead['median'] === null) {
            return 'No booking dates yet, so there are no lead times to show.';
        }

        return sprintf(
            "- Half of bookings are made %d days or more before arrival.\n- A quarter come %d days or less ahead; one in ten more than %d days ahead.",
            (int) $lead['median'],
            (int) $lead['p25'],
            (int) $lead['p90'],
        );
    }

    private function season(PropertyAnalysis $analysis): string
    {
        $months = $analysis->facts['months'];

        if ($months === []) {
            return 'There is not enough history for a month by month view yet (it needs six months and eight bookings).';
        }

        arsort($months);
        $names = fn (array $slice): string => implode(', ', array_map(
            fn (int $month, float $occupancy): string => CarbonImmutable::create(2000, $month, 1)->format('M').' ('.Wording::percent($occupancy).')',
            array_keys($slice),
            array_values($slice),
        ));

        $busy = array_slice($months, 0, 2, true);
        $quiet = array_slice(array_reverse($months, true), 0, 2, true);

        return sprintf(
            "- Busiest months in the past year: %s.\n- Quietest: %s.\n- Each month rests on one season of history, so treat these as rough.",
            $names($busy),
            $names($quiet),
        );
    }

    private function floor(PropertyAnalysis $analysis): string
    {
        $floor = $analysis->facts['settings']['floor'];
        $lines = [$floor === null
            ? '- There is no minimum nightly price: discounts can go as low as they are set.'
            : '- The minimum nightly price is '.$this->amount((float) $floor, $analysis->history->currency).'; no price goes below it.'];

        foreach ($analysis->suggestions as $suggestion) {
            if ($suggestion->kind === Suggestion::SETTING && str_contains($suggestion->title, 'minimum nightly price')) {
                $lines[] = '- Suggested: '.$suggestion->title.'.';
            }
        }

        return implode("\n", $lines);
    }

    private function settings(PropertyAnalysis $analysis): string
    {
        $settings = $analysis->facts['settings'];
        $mode = match ($settings['mode']) {
            'automatic' => 'Automatic (it changes prices itself)',
            'suggest' => 'Suggest only (it shows prices without changing them)',
            default => 'Off',
        };
        $lines = ['- Automatic pricing: '.$mode.'.'];

        if ($settings['mode'] !== 'off') {
            $lines[] = '- Strategies on: '.($settings['strategies_on'] === [] ? 'none' : implode(', ', array_map(fn (string $key): string => str_replace('_', ' ', $key), $settings['strategies_on']))).'.';
        }

        foreach ($analysis->suggestions as $suggestion) {
            if ($suggestion->kind === Suggestion::SETTING) {
                $lines[] = '- Suggested: '.$suggestion->title.'.';
            }
        }

        return implode("\n", $lines);
    }

    private function method(): string
    {
        return "How I work, the same way for every property:\n"
            ."- I read the property's own past year: how full each day of the week and month was, how far ahead guests booked, and how long they stayed.\n"
            ."- I compare how booked the coming weeks are with how booked they usually are by now (the booking pace).\n"
            ."- From that I suggest price changes of 5% to 20%, last-minute and gap discounts, minimum stays and settings, never below your minimum nightly price and never on prices a person set by hand.\n"
            ."- Effects use an assumed guest reaction to price, which I say each time; with little history I suggest no price changes at all.\n"
            .'- Habitat has no market or competitor data, so nothing here is based on it.';
    }

    private function undo(): string
    {
        return "Every Accept is kept in the history under the suggestions, with who accepted it.\n"
            ."- Undo puts back the prices, minimum stays and settings exactly as they were before, including nights that had no manual price.\n"
            ."- It waits if a later accepted batch changed the same nights (undo that one first).\n"
            .'- If someone changed those nights by hand since, it asks first, and you can undo anyway.';
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * One answer per property, under its name when there are several.
     *
     * @param  list<PropertyAnalysis>  $analyses
     * @param  callable(PropertyAnalysis): string  $answer
     */
    private function each(array $analyses, callable $answer): string
    {
        if (count($analyses) === 1) {
            return $answer($analyses[0]);
        }

        $parts = [];

        foreach (array_slice($analyses, 0, 6) as $analysis) {
            $parts[] = $analysis->history->propertyName.":\n".$answer($analysis);
        }

        if (count($analyses) > 6) {
            $parts[] = sprintf('And %d more properties: ask about one of them by name.', count($analyses) - 6);
        }

        return implode("\n\n", $parts);
    }

    private function paceWords(PropertyAnalysis $analysis): ?string
    {
        $row = $analysis->pace[0] ?? null;

        if ($row === null || ! ($analysis->facts['supports_prices'] ?? false)) {
            return null;
        }

        return match ($row['status']) {
            'ahead' => 'ahead of the usual '.Wording::percent((float) $row['usual']).' by now',
            'behind' => 'behind the usual '.Wording::percent((float) $row['usual']).' by now',
            default => 'about the usual pace',
        };
    }

    private function quietReason(PropertyAnalysis $analysis): string
    {
        if (! $analysis->history->hasListing()) {
            return 'It has no listing with prices to work on.';
        }

        if (! ($analysis->facts['supports_prices'] ?? false)) {
            return sprintf(
                'Too little booking history to move prices yet: %s with booking dates, and price changes need %d.',
                Wording::stays((int) $analysis->facts['stays_with_lead']),
                DemandModel::MIN_STAYS_FOR_PRICES,
            );
        }

        $pace = $this->paceWords($analysis);

        return sprintf('The next 30 nights are %s booked%s, with no gaps too short to book.', Wording::percent($analysis->insight->metrics['occupancy_next_30']), $pace === null ? '' : ', '.$pace);
    }

    private function effect(Suggestion $suggestion): string
    {
        if ($suggestion->kind === Suggestion::SETTING) {
            return 'a setting';
        }

        $effect = $suggestion->effect;

        if ($effect?->revenueChange !== null) {
            return sprintf(
                'about %s%s %s expected (%s confidence)',
                $effect->revenueChange >= 0 ? '+' : '',
                number_format($effect->revenueChange, 2, '.', ''),
                $suggestion->currency,
                $effect->confidence,
            );
        }

        return 'no estimate';
    }

    private function amount(float $amount, string $currency): string
    {
        return number_format($amount, 2, '.', '').' '.$currency;
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }

    private function nightsAverage(float $value): string
    {
        $number = $this->number($value);

        return $number.($number === '1' ? ' night' : ' nights');
    }
}
