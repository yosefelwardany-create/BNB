<?php

declare(strict_types=1);

namespace App\Domain\Integrations\DataObjects;

/**
 * What a model is shown when it is asked what a property's agent should learn.
 *
 * Assembled by the learning review, already scrubbed: guest names, email
 * addresses, phone numbers, booking references and anything that reads like a
 * code or password are replaced before a line of it is put here. Threads are
 * named by a reference (`T1`, `T2`), never by their id, so nothing that leaves
 * the platform points back at a guest.
 *
 * `exchanges` are the useful part of each thread: what the guest asked and how
 * a member of staff answered, with `handed_off` set where the answer came after
 * the agent held or failed — the strongest signal there is that the agent did
 * not know something it should have.
 *
 * An exchange may also carry `agent_draft`: the reply the agent had drafted,
 * when the staff reply is that draft as a person sent it. What they added or
 * corrected is what the agent did not know.
 */
final class AILearningContext
{
    /**
     * @param  list<array{ref: string, handed_off: bool, guest: string, staff: string, agent_draft?: string}>  $exchanges
     * @param  list<array{topic: string, content: string}>  $knowledge
     */
    public function __construct(
        public readonly string $propertyName,
        public readonly array $exchanges,
        public readonly array $knowledge = [],
        public readonly int $maxSuggestions = 10,
    ) {}

    /** @return list<string> */
    public function refs(): array
    {
        return array_values(array_unique(array_map(
            static fn (array $exchange): string => $exchange['ref'],
            $this->exchanges,
        )));
    }
}
