<?php

declare(strict_types=1);

namespace App\Domain\Integrations\DataObjects;

/**
 * What comparing two photos of a room found.
 *
 * `checked` is whether anything looked at them. `comparable` is whether the
 * new photo can be judged at all; anything but `ok` means take it again.
 */
final class AIPhotoVerdict
{
    public const OK = 'ok';

    /** @var list<string> */
    public const COMPARABLE = [
        self::OK, 'different_place', 'different_angle', 'too_dark', 'blurry', 'obstructed', 'not_live',
    ];

    /**
     * @param  list<array{kind: string, severity: string, note: string, fix: string|null, location: string|null}>  $findings
     */
    public function __construct(
        public readonly bool $checked,
        public readonly string $comparable = self::OK,
        public readonly ?string $summary = null,
        public readonly array $findings = [],
        public readonly float $confidence = 0.0,
        public readonly string $provider = '',
        public readonly ?string $model = null,
        public readonly ?string $note = null,
    ) {}

    /** Nobody looked, and why. */
    public static function notChecked(string $provider, string $why, ?string $model = null): self
    {
        return new self(checked: false, provider: $provider, model: $model, note: $why);
    }
}
