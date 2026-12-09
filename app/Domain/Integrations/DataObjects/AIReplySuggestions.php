<?php

declare(strict_types=1);

namespace App\Domain\Integrations\DataObjects;

/**
 * Several replies a person may choose between, and whether a model wrote them.
 *
 * The replies are whatever came back, unchecked: how many there are, whether
 * two say the same thing and whether any is empty are the caller's to judge,
 * because a schema is a promise made by the thing being checked.
 */
final class AIReplySuggestions
{
    /**
     * @param  list<string>  $replies
     */
    public function __construct(
        public readonly array $replies,
        public readonly string $provider,
        public readonly bool $usedModel,
        public readonly ?string $model = null,
    ) {}
}
