<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant;

use App\Domain\Pricing\Assistant\Data\PropertyAnalysis;
use App\Domain\Pricing\Assistant\Data\PropertyHistory;
use App\Domain\Pricing\Assistant\Data\Suggestion;

/**
 * The pricing bot's method. The same steps for every property; what comes
 * out differs only because each property's own data differs. It reads
 * nothing but Habitat's records for the property (see
 * {@see HistoryReader}), never market or competitor data, which Habitat
 * does not have, and it writes nothing: it only suggests.
 *
 * 1. Demand, from the past year ({@see DemandModel}): occupancy overall, by
 *    day of the week and (with six months and eight bookings or more) by
 *    month, each pulled toward the overall rate when seen only a few times;
 *    lead times and the on-books curve (the share of a night's eventual
 *    bookings already made when it is L days away); stay lengths.
 * 2. Pace: for the next three 30-night windows, booked now against what is
 *    usually booked by this point for the same mix of days. Ahead means at
 *    least 15 points and 30% above usual; behind, 15 points and 30% below.
 * 3. For each open night, the chance it still sells: its expected final
 *    occupancy, corrected by its window's pace, less what should already be
 *    booked, over what is still open.
 * 4. Suggestions, each night claimed by at most one, in this order:
 *    - gap nights: an open run shut in by bookings and shorter than the
 *      minimum stay can never sell; lower the minimum stay on it to its
 *      length, and for one or two nights within 45 days take 15% or 10% off;
 *    - last-minute: when at least 10% of bookings (and two or more) are
 *      made within the last-minute window (the quarter of bookings made
 *      latest, 3 to 14 days), empty nights inside it get 10% off, 15% for
 *      the last three nights;
 *    - pace: windows ahead raise the open nights likely to sell anyway;
 *      windows behind lower, as arrival comes close, the nights unlikely to;
 *      the step is 5% per 10 points of difference;
 *    - weekends: when the weekend books 15% or more above weekdays and
 *      prices carry less than half that premium, raise weekend nights
 *      beyond the last-minute window by the difference (or lower them when
 *      weekends book clearly less and cost more);
 *    - far-out nights, beyond the time nine in ten bookings are made: 10%
 *      more only when they are already booking early, otherwise left alone;
 *    - minimum stays: shorter for the next two weeks when most stays are
 *      at the minimum and guests book late; two nights for weekend
 *      arrivals when the minimum is one and most weekend stays are longer;
 *    - settings that exist on the Pricing page: a minimum nightly price when
 *      discounts are suggested and there is none, and the matching
 *      automatic strategies while automatic pricing is in use.
 *    Steps are 5% to 20%, rounded the way the app rounds prices (half up to
 *    the minor unit), never below the floor; nights with a manual price a
 *    person set are left alone. A night whose price an accepted suggestion
 *    set is measured from its usual price (the rules without that manual
 *    price), so running the bot again never piles one discount or rise on
 *    another, and no night moves more than 20% from its price now. With
 *    fewer than 5 bookings with a booking date or 60 nights on the market
 *    there are no price changes at all.
 * 5. Effects: the change in the chance each night sells under an assumed
 *    elasticity of -1.5 (Habitat cannot see how unbooked nights responded
 *    to price, so this is stated as an assumption every time), and revenue
 *    as price times the expected nights sold, before and after. A price
 *    suggestion is kept only when it is expected to earn more. Confidence
 *    is low, or medium with 40 bookings and 270 nights or more; a figure
 *    the data cannot support is left out and the gap is said in words.
 * 6. Order: expected revenue gain times urgency (up to three times for
 *    tonight, fading over two weeks), settings last, 25 per property.
 */
final class PricingAlgorithm
{
    public const MAX_PER_PROPERTY = 25;

    public const MAX_PER_RUN = 100;

    public const DEFAULT_HORIZON = 90;

    public const MAX_HORIZON = 365;

    public function analyse(PropertyHistory $history, int $horizon = self::DEFAULT_HORIZON): PropertyAnalysis
    {
        return (new PropertyAnalyser($history, $horizon))->analyse();
    }

    /**
     * Several properties' suggestions as one list, the most important first,
     * and their notes.
     *
     * With dates, only the suggestions that touch those nights, and the
     * settings, are kept: "what should I change this month?" is answered
     * for this month.
     *
     * @param  list<PropertyAnalysis>  $analyses
     * @param  array{from: string, to: string}|null  $dates
     * @return array{suggestions: list<Suggestion>, notes: list<string>}
     */
    public function combine(array $analyses, ?array $dates = null): array
    {
        $suggestions = [];
        $notes = [];
        $named = count($analyses) > 1;

        foreach ($analyses as $analysis) {
            foreach ($analysis->suggestions as $suggestion) {
                if ($dates === null || $suggestion->overlaps($dates)) {
                    $suggestions[] = $suggestion;
                }
            }

            foreach ($analysis->notes as $note) {
                $notes[] = $named ? $analysis->history->propertyName.': '.$note : $note;
            }
        }

        usort($suggestions, function (Suggestion $a, Suggestion $b): int {
            $settings = ($a->kind === Suggestion::SETTING) <=> ($b->kind === Suggestion::SETTING);

            return $settings !== 0 ? $settings : $b->score <=> $a->score;
        });

        if (count($suggestions) > self::MAX_PER_RUN) {
            $notes[] = sprintf('%d smaller suggestions were left out; the %d that matter most are listed.', count($suggestions) - self::MAX_PER_RUN, self::MAX_PER_RUN);
            $suggestions = array_slice($suggestions, 0, self::MAX_PER_RUN);
        }

        $ordered = [];

        foreach (array_values($suggestions) as $index => $suggestion) {
            $ordered[] = $suggestion->withPriority($index + 1);
        }

        return ['suggestions' => $ordered, 'notes' => $notes];
    }
}
