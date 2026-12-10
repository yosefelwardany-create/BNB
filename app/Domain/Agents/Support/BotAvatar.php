<?php

declare(strict_types=1);

namespace App\Domain\Agents\Support;

/**
 * The faces an agent can be given, as a fixed list.
 *
 * Operators who run a bot per flat think of them as people — Alex on the third
 * floor, David in the annexe — and pick the right one off a card by its face
 * before they read the name. Until now that meant typing a URL to an image
 * hosted somewhere else, which almost nobody does: the link rots, the host goes
 * away, and the card falls back to a letter.
 *
 * So these ship with the platform. The drawings live in the frontend as inline
 * SVG, which means no fetch, nothing to break, and a crisp face at any size.
 * What is stored here is only the key — `nova`, `cobalt` — so the picture can be
 * redrawn later without touching a single property's settings.
 *
 * This list is the authority on which keys are real. A stored value outside it
 * is dropped when the brief is read, so a row written by an import or an older
 * version cannot put an unknown key into a page.
 */
final class BotAvatar
{
    /**
     * Every face, as `key => the name on the picker`.
     *
     * Named after colours and materials rather than people: an operator renames
     * their bot constantly, and a face called "Alex" that somebody has renamed
     * "Reception" reads as a mistake.
     *
     * @var array<string, string>
     */
    public const CATALOGUE = [
        'nova' => 'Nova',
        'pixel' => 'Pixel',
        'echo' => 'Echo',
        'juno' => 'Juno',
        'sable' => 'Sable',
        'lumen' => 'Lumen',
        'maple' => 'Maple',
        'cobalt' => 'Cobalt',
        'ember' => 'Ember',
        'fern' => 'Fern',
        'onyx' => 'Onyx',
        'clay' => 'Clay',
        'indigo' => 'Indigo',
        'saffron' => 'Saffron',
        'birch' => 'Birch',
        'slate' => 'Slate',
        'coral' => 'Coral',
        'moss' => 'Moss',
        'dune' => 'Dune',
        'frost' => 'Frost',
    ];

    /**
     * @return list<string>
     */
    /**
     * The devices a face can be built from, as `key => name`.
     *
     * A ready-made face is a device on a colour chosen for it. With these and
     * {@see self::COLOURS} somebody running twenty flats can give every agent a
     * face of its own instead of the same twenty faces going round again: the
     * key is `{style}-{colour}`, `visor-teal`, and like a ready-made key it is
     * only ever a word from these lists, never a path or an address.
     *
     * @var array<string, string>
     */
    public const STYLES = [
        'dots' => 'Dots',
        'visor' => 'Visor',
        'cyclops' => 'Cyclops',
        'square' => 'Square eyes',
        'arc' => 'Smiling eyes',
        'antenna' => 'Antenna',
        'headphones' => 'Headphones',
        'oval' => 'Oval eyes',
        'bolt' => 'Bolt',
        'grid' => 'Grid',
        'smile' => 'Smile',
        'wink' => 'Wink',
        'glasses' => 'Glasses',
        'cat' => 'Cat',
        'bear' => 'Bear',
        'star' => 'Star',
        'heart' => 'Heart',
        'leaf' => 'Leaf',
        'moon' => 'Moon',
        'sun' => 'Sun',
        'crown' => 'Crown',
        'chat' => 'Speech bubble',
        'key' => 'Key',
        'house' => 'House',
    ];

    /**
     * The colours a built face can wear, as `key => name`.
     *
     * Spread round the whole wheel and down into the dark and earthy shades, so
     * two flats side by side on a card can always be told apart.
     *
     * @var array<string, string>
     */
    public const COLOURS = [
        'red' => 'Red',
        'coral' => 'Coral',
        'orange' => 'Orange',
        'amber' => 'Amber',
        'gold' => 'Gold',
        'olive' => 'Olive',
        'lime' => 'Lime',
        'green' => 'Green',
        'emerald' => 'Emerald',
        'teal' => 'Teal',
        'cyan' => 'Cyan',
        'sky' => 'Sky',
        'blue' => 'Blue',
        'navy' => 'Navy',
        'indigo' => 'Indigo',
        'violet' => 'Violet',
        'purple' => 'Purple',
        'fuchsia' => 'Fuchsia',
        'pink' => 'Pink',
        'rose' => 'Rose',
        'brown' => 'Brown',
        'sand' => 'Sand',
        'slate' => 'Slate',
        'graphite' => 'Graphite',
    ];

    /** The ready-made keys. A built face is checked by {@see self::exists()}. */
    public static function keys(): array
    {
        return array_keys(self::CATALOGUE);
    }

    /** A ready-made face, or a style and a colour from the lists above. */
    public static function exists(?string $key): bool
    {
        return self::name($key) !== null;
    }

    /**
     * The name the picker prints for a key, or null for a key that is not a face.
     *
     * "Teal visor" for a built face: colour first, the way somebody says it.
     */
    public static function name(?string $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        if (array_key_exists($key, self::CATALOGUE)) {
            return self::CATALOGUE[$key];
        }

        $parts = explode('-', $key);

        if (count($parts) !== 2 || ! isset(self::STYLES[$parts[0]], self::COLOURS[$parts[1]])) {
            return null;
        }

        return self::COLOURS[$parts[1]].' '.mb_strtolower(self::STYLES[$parts[0]]);
    }

    /**
     * Every ready-made face, for the picker.
     *
     * @return list<array{key: string, name: string}>
     */
    public static function all(): array
    {
        return self::listed(self::CATALOGUE);
    }

    /** @return list<array{key: string, name: string}> */
    public static function styles(): array
    {
        return self::listed(self::STYLES);
    }

    /** @return list<array{key: string, name: string}> */
    public static function colours(): array
    {
        return self::listed(self::COLOURS);
    }

    /**
     * @param  array<string, string>  $names
     * @return list<array{key: string, name: string}>
     */
    private static function listed(array $names): array
    {
        $listed = [];

        foreach ($names as $key => $name) {
            $listed[] = ['key' => $key, 'name' => $name];
        }

        return $listed;
    }
}
