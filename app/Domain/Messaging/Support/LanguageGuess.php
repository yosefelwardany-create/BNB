<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

/**
 * What can be told about a message's language without asking a model.
 *
 * Most guests of an English-speaking account write in English, and asking a
 * model to confirm that for every "Thanks, see you tomorrow!" would double
 * the cost of every inbound message for no change on screen. So the plain
 * cases are settled here, and only the rest are asked about.
 *
 * Deliberately one-sided. This only ever answers "plainly English" or "can't
 * tell"; it never decides a message *is* foreign, and never names any other
 * language. A wrong "can't tell" costs one request that comes back "same
 * language". A wrong "plainly English" would hide a translation somebody
 * needed, so the test is strict: several of English's own small words, a
 * fair share of the message, and next to no accented letters, which English
 * rarely uses and its neighbours use constantly.
 */
final class LanguageGuess
{
    /**
     * Small words that are English and not also common words in the
     * languages guests here usually write in. "is", "in", "on", "was",
     * "will", "die", "me" and "a" are left out for that reason: Dutch, German,
     * French and Spanish all have them.
     */
    private const MARKERS = [
        'the', 'and', 'you', 'your', 'yours', 'we', 'our', 'us', 'they', 'their', 'them', 'he', 'she', 'his',
        "it's", "i'm", "i've", "i'll", "i'd", "we're", "we'll", "you're", "that's", "there's", "what's",
        'are', 'were', 'have', 'has', 'had', 'would', 'could', 'should', 'can', "can't", "don't", "didn't",
        "doesn't", "won't", "isn't", 'what', 'when', 'where', 'which', 'who', 'why', 'how', 'there', 'this',
        'that', 'these', 'those', 'with', 'from', 'about', 'into', 'please', 'thanks', 'thank', 'hi', 'hello',
        'just', 'any', 'my', 'of', 'to', 'for', 'at', 'be', 'been', 'do', 'does', 'did', 'not', 'if', 'or',
        'but', 'very', 'much', 'get', 'got', 'it', 'by', 'up', 'out', 'some', 'tomorrow', 'today', 'tonight',
    ];

    /** Words of a whole reply too short for the rule below to apply to it. */
    private const SHORT_REPLIES = [
        'ok', 'okay', 'yes', 'yeah', 'yep', 'thanks', 'thank', 'you', 'thx', 'great', 'perfect', 'cool', 'sure',
        'hi', 'hello', 'hey', 'bye', 'good', 'morning', 'evening', 'night', 'see', 'soon', 'awesome', 'got', 'it',
        'sounds', 'lovely', 'fine', 'noted', 'brilliant', 'amazing', 'much', 'so', 'very', 'cheers', 'all', 'set',
    ];

    /**
     * Nothing a person could translate: emoji, numbers, a link, punctuation.
     */
    public static function hasNoWords(string $text): bool
    {
        return self::words($text) === [];
    }

    /**
     * Whether the text is, without any doubt this can see, written in the
     * given language. Only English is judged; for any other language the
     * answer is "can't tell", which sends the message to the model.
     */
    public static function isPlainly(string $text, string $language): bool
    {
        if (Languages::normalise($language) !== 'en') {
            return false;
        }

        $words = self::words($text);
        $count = count($words);

        if ($count === 0) {
            return false;
        }

        foreach ($words as $word) {
            // Another script altogether: Cyrillic, Greek, Arabic, Han and the rest.
            if (preg_match('/[^\p{Latin}\'’]/u', $word) === 1) {
                return false;
            }
        }

        $accented = count(array_filter($words, fn (string $word): bool => preg_match('/[^a-z\']/', $word) === 1));

        if ($accented > max(0, intdiv($count, 10))) {
            return false;
        }

        // "Ok thanks", "Perfect, see you soon": too short for the share of
        // small words below to mean anything, but made only of words that
        // are English and nothing else.
        if ($count <= 5 && array_diff($words, self::SHORT_REPLIES, self::MARKERS) === []
            && array_intersect($words, self::SHORT_REPLIES) !== []) {
            return true;
        }

        $hits = array_values(array_filter($words, fn (string $word): bool => in_array($word, self::MARKERS, true)));

        return count(array_unique($hits)) >= 2 && count($hits) / $count >= 0.25;
    }

    /**
     * The words, lower case, with curly apostrophes made straight. Links and
     * addresses are taken out first: a URL is not English or anything else.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        $text = preg_replace('~\b(?:https?://|www\.)\S+|\S+@\S+\.\S+~iu', ' ', $text) ?? $text;
        $text = str_replace('’', "'", $text);

        preg_match_all("/\p{L}+(?:'\p{L}+)*/u", mb_strtolower($text), $matches);

        return array_values($matches[0]);
    }
}
