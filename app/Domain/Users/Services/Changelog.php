<?php

declare(strict_types=1);

namespace App\Domain\Users\Services;

use App\Domain\Organization\Models\Organization;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;

/**
 * "What's New": which releases in config/changelog.php a person may read, and
 * which of those they have not seen yet.
 *
 * Three rules, in this order:
 *
 *  1. Only `public` releases ever leave this class. An internal one (or one
 *     whose visibility is missing or misspelt) is invisible to every method
 *     that answers a person, so it can never open the popup.
 *  2. A release is for somebody when one of its audience tokens describes them
 *     in the account they are signed in to (see the config file for the list).
 *  3. "Unseen" means newer than the release their marker points at, where
 *     newer is the release's place in the whole registry (internal entries
 *     included), newest first. So a marker set on a host release still orders
 *     correctly against a cleaner release, and a deploy that adds only
 *     internal entries leaves everybody's `has_unseen` false.
 *
 * @phpstan-type Item array{category: string, title: string, description: string}
 * @phpstan-type Release array{id: string, date: string, title: string, items: list<Item>}
 */
class Changelog
{
    public const CATEGORIES = ['new', 'improved', 'fixed'];

    public const VISIBILITIES = ['public', 'internal'];

    /** Audience tokens that are not a role slug. */
    public const GROUPS = ['all', 'host', 'client', 'platform-admin'];

    public function __construct(private readonly AccessControl $access) {}

    /**
     * Every entry in the registry, newest first, exactly as configured.
     *
     * Ordered by date (newest first); entries on the same day keep the order
     * they are written in, which is newest first by convention.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $releases = array_values(array_filter(
            (array) config('changelog.releases', []),
            fn ($release): bool => is_array($release) && is_string($release['id'] ?? null) && $release['id'] !== '',
        ));

        // usort is stable, so same-day entries keep their written order.
        usort($releases, fn (array $a, array $b): int => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? '')));

        return $releases;
    }

    /**
     * Every audience token that may be used in the registry.
     *
     * @return list<string>
     */
    public static function knownAudiences(): array
    {
        return array_values(array_unique([...self::GROUPS, ...array_keys(RoleRegistry::definitions())]));
    }

    /**
     * The audience tokens that describe this person in this account.
     *
     * @return list<string>
     */
    public function audiencesFor(User $user, ?Organization $organization): array
    {
        $tokens = ['all'];

        if ($user->isPlatformAdmin()) {
            $tokens[] = 'platform-admin';
            $tokens[] = 'host';
        }

        $membership = $organization === null
            ? null
            : $this->access->membership($user, $organization, withPermissions: false);

        if ($membership !== null) {
            $membership->loadMissing('roles');

            foreach ($membership->roles as $role) {
                $tokens[] = (string) $role->slug;
            }

            $tokens[] = match ($membership->default_portal) {
                'owner' => 'client',
                'admin' => 'host',
                default => null,
            };
        }

        return array_values(array_unique(array_filter($tokens, fn ($token): bool => is_string($token))));
    }

    /**
     * The public releases meant for this person, newest first, in the shape the
     * API returns. Nothing about visibility or audience is included.
     *
     * @return list<Release>
     */
    public function visibleTo(User $user, ?Organization $organization): array
    {
        $audiences = $this->audiencesFor($user, $organization);

        $visible = array_filter(
            $this->all(),
            fn (array $release): bool => ($release['visibility'] ?? null) === 'public'
                && array_intersect((array) ($release['audience'] ?? []), $audiences) !== [],
        );

        return array_values(array_map(fn (array $release): array => $this->present($release), $visible));
    }

    /**
     * Of the releases this person may read, the ones newer than their marker.
     *
     * @param  list<Release>|null  $visible  When already worked out.
     * @return list<Release>
     */
    public function unseenBy(User $user, ?Organization $organization, ?array $visible = null): array
    {
        $visible ??= $this->visibleTo($user, $organization);
        $marker = $user->last_seen_changelog_id;

        if ($marker === null || $marker === '') {
            return $visible;
        }

        $positions = $this->positions();

        if (array_key_exists($marker, $positions)) {
            $seenAt = $positions[$marker];

            // A smaller position is newer: the registry is newest first.
            return array_values(array_filter(
                $visible,
                fn (array $release): bool => ($positions[$release['id']] ?? PHP_INT_MAX) < $seenAt,
            ));
        }

        // The marker names a release that has since been removed from the
        // registry. Ids start with their date, so anything dated after that
        // is new; without a date to go on, nothing is assumed seen.
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $marker, $match) === 1) {
            return array_values(array_filter(
                $visible,
                fn (array $release): bool => strcmp($release['date'], $match[1]) > 0,
            ));
        }

        return $visible;
    }

    /**
     * Put away what this person has seen, up to and including `$releaseId`
     * (their newest visible release when null).
     *
     * Only ever moves forward: putting away an older release, from a tab
     * opened before the last deploy, never brings a newer one back.
     *
     * Returns false when the id is not a release this person may read.
     */
    public function markSeen(User $user, ?Organization $organization, ?string $releaseId): bool
    {
        $visible = $this->visibleTo($user, $organization);

        if ($releaseId === null) {
            $releaseId = $visible[0]['id'] ?? null;

            // Nothing to put away. Not an error: the person has seen all there is.
            if ($releaseId === null) {
                return true;
            }
        } elseif (! in_array($releaseId, array_column($visible, 'id'), true)) {
            return false;
        }

        $positions = $this->positions();
        $current = $user->last_seen_changelog_id;

        if ($current !== null && array_key_exists($current, $positions) && $positions[$current] <= $positions[$releaseId]) {
            return true;
        }

        $user->forceFill(['last_seen_changelog_id' => $releaseId])->save();

        return true;
    }

    /**
     * Each release's place in the whole registry, newest first.
     *
     * @return array<string, int>
     */
    private function positions(): array
    {
        $positions = [];

        foreach ($this->all() as $index => $release) {
            $positions[$release['id']] ??= $index;
        }

        return $positions;
    }

    /**
     * @param  array<string, mixed>  $release
     * @return Release
     */
    private function present(array $release): array
    {
        $items = [];

        foreach ((array) ($release['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $category = (string) ($item['category'] ?? '');

            $items[] = [
                'category' => in_array($category, self::CATEGORIES, true) ? $category : 'improved',
                'title' => (string) ($item['title'] ?? ''),
                'description' => (string) ($item['description'] ?? ''),
            ];
        }

        return [
            'id' => (string) $release['id'],
            'date' => (string) ($release['date'] ?? ''),
            'title' => (string) ($release['title'] ?? ''),
            'items' => $items,
        ];
    }
}
