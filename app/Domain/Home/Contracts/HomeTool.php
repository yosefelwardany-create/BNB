<?php

declare(strict_types=1);

namespace App\Domain\Home\Contracts;

/**
 * Something the day's conversation can do, behind a permission.
 */
interface HomeTool
{
    public static function key(): string;

    /** What it does, in a few words, for the help list and for the model that reads wording. */
    public function describe(): string;

    /**
     * Every permission it needs. `a|b` means either.
     *
     * @return list<string>
     */
    public function permissions(): array;

    /**
     * Validation rules for its arguments. Anything not named here is refused.
     *
     * @return array<string, mixed>
     */
    public function arguments(): array;
}
