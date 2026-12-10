<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

/**
 * The inbox's vocabulary for what a thread is about.
 *
 * Each topic is a filter in the inbox and a count in its summary. The words
 * that mark the obvious cases live here, next to the label staff read, so a
 * reason shown on a thread ("Mentions refund") can always be traced to the
 * rule that produced it.
 *
 * "Inquiry" is not here on purpose: whether a thread is a pre-booking inquiry
 * is a fact about its reservation, read live from the reservation's status,
 * not a judgement about its words that could go stale once it is booked.
 */
final class ThreadTopics
{
    public const MONEY_CLAIM = 'money_claim';

    public const COMPLAINT = 'complaint';

    public const CHECK_IN_ISSUE = 'check_in_issue';

    public const CHANGE_REQUEST = 'change_request';

    public const REVIEW_RISK = 'review_risk';

    public const LABELS = [
        self::MONEY_CLAIM => 'Money claim',
        self::COMPLAINT => 'Complaint',
        self::CHECK_IN_ISSUE => 'Check-in issue',
        self::CHANGE_REQUEST => 'Extension or change',
        self::REVIEW_RISK => 'Review risk',
    ];

    /**
     * Word patterns per topic, matched case-insensitively on word boundaries
     * in what the guest wrote. The text that matched is the reason shown
     * ("Mentions refund"), so staff can see why a thread was filed where it is.
     *
     * Order matters within a topic: the more specific phrases come first so
     * the reason names them rather than a word inside them.
     *
     * @var array<string, list<string>>
     */
    public const RULES = [
        self::MONEY_CLAIM => [
            'partial refund', 'money back', 'refund(?:s|ed|ing)?', 'reimburs\w*', 'compensat\w*',
            'damage[ds]?', 'security deposit', 'deposit', 'charge ?backs?', 'dispute[ds]?',
        ],
        self::COMPLAINT => [
            'not as described', 'complain\w*', 'dirty', 'filthy', 'unsafe', 'disgust\w*', 'broken',
            'not working', 'doesn\'?t work', 'cockroach\w*', 'bed ?bugs?', 'mou?ldy?', 'stain(?:s|ed)',
            'smell\w*', 'stinks?', 'noisy', 'unacceptable', 'rude',
        ],
        self::CHECK_IN_ISSUE => [
            'locked out', 'can\'?t get in', 'cannot get in', 'can\'?t enter', 'cannot enter',
            'can\'?t open', 'cannot open', 'won\'?t open', 'wrong code',
            'code (?:is not|isn\'?t|doesn\'?t|does not) work\w*', 'door code', 'access code', 'lock ?box',
            'smart ?lock', 'key ?(?:card|fob)', 'keys?', 'lock', 'access', 'code',
        ],
        self::CHANGE_REQUEST => [
            'early check-?in', 'late check-?out', 'check in earlier', 'check out later',
            'extra nights?', 'another night', 'one more night', 'stay longer', 'extend\w*', 'extension',
            'change (?:the |my |our )?dates', 'different dates',
            'move (?:the |my |our )?(?:booking|reservation|stay|dates)', 'add (?:a|one|another) guest',
            'more guests', 'alteration', 'modify', 'shorten', 'leave early',
        ],
    ];

    /**
     * An unhappy tone. With a stay behind it, this is a review at risk even
     * when nothing above names a problem outright.
     *
     * @var list<string>
     */
    public const UNHAPPY = [
        'never again', 'not happy', 'disappoint\w*', 'terrible', 'awful', 'horrible', 'worst',
        'unacceptable', 'upset', 'angry', 'furious', 'frustrat\w*', 'unhappy', 'ridiculous', 'poor',
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::LABELS);
    }

    /**
     * The first rule in `$patterns` that the text matches, as the words the
     * guest actually used, or null.
     *
     * @param  list<string>  $patterns
     */
    public static function firstMatch(string $text, array $patterns): ?string
    {
        foreach ($patterns as $pattern) {
            if (preg_match(self::regex($pattern), $text, $match) === 1) {
                return mb_strtolower($match[1]);
            }
        }

        return null;
    }

    /**
     * Where the first rule in `$patterns` matches, among separate messages:
     * the same rule {@see firstMatch()} would name, found in the newest
     * message that has it, so a mark in the thread points at the words the
     * reason names and, of those, the latest the guest wrote.
     *
     * Positions are in characters of that message, not bytes, so they survive
     * the trip to a browser that counts accented letters as one.
     *
     * @param  array<array-key, string>  $messages  oldest first
     * @param  list<string>  $patterns
     * @return array{key: array-key, start: int, length: int, text: string}|null
     */
    public static function locate(array $messages, array $patterns): ?array
    {
        $newestFirst = array_reverse($messages, true);

        foreach ($patterns as $pattern) {
            foreach ($newestFirst as $key => $body) {
                if (preg_match(self::regex($pattern), $body, $match, PREG_OFFSET_CAPTURE) !== 1) {
                    continue;
                }

                [$text, $byte] = $match[1];

                return [
                    'key' => $key,
                    'start' => mb_strlen(substr($body, 0, $byte)),
                    'length' => mb_strlen($text),
                    'text' => $text,
                ];
            }
        }

        return null;
    }

    /** One rule as a pattern: case-insensitive, never part of a longer word. */
    private static function regex(string $pattern): string
    {
        return '/(?<![\p{L}\p{N}])('.$pattern.')(?![\p{L}\p{N}])/iu';
    }
}
