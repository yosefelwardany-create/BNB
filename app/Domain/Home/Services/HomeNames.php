<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Home\Support\AgentNames;
use App\Domain\Properties\Models\Property;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Which properties a sentence names: by the property's name, its agent's
 * name, or its city. A whole name wins over a word that several share.
 */
class HomeNames
{
    /** Words that stand in property names and mean nothing by themselves. */
    private const GENERIC = [
        'apartment', 'apartments', 'apt', 'house', 'flat', 'studio', 'room', 'rooms', 'suite', 'suites', 'villa', 'loft', 'home', 'place', 'unit',
        'the', 'and', 'with', 'near', 'for', 'from', 'this', 'that', 'guest', 'guests', 'review', 'reviews', 'price', 'prices', 'photo', 'photos',
        'check', 'clean', 'today', 'night', 'nights', 'month', 'last', 'week', 'message', 'messages', 'agent', 'property', 'booking', 'revenue',
        'open', 'next', 'here', 'show', 'task', 'block', 'pause', 'free', 'rate', 'rates', 'hello', 'habitat',
    ];

    /**
     * @param  Collection<int, Property>  $properties
     * @return Collection<int, Property>
     */
    public function in(string $text, Collection $properties): Collection
    {
        $left = self::plain($text);
        $found = collect();

        // Whole names first, longest first, each taken out of the text so its
        // words do not point at a neighbour too.
        foreach ($properties->sortByDesc(fn (Property $property): int => mb_strlen($property->displayName())) as $property) {
            foreach (array_unique([self::plain($property->displayName()), self::plain((string) $property->name)]) as $name) {
                if (strlen($name) >= 3 && ! in_array($name, self::GENERIC, true) && self::has($left, $name)) {
                    $found->push($property);
                    $left = trim((string) preg_replace('/(?<![a-z0-9])'.preg_quote($name, '/').'(?![a-z0-9])/', ' | ', $left));

                    break;
                }
            }
        }

        $words = fn (?string $name): array => array_filter(
            explode(' ', self::plain((string) $name)),
            static fn (string $word): bool => strlen($word) >= 4 && ! in_array($word, self::GENERIC, true),
        );

        $more = $properties->reject(fn (Property $property): bool => $found->contains($property))->filter(function (Property $property) use ($left, $words): bool {
            $bot = self::plain((string) AgentNames::bot($property));
            $city = self::plain((string) $property->city);

            if ((strlen($bot) >= 3 && ! in_array($bot, self::GENERIC, true) && self::has($left, $bot)) || (strlen($city) >= 4 && self::has($left, $city))) {
                return true;
            }

            foreach ($words($property->displayName()) as $word) {
                if (self::has($left, $word)) {
                    return true;
                }
            }

            return false;
        });

        $all = $found->concat($more)->map(fn (Property $property): string => (string) $property->getKey())->all();

        return $properties->whereIn('id', $all)->values();
    }

    public static function plain(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9|]+/', ' ', Str::lower(Str::ascii($text))));
    }

    private static function has(string $text, string $words): bool
    {
        return preg_match('/(?<![a-z0-9])'.preg_quote($words, '/').'(?![a-z0-9])/', $text) === 1;
    }
}
