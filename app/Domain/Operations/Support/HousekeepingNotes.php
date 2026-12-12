<?php

declare(strict_types=1);

namespace App\Domain\Operations\Support;

use App\Domain\Agents\Support\LearningRedactor;
use App\Domain\Reservations\Models\Reservation;

/**
 * What housekeeping needs to know about a stay, and nothing else.
 *
 * Pets, an infant, a cot or an extra bed asked for, and the words of the
 * booking's own notes (the guest's requests, the team's internal note) — with
 * every way of reaching the guest and every word about money taken out first.
 * A cleaner needs "travelling with a dog", not the guest's mobile number or
 * which card paid.
 *
 * Deliberately over-eager, like {@see LearningRedactor} that it builds on: a
 * whole sentence goes when it mentions a payment or held a phone number or an
 * address. A note missing a sentence is a small loss; a cleaner's phone
 * holding a guest's card details is not.
 */
final class HousekeepingNotes
{
    private const LIMIT = 280;

    /** Words that make a sentence about money, which housekeeping never needs. */
    private const PAYMENT = '/\b(?:paid|pay|pays|paying|payment|payments|payout|card|cards|credit|debit|visa|mastercard|amex|iban|swift|bic|bank|transfer|wire|refund|refunded|deposit|invoice|invoiced|balance|charge|charged|cvv|cvc|stripe|paypal|cash|price|discount|tip)\b|[€$£]\s?\d|\d\s?[€$£]|\b\d+(?:[.,]\d+)?\s?(?:eur|usd|gbp|cad|aud|chf)\b/iu';

    private const COT = '/\b(?:cot|cots|crib|cribs|travel\s+cot|pack\s*(?:n|\'n\'|and)\s*play|baby\s+bed|high\s*chair)\b/iu';

    private const EXTRA_BED = '/\b(?:extra|additional|spare|second)\s+bed\b|\b(?:sofa[\s-]?bed|rollaway|roll-away|camp\s+bed|z-bed|folding\s+bed|air\s+mattress)\b/iu';

    /**
     * @return list<array{kind: string, which: string, label: string, text: string}>
     */
    public function for(Reservation $reservation, string $which): array
    {
        $notes = [];
        $counts = $reservation->guestCounts();
        $pets = (int) ($counts['pets'] ?? 0);
        $infants = (int) ($counts['infants'] ?? 0);
        $arriving = $which === 'arrival';

        if ($pets > 0) {
            $notes[] = $this->note('pets', $which, 'Pets', $arriving
                ? sprintf('Arriving with %d %s', $pets, $pets === 1 ? 'pet' : 'pets')
                : sprintf('%d %s stayed: check for hair and marks', $pets, $pets === 1 ? 'pet' : 'pets'));
        }

        if ($arriving && $infants > 0) {
            $notes[] = $this->note('infant', $which, 'Infant', sprintf('%d %s travelling', $infants, $infants === 1 ? 'infant' : 'infants'));
        }

        // The guest's own requests matter for the stay ahead; the departing
        // guest's are history. The team's note matters either way.
        $sources = array_filter([
            'Guest request' => $arriving ? $reservation->guest_notes : null,
            'Team note' => $reservation->internal_notes,
        ], static fn (mixed $text): bool => is_string($text) && trim($text) !== '');

        $raw = implode("\n", $sources);

        if ($arriving && $raw !== '' && preg_match(self::COT, $raw) === 1) {
            $notes[] = $this->note('cot', $which, 'Cot', 'Cot requested');
        }

        if ($arriving && $raw !== '' && preg_match(self::EXTRA_BED, $raw) === 1) {
            $notes[] = $this->note('extra_bed', $which, 'Extra bed', 'Extra bed requested');
        }

        if ($sources !== []) {
            $redactor = $this->redactorFor($reservation);

            foreach ($sources as $label => $text) {
                $clean = $this->clean((string) $text, $redactor);

                if ($clean !== '') {
                    $notes[] = $this->note('note', $which, $label, $clean);
                }
            }
        }

        return $notes;
    }

    /**
     * The text with contact details, codes and money taken out, sentence by
     * sentence, and cut to a length that fits on a phone.
     */
    public function clean(string $text, LearningRedactor $redactor): string
    {
        $text = strip_tags(str_replace("\r\n", "\n", $text));
        $kept = [];

        foreach (preg_split('/\n+|(?<=[.!?])\s+/u', $text) ?: [] as $sentence) {
            $sentence = trim($sentence);

            if ($sentence === '' || preg_match(self::PAYMENT, $sentence) === 1) {
                continue;
            }

            $scrubbed = trim($redactor->scrub($sentence));

            // A sentence that was there to say how to reach the guest has
            // nothing left for housekeeping once the number is gone.
            if ($scrubbed === '' || preg_match('/\[(?:email|phone|link)\]/', $scrubbed) === 1) {
                continue;
            }

            $kept[] = $scrubbed;
        }

        $joined = trim(implode(' ', $kept));

        return mb_strlen($joined) > self::LIMIT ? rtrim(mb_substr($joined, 0, self::LIMIT)).'…' : $joined;
    }

    private function redactorFor(Reservation $reservation): LearningRedactor
    {
        $guest = $reservation->relationLoaded('guest') ? $reservation->guest : null;

        // The first name is on the card anyway; the rest of the name is not.
        $names = array_values(array_filter([
            $guest?->fullName(),
            $guest?->last_name,
            $guest?->display_name,
        ], static fn (mixed $name): bool => is_string($name) && trim($name) !== ''));

        $references = array_values(array_filter([
            $reservation->confirmation_code,
            $reservation->external_confirmation_code,
            $reservation->external_reservation_id,
            $guest?->email,
            $guest?->phone,
            $guest?->secondary_phone,
        ], static fn (mixed $value): bool => is_string($value) && trim($value) !== ''));

        return new LearningRedactor($names, $references);
    }

    /**
     * @return array{kind: string, which: string, label: string, text: string}
     */
    private function note(string $kind, string $which, string $label, string $text): array
    {
        return ['kind' => $kind, 'which' => $which, 'label' => $label, 'text' => $text];
    }
}
