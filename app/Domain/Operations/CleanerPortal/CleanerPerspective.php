<?php

declare(strict_types=1);

namespace App\Domain\Operations\CleanerPortal;

use App\Domain\Users\Models\User;

/**
 * Whose eyes the portal looks through.
 *
 * A cleaner's own (no preview), another cleaner's for a host checking what
 * they see (`preview` set, `cleaner` that cleaner), or a made-up sample
 * cleaner (`cleaner` null). The scope is always the cleaner's own work: their
 * clean, or a crew's they are in, and within `propertyIds` when either the
 * cleaner or the host previewing them is limited to some properties.
 */
final class CleanerPerspective
{
    public const CLEANER = 'cleaner';

    public const SAMPLE = 'sample';

    /**
     * @param  list<string>  $teamIds
     * @param  list<string>|null  $propertyIds  Null: no property limit.
     */
    private function __construct(
        public readonly ?User $cleaner,
        public readonly ?string $preview,
        public readonly array $teamIds = [],
        public readonly ?array $propertyIds = null,
        public readonly ?User $viewer = null,
    ) {}

    /**
     * @param  list<string>  $teamIds
     * @param  list<string>|null  $propertyIds
     */
    public static function own(User $cleaner, array $teamIds, ?array $propertyIds): self
    {
        return new self($cleaner, null, $teamIds, $propertyIds, $cleaner);
    }

    /**
     * @param  list<string>  $teamIds
     * @param  list<string>|null  $propertyIds
     */
    public static function previewOf(User $cleaner, User $host, array $teamIds, ?array $propertyIds): self
    {
        return new self($cleaner, self::CLEANER, $teamIds, $propertyIds, $host);
    }

    public static function sample(User $host): self
    {
        return new self(null, self::SAMPLE, [], [], $host);
    }

    public function isPreview(): bool
    {
        return $this->preview !== null;
    }

    public function isSample(): bool
    {
        return $this->preview === self::SAMPLE;
    }

    /** @return array{id: string|null, name: string, first_name: string} */
    public function describeCleaner(): array
    {
        if ($this->cleaner === null) {
            return ['id' => null, 'name' => 'Sample cleaner', 'first_name' => 'Sam'];
        }

        return [
            'id' => (string) $this->cleaner->getKey(),
            'name' => $this->cleaner->fullName(),
            'first_name' => (string) ($this->cleaner->first_name ?: $this->cleaner->fullName()),
        ];
    }

    /** @return array{kind: string, name: string}|null */
    public function describePreview(): ?array
    {
        return match ($this->preview) {
            null => null,
            self::SAMPLE => ['kind' => self::SAMPLE, 'name' => 'a sample cleaner'],
            default => ['kind' => self::CLEANER, 'name' => $this->describeCleaner()['name']],
        };
    }
}
