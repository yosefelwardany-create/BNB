<?php

declare(strict_types=1);

namespace App\Domain\Accounting\DataObjects;

/**
 * What one account's fetch did: the rates it recorded, the ones it left alone
 * and why, and what went wrong.
 */
final readonly class RateFetchOutcome
{
    /**
     * @param  list<array{from: string, to: string, rate: string, rate_date: string}>  $recorded
     * @param  list<string>  $kept  rates already stored for that day that the fetch did not replace
     * @param  list<string>  $errors
     */
    public function __construct(
        public string $source,
        public array $recorded = [],
        public array $kept = [],
        public array $errors = [],
        /** Why nothing was asked of any source, when nothing was. */
        public ?string $skipped = null,
    ) {}

    public static function skipped(string $source, string $reason): self
    {
        return new self($source, skipped: $reason);
    }

    public function failed(): bool
    {
        return $this->errors !== [];
    }

    /** One line for the command's output and the screen's notice. */
    public function summary(): string
    {
        if ($this->skipped !== null) {
            return $this->skipped;
        }

        $parts = [sprintf('%d rate(s) recorded', count($this->recorded))];

        if ($this->kept !== []) {
            $parts[] = sprintf('%d left as they were', count($this->kept));
        }

        if ($this->errors !== []) {
            $parts[] = sprintf('%d could not be fetched', count($this->errors));
        }

        return implode(', ', $parts).'.';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'summary' => $this->summary(),
            'recorded' => $this->recorded,
            'kept' => $this->kept,
            'errors' => $this->errors,
            'skipped' => $this->skipped,
        ];
    }
}
