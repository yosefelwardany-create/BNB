<?php

declare(strict_types=1);

namespace App\Domain\Home\Data;

/**
 * What one request has worked out so far, shared by every narrower view of
 * the same context. Gone when the request is.
 */
final class Notebook
{
    /** @var array<string, mixed> */
    private array $known = [];

    /** @var list<string>|null */
    private ?array $leaned = null;

    /** What lets somebody see a thing, as opposed to the buttons beside it. */
    private const SHOWS = '/\.view$|^inspections\./';

    public function once(string $key, callable $work): mixed
    {
        if (! array_key_exists($key, $this->known)) {
            $this->known[$key] = $work();
        }

        return $this->known[$key];
    }

    public function leaned(string $permission): void
    {
        if ($this->leaned !== null && preg_match(self::SHOWS, explode('|', $permission)[0]) === 1 && ! in_array($permission, $this->leaned, true)) {
            $this->leaned[] = $permission;
        }
    }

    /** @return array{0: mixed, 1: list<string>} */
    public function during(callable $read): array
    {
        $outer = $this->leaned;
        $this->leaned = [];

        try {
            $result = $read();

            return [$result, $this->leaned];
        } finally {
            // What a part leaned on, the whole did.
            $this->leaned = $outer === null ? null : array_values(array_unique([...$outer, ...$this->leaned]));
        }
    }
}
