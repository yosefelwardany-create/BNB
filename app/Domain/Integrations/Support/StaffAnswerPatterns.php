<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Support;

use App\Domain\Integrations\DataObjects\AILearningContext;
use App\Domain\Integrations\DataObjects\AILearningSuggestion;

/**
 * "Guests keep asking about X; staff answered Y", found without a model.
 *
 * What the learning review can still offer when no language model is
 * configured. It does one plain thing: sorts each guest question that a member
 * of staff answered into a topic by keyword, and for each topic proposes a
 * pattern note carrying the most telling staff answer — one given after the
 * agent handed over, where there is one.
 *
 * It does not paraphrase, judge or merge, and its output says so: the
 * proposals are marked as simple pattern notes, with a low confidence, so
 * nobody mistakes keyword matching for a model's reading of the thread. The
 * text is already scrubbed of guest details by the time it arrives here.
 *
 * Deterministic and offline, which is also why the local `echo` provider uses
 * it: the tests and an unconfigured account get the same answer every time.
 */
final class StaffAnswerPatterns
{
    /** Fixed and low: this is keyword matching, not judgement. */
    public const CONFIDENCE = 0.3;

    private const EXCERPT_LIMIT = 400;

    /**
     * Topic => phrases that put a guest's question under it. Checked in order,
     * so the narrower topics come before the ones that would swallow them.
     *
     * @var array<string, list<string>>
     */
    private const TOPICS = [
        'early check-in' => ['early check-in', 'early check in', 'early checkin', 'check in early', 'arrive early', 'earlier check-in', 'drop our bags', 'drop off our bags', 'drop our luggage'],
        'late check-out' => ['late check-out', 'late check out', 'late checkout', 'check out late', 'leave later', 'later check-out'],
        'parking' => ['parking', 'park the car', 'park our car', 'car park', 'garage', 'where to park', 'where can we park'],
        'wifi' => ['wifi', 'wi-fi', 'internet', 'wireless', 'router'],
        'hot water' => ['hot water', 'shower', 'boiler', 'water heater'],
        'heating and air conditioning' => ['heating', 'heater', 'air con', 'aircon', 'air conditioning', 'thermostat', 'radiator'],
        'check-in' => ['check-in', 'check in', 'checkin', 'arrival', 'arriving', 'get the keys', 'the keys', 'key box', 'keybox', 'lockbox', 'get in'],
        'check-out' => ['check-out', 'check out', 'checkout', 'departure', 'leaving'],
        'luggage' => ['luggage', 'suitcase', 'suitcases', 'our bags'],
        'towels and linen' => ['towel', 'towels', 'linen', 'sheets', 'bedding', 'pillow', 'pillows', 'blanket'],
        'laundry' => ['washing machine', 'laundry', 'dryer', 'iron'],
        'kitchen' => ['kitchen', 'oven', 'stove', 'hob', 'dishwasher', 'coffee', 'kettle', 'microwave'],
        'rubbish and recycling' => ['rubbish', 'trash', 'garbage', 'recycling', 'bins'],
        'pool and facilities' => ['pool', 'gym', 'sauna', 'hot tub', 'jacuzzi', 'spa'],
        'transport' => ['airport', 'taxi', 'transfer', 'train', 'bus', 'metro', 'uber'],
        'pets' => ['pet', 'pets', 'dog', 'dogs', 'cat', 'cats'],
        'noise' => ['noise', 'noisy', 'loud', 'party'],
        'tv' => ['tv', 'television', 'netflix', 'remote control'],
        'local recommendations' => ['restaurant', 'restaurants', 'recommend', 'supermarket', 'grocery', 'pharmacy', 'beach'],
    ];

