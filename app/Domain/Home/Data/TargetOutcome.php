<?php

declare(strict_types=1);

namespace App\Domain\Home\Data;

use App\Domain\Home\Models\HomeActionTarget;

/** What happened to one target. */
final readonly class TargetOutcome
{
    /** @param  array<string, mixed>  $result */
    private function __construct(public string $status, public ?string $reason, public array $result = []) {}

    /** @param  array<string, mixed>  $result */
    public static function done(?string $reason = null, array $result = []): self
    {
        return new self(HomeActionTarget::SUCCEEDED, $reason, ['changed' => true] + $result);
    }

    public static function already(string $reason): self
    {
        return new self(HomeActionTarget::SUCCEEDED, $reason, ['changed' => false]);
    }

    /** `$again` is whether the same try could work later; false for something that has moved on. */
    public static function failed(string $reason, bool $again = true): self
    {
        return new self(HomeActionTarget::FAILED, $reason, ['again' => $again]);
    }

    /** @param  array<string, mixed>  $result */
    public static function unconfirmed(string $reason, array $result = []): self
    {
        return new self(HomeActionTarget::UNCONFIRMED, $reason, ['changed' => true, 'again' => false] + $result);
    }
}
