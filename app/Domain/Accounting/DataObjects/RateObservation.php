<?php

declare(strict_types=1);

namespace App\Domain\Accounting\DataObjects;

use Carbon\CarbonImmutable;

/**
 * A rate together with where it came from and the day it applies to.
 *
 * What a screen needs to label a converted figure honestly: "≈ US$91 at
 * 0.7312 (8 Dec 2026)" is only true if the 0.7312 and the 8 December are the
 * same row's.
 */
final readonly class RateObservation
{
    public function __construct(
        public string $from,
        public string $to,
        public float $rate,
        public ?CarbonImmutable $date,
        public string $source,
        /** True when the stored row is the other direction and this is its reciprocal. */
        public bool $inverted = false,
        /** True when it is an account's own typed rate rather than a stored one. */
        public bool $manual = false,
    ) {}

    /** The rate as a decimal string, to ten places, without trailing zeros. */
    public function rateString(): string
    {
        $text = rtrim(rtrim(sprintf('%.10F', $this->rate), '0'), '.');

        return $text === '' ? '0' : $text;
    }
}