    /**
     * @return list<AILearningSuggestion>
     */
    public static function suggest(AILearningContext $context): array
    {
        /** @var array<string, list<array{ref: string, handed_off: bool, guest: string, staff: string}>> $groups */
        $groups = [];

        foreach ($context->exchanges as $exchange) {
            if (trim($exchange['staff']) === '' || trim($exchange['guest']) === '') {
                continue;
            }

            $topic = self::topicOf($exchange['guest']);

            if ($topic !== null) {
                $groups[$topic][] = $exchange;
            }
        }

        $ranked = [];

        foreach ($groups as $topic => $exchanges) {
            $refs = array_values(array_unique(array_column($exchanges, 'ref')));
            $handedOff = array_values(array_unique(array_column(
                array_filter($exchanges, static fn (array $exchange): bool => $exchange['handed_off']),
                'ref',
            )));

            // The answer given after the agent handed over says most about
            // what the agent did not know; otherwise the first one read.
            $telling = array_values(array_filter($exchanges, static fn (array $exchange): bool => $exchange['handed_off']))[0]
                ?? $exchanges[0];
            $answer = self::excerpt($telling['staff']);

            if ($answer === '') {
                continue;
            }

            $ranked[] = [
                'handed_off' => count($handedOff),
                'threads' => count($refs),
                'topic' => $topic,
                'suggestion' => new AILearningSuggestion(
                    kind: 'pattern_note',
                    topic: 'Guests ask about '.$topic,
                    content: sprintf('Guests ask about %s. Staff answered: %s', $topic, $answer),
                    summary: sprintf(
                        'Guests asked about %s in %d conversation%s%s, and staff answered.',
                        $topic,
                        count($refs),
                        count($refs) === 1 ? '' : 's',
                        $handedOff === [] ? '' : sprintf(
                            ' (%d after the agent handed over)',
                            count($handedOff),
                        ),
                    ),
                    confidence: self::CONFIDENCE,
                    threadRefs: $refs,
                ),
            ];
        }

        usort($ranked, static fn (array $a, array $b): int => [$b['handed_off'], $b['threads'], $a['topic']]
            <=> [$a['handed_off'], $a['threads'], $b['topic']]);

        return array_slice(
            array_map(static fn (array $row): AILearningSuggestion => $row['suggestion'], $ranked),
            0,
            max(0, $context->maxSuggestions),
        );
    }

    /** The topic a guest's question falls under, or null. */
    public static function topicOf(string $text): ?string
    {
        $haystack = mb_strtolower($text);

        foreach (self::TOPICS as $topic => $phrases) {
            foreach ($phrases as $phrase) {
                if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($phrase, '/').'(?![\p{L}\p{N}])/u', $haystack) === 1) {
                    return $topic;
                }
            }
        }

        return null;
    }

    /**
     * The substance of a staff reply: no greeting, no sign-off, one paragraph.
     */
    public static function excerpt(string $reply): string
    {
        $lines = preg_split('/\R/u', trim($reply)) ?: [];
        $kept = [];

        foreach ($lines as $index => $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            // A greeting on its own line, or opening the first one.
            if ($kept === [] && $index <= 1) {
                $line = trim((string) preg_replace(
                    '/^(hi|hello|hey|dear|good (morning|afternoon|evening)|ol[aá]|hola|bonjour)\b[^,.!?\n]{0,40}[,.!]?\s*/iu',
                    '',
                    $line,
                ));

                if ($line === '') {
                    continue;
                }
            }

            // Everything from the sign-off down is the signature.
            if ($kept !== [] && preg_match('/^(best|thanks|thank you|many thanks|kind regards|regards|cheers|warm regards|all the best|see you)\b[^.!?]{0,40}[,.!]?$/iu', $line) === 1) {
                break;
            }

            $kept[] = $line;
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', implode(' ', $kept)));

        if (mb_strlen($text) <= self::EXCERPT_LIMIT) {
            return $text;
        }

        $cut = mb_substr($text, 0, self::EXCERPT_LIMIT);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space === false ? $cut : mb_substr($cut, 0, $space), ' ,;:').'…';
    }
}
