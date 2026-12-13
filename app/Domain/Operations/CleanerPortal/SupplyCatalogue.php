<?php

declare(strict_types=1);

namespace App\Domain\Operations\CleanerPortal;

/**
 * The supplies a cleaner can flag as running low with one tap.
 *
 * Fixed in code: a short list the cleaner recognises at a glance beats a
 * configurable one nobody maintains. "Other" asks for a note.
 */
final class SupplyCatalogue
{
    public const OTHER = 'other';

    private const ITEMS = [
        'toilet_paper' => 'Toilet paper',
        'paper_towels' => 'Paper towels',
        'towels' => 'Towels',
        'bed_linen' => 'Bed linen',
        'dish_soap' => 'Dish soap',
        'laundry_detergent' => 'Laundry detergent',
        'coffee' => 'Coffee',
        'tea' => 'Tea',
        'trash_bags' => 'Trash bags',
        'shampoo_soap' => 'Shampoo / soap',
        self::OTHER => 'Other',
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ITEMS);
    }

    public static function label(string $item): string
    {
        return self::ITEMS[$item] ?? ucfirst(str_replace('_', ' ', $item));
    }

    /** @return list<array{key: string, label: string}> */
    public static function all(): array
    {
        return array_map(
            static fn (string $key, string $label): array => ['key' => $key, 'label' => $label],
            array_keys(self::ITEMS),
            array_values(self::ITEMS),
        );
    }
}
