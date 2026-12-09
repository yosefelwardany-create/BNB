<?php

declare(strict_types=1);

namespace App\Domain\Agents\Support;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;

/**
 * Takes guest details out of text the learning review reads and writes.
 *
 * Run twice: on the threads before a model sees them, and on everything that
 * comes back before a person does. The second pass is not redundant — a model
 * can reconstruct a name from context, and the first pass cannot catch what
 * was never there to catch.
 *
 * What it removes, and why each:
 *
 *  - **The guest's own names and booking references**, which it is told. A
 *    pattern cannot know that "Delicia" is a name; the thread's guest record
 *    can.
 *  - **Email addresses and phone numbers**, anyone's. A learned fact never
 *    carries one; a number worth keeping is added by a person, by hand.
 *  - **Anything shaped like a booking code** (capitals and digits, six or
 *    more), even one the thread's own booking does not explain: a guest may
 *    quote another stay's code, or the thread may have no booking at all.
 *  - **Anything that reads as a code or password** ("the door code is 4512").
 *    A fact learned from one guest's arrival message could otherwise end up in
 *    a knowledge base the guest agent reads, and walk around the entitlement
 *    gate that hands out door codes only to a paid, current booking.
 *  - **Links carrying a token**, such as a guest portal address. Plain links
 *    to a public page are kept.
 *
 * Deliberately over-eager. A learned fact missing a digit is a small loss; a
 * knowledge base quoting one guest's phone number to the next is not.
 */
final class LearningRedactor
{
    /**
     * @param  list<string>  $names  The guests' names, as their records hold them.
     * @param  list<string>  $references  Booking codes, and the guests' own addresses and numbers, to hide.
     */
    public function __construct(
        private readonly array $names = [],
        private readonly array $references = [],
    ) {}

    /**
     * A redactor that knows one conversation's guest: their names as the
     * records hold them, their booking's codes and their contact details.
     */
    public static function forConversation(Conversation $conversation): self
    {
        [$names, $references] = self::identifiersOf($conversation);

        return new self($names, $references);
    }

    /**
     * The guest's names and references on one conversation, to hide.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    public static function identifiersOf(Conversation $conversation): array
    {
        $conversation->loadMissing(['guest', 'reservation']);

        $guest = $conversation->guest;
        $reservation = $conversation->reservation;

        $authors = Message::query()
            ->where('conversation_id', $conversation->getKey())
            ->where('direction', Message::INBOUND)
            ->whereNotNull('author_name')
            ->distinct()
            ->limit(10)
            ->pluck('author_name')
            ->all();

        $names = array_filter([
            $guest?->fullName(),
            $guest?->display_name,
            $guest?->first_name,
            $guest?->last_name,
            ...$authors,
        ], static fn (mixed $name): bool => is_string($name) && trim($name) !== '');

        // Each word of a full name too, so "Delicia" is caught where only
        // "Delicia Moreau" was on record.
        foreach ($names as $name) {
            foreach (preg_split('/\s+/u', trim($name)) ?: [] as $part) {
                $names[] = $part;
            }
        }

        $references = array_filter([
            $reservation?->confirmation_code,
            $reservation?->external_confirmation_code,
            $reservation?->external_reservation_id,
            $guest?->email,
            $guest?->phone,
            $guest?->secondary_phone,
        ], static fn (mixed $value): bool => is_string($value) && trim($value) !== '');

        return [array_values(array_unique($names)), array_values(array_unique($references))];
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $references
     */
    public function with(array $names, array $references = []): self
    {
        return new self(
            array_values(array_unique([...$this->names, ...$names])),
            array_values(array_unique([...$this->references, ...$references])),
        );
    }

    public function scrub(string $text): string
    {
        $text = $this->links($text);

        $text = (string) preg_replace('/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}.-]+\.\p{L}{2,}/u', '[email]', $text);

        $text = (string) preg_replace_callback(
            '/(?<![\p{L}\p{N}])\+?\d[\d\s().\/-]{5,}\d(?![\p{L}\p{N}])/u',
            static function (array $match): string {
                $digits = preg_replace('/\D/', '', $match[0]) ?? '';

                // A date or a time range is not a phone number.
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($match[0])) === 1 || strlen($digits) < 7) {
                    return $match[0];
                }

                return '[phone]';
            },
            $text,
        );

        $text = $this->secrets($text);

        // HMABC12345, 4QX9KZ: a run of capitals and digits with both in it.
        $text = (string) preg_replace('/(?<![\p{L}\p{N}])(?=[A-Z0-9]*\d)(?=[A-Z0-9]*[A-Z])[A-Z0-9]{6,}(?![\p{L}\p{N}])/u', '[hidden]', $text);

        foreach ($this->sorted($this->references) as $reference) {
            $text = (string) preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($reference, '/').'(?![\p{L}\p{N}])/iu', '[hidden]', $text);
        }

        foreach ($this->sorted($this->names) as $name) {
            $text = (string) preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($name, '/').'(?![\p{L}\p{N}])/iu', 'the guest', $text);
        }

        return $text;
    }

    /**
     * Longest first, so "Delicia Moreau" goes before "Delicia" leaves "the
     * guest Moreau" behind. Very short fragments are left alone: a two-letter
     * name would take the middle out of half the words in a sentence.
     *
     * @param  list<string>  $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        $values = array_values(array_unique(array_filter(
            array_map(static fn (string $value): string => trim($value), $values),
            static fn (string $value): bool => mb_strlen($value) >= 3,
        )));
        usort($values, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $values;
    }

    private function links(string $text): string
    {
        return (string) preg_replace_callback(
            '/\bhttps?:\/\/[^\s<>"\']+/iu',
            static function (array $match): string {
                $url = $match[0];
                $query = parse_url($url, PHP_URL_QUERY);

                // A query string or a long opaque segment is somebody's key.
                if (($query !== null && $query !== false && $query !== '')
                    || preg_match('/[A-Za-z0-9_-]{20,}/', (string) parse_url($url, PHP_URL_PATH)) === 1) {
                    return '[link]';
                }

                return $url;
            },
            $text,
        );
    }

    private function secrets(string $text): string
    {
        return (string) preg_replace_callback(
            '/\b((?:door|lock|key\s?box|key\s?safe|lockbox|gate|alarm|access|entry|building|wi-?fi|safe)\s+)?'
            .'(code|pin|passcode|password|pwd)(\s*(?:(?:is|was)\b|[:=-])\s*|\s+)([^\s,;]{3,})/iu',
            static function (array $match): string {
                $value = rtrim($match[4], '.!?');
                $explicit = preg_match('/\b(is|was)\b|[:=-]/i', $match[3]) === 1;

                // "code of conduct" is not a code; "code 4512" and "password: x" are.
                if (! $explicit && preg_match('/\d/', $value) !== 1) {
                    return $match[0];
                }

                return $match[1].$match[2].$match[3].'[withheld]'.substr($match[4], strlen($value));
            },
            $text,
        );
    }
}
