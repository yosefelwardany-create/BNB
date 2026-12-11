<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

/**
 * The languages the inbox names, by ISO 639-1 code.
 *
 * Codes are what is stored and compared: an account's locale is `en` or
 * `en-CA`, a model says `pt`, and only the primary subtag decides whether a
 * guest wrote in the account's language. Names are what people read, and
 * what a model is told, since "Portuguese" is unambiguous where "pt" invites
 * a guess.
 *
 * Not every language a guest might write in is listed. One that is not keeps
 * the English name the model gave it when it was detected; the list is the
 * set an account may choose to read its inbox in.
 */
final class Languages
{
    /** @var array<string, string> */
    public const NAMES = [
        'ar' => 'Arabic',
        'bg' => 'Bulgarian',
        'ca' => 'Catalan',
        'cs' => 'Czech',
        'da' => 'Danish',
        'de' => 'German',
        'el' => 'Greek',
        'en' => 'English',
        'es' => 'Spanish',
        'et' => 'Estonian',
        'fa' => 'Persian',
        'fi' => 'Finnish',
        'fr' => 'French',
        'he' => 'Hebrew',
        'hi' => 'Hindi',
        'hr' => 'Croatian',
        'hu' => 'Hungarian',
        'id' => 'Indonesian',
        'is' => 'Icelandic',
        'it' => 'Italian',
        'ja' => 'Japanese',
        'ko' => 'Korean',
        'lt' => 'Lithuanian',
        'lv' => 'Latvian',
        'ms' => 'Malay',
        'nl' => 'Dutch',
        'no' => 'Norwegian',
        'pl' => 'Polish',
        'pt' => 'Portuguese',
        'ro' => 'Romanian',
        'ru' => 'Russian',
        'sk' => 'Slovak',
        'sl' => 'Slovenian',
        'sr' => 'Serbian',
        'sv' => 'Swedish',
        'th' => 'Thai',
        'tl' => 'Tagalog',
        'tr' => 'Turkish',
        'uk' => 'Ukrainian',
        'vi' => 'Vietnamese',
        'zh' => 'Chinese',
    ];

    /**
     * The primary language of a code or locale, lower case: `pt-BR` → `pt`,
     * `nb` → `no`. Null for anything that is not shaped like one.
     */
    public static function normalise(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }

        $primary = mb_strtolower(trim(explode('-', str_replace('_', '-', trim($code)))[0]));

        if (preg_match('/^[a-z]{2,3}$/', $primary) !== 1) {
            return null;
        }

        // Norwegian has two written standards and a macro code; the inbox
        // treats them as one language, as guests and staff do.
        return in_array($primary, ['nb', 'nn'], true) ? 'no' : $primary;
    }

    /**
     * A language's English name: from the list, else the name the model gave
     * when it detected it, else the code itself in capitals.
     */
    public static function name(?string $code, ?string $fallback = null): ?string
    {
        $code = self::normalise($code);

        if ($code === null) {
            return null;
        }

        $fallback = $fallback === null ? '' : trim($fallback);

        return self::NAMES[$code] ?? ($fallback !== '' ? mb_substr($fallback, 0, 40) : mb_strtoupper($code));
    }

    public static function knows(string $code): bool
    {
        return array_key_exists($code, self::NAMES);
    }

    /**
     * For a picker: code and name, in the order of the names.
     *
     * @return list<array{code: string, name: string}>
     */
    public static function options(): array
    {
        $names = self::NAMES;
        asort($names);

        return array_values(array_map(
            fn (string $code, string $name): array => ['code' => $code, 'name' => $name],
            array_keys($names),
            $names,
        ));
    }
}
