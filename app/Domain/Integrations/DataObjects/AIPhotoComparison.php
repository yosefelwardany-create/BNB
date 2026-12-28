<?php

declare(strict_types=1);

namespace App\Domain\Integrations\DataObjects;

/**
 * Two photos of one place from one angle, and what to look for.
 *
 * `purpose` is the question: a finished clean is judged against the standard,
 * a checkout is compared with how the place looked before the guest and only
 * for damage and missing things.
 */
final class AIPhotoComparison
{
    public const CLEANING = 'cleaning';

    public const CHECKOUT = 'checkout';

    /**
     * @param  string  $before  JPEG bytes: the standard, or the last accepted photo
     * @param  string  $now  JPEG bytes: the photo just taken
     * @param  list<string>  $known  damage already recorded here, or judged acceptable: not news
     */
    public function __construct(
        public readonly string $purpose,
        public readonly string $before,
        public readonly string $now,
        public readonly string $room,
        public readonly string $angle,
        public readonly ?string $lookFor = null,
        public readonly array $known = [],
    ) {}
}
