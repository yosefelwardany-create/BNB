<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Services\HomeAttention;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Messaging\Models\Conversation;

/** Which guests are waiting for a person, longest first. */
class GuestsWaitingTool extends Looks
{
    public function __construct(private readonly HomeAttention $attention) {}

    public static function key(): string
    {
        return 'guests_waiting';
    }

    public function describe(): string
    {
        return 'Which guests are waiting for a person, and why';
    }

    public function permissions(): array
    {
        return ['messages.view'];
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $waiting = $this->attention->waiting($context);
        $first = $waiting->first();

        return new HomeAnswer(
            $waiting->isEmpty()
                ? 'No guest is waiting for a person.'
                : Words::spelled($waiting->count(), 'guest is', 'guests are').' waiting for a person.',
            [
                ...($waiting->isEmpty() ? [] : [Blocks::records(null, $waiting->take(20)->map(fn (Conversation $thread): array => $this->threadRecord($context, $thread))->values()->all())]),
                Blocks::coverage($context),
            ],
            // With one guest waiting, "this guest" can only be that one.
            record: $waiting->count() === 1 ? new HomeRecord(HomeRecord::CONVERSATION, (string) $first->getKey(), $first->displayTitle()) : null,
            open: $waiting->isNotEmpty(),
        );
    }
}
