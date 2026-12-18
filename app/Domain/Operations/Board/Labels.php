<?php

declare(strict_types=1);

namespace App\Domain\Operations\Board;

/**
 * Card labels: short, lower case, no duplicates.
 *
 * Lower case so a filter for "wifi" finds what a person typed as "WiFi", and
 * so a bot adding "plumbing" never sits beside a person's "Plumbing".
 */
final class Labels
{
    public const MAX_PER_CARD = 12;

    public const MAX_LENGTH = 40;

    public const OVERDUE = 'overdue';

    public const GUEST_REQUEST = 'guest request';

    public const ARRIVAL = 'arrival';

    public const ARRIVAL_TODAY = 'arrival today';

    public const CHECKOUT_TODAY = 'checkout today';

    public const TURNOVER = 'turnover';

    /**
     * @param  iterable<mixed>  $labels
     * @param  bool  $cap  keep at most MAX_PER_CARD (one card's worth)
     * @return list<string>
     */
    public static function normalise(iterable $labels, bool $cap = true): array
    {
        $kept = [];

        foreach ($labels as $label) {
            if (! is_string($label)) {
                continue;
            }

            $label = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $label)));

            if ($label === '' || in_array($label, $kept, true)) {
                continue;
            }

            $kept[] = mb_substr($label, 0, self::MAX_LENGTH);
        }

        return $cap ? array_slice($kept, 0, self::MAX_PER_CARD) : $kept;
    }

    /**
     * The same labels in a stable order, for comparing two lists.
     *
     * @param  iterable<mixed>  $labels
     * @return list<string>
     */
    public static function sorted(iterable $labels, bool $cap = true): array
    {
        $labels = self::normalise($labels, $cap);
        sort($labels);

        return $labels;
    }

    /**
     * "Added label plumbing", "Removed label overdue", or both.
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     */
    public static function describeChange(array $before, array $after): string
    {
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        $parts = [];

        if ($added !== []) {
            $parts[] = sprintf('Added label%s %s', count($added) === 1 ? '' : 's', implode(', ', $added));
        }

        if ($removed !== []) {
            $parts[] = sprintf('%s label%s %s', $parts === [] ? 'Removed' : 'removed', count($removed) === 1 ? '' : 's', implode(', ', $removed));
        }

        return $parts === [] ? 'Labels unchanged' : implode('; ', $parts);
    }
}
