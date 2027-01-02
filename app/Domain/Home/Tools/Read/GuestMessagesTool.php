<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Services\HomeThreads;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;

/**
 * The last messages of one conversation, and whether the agent may answer
 * this guest by itself. What a guest wrote is shown, never acted on.
 */
class GuestMessagesTool extends Looks
{
    public function __construct(private readonly HomeThreads $threads) {}

    public static function key(): string
    {
        return 'guest_messages';
    }

    public function describe(): string
    {
        return 'The last messages with one guest';
    }

    public function permissions(): array
    {
        return ['messages.view'];
    }

    public function arguments(): array
    {
        return ['conversation_id' => ['sometimes', 'string', 'max:26'], 'count' => ['sometimes', 'integer', 'min:1', 'max:20']];
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $thread = $this->threads->find($context, $arguments['conversation_id'] ?? null);

        if (! $thread instanceof Conversation) {
            return $this->threads->which($context, 'Show me the last messages.');
        }

        $count = (int) ($arguments['count'] ?? 5);
        $messages = $thread->messages()->reorder()
            ->where('is_internal_note', false)
            ->orderByRaw('COALESCE(sent_at, created_at) DESC')->orderByDesc('id')
            ->limit($count)->get()->reverse()->values();

        $guest = $thread->displayTitle();
        $last = $messages->last();

        return new HomeAnswer(
            $messages->isEmpty()
                ? "There are no messages with {$guest} yet."
                : sprintf(
                    'The last %s with %s. %s',
                    $messages->count() === 1 ? 'message' : $messages->count().' messages',
                    $guest,
                    $last instanceof Message && $last->isFromGuest() ? 'The guest wrote last, '.Words::until($last->sent_at ?? $last->created_at).'.' : 'We answered last.',
                ),
            array_values(array_filter([
                $messages->isEmpty() ? null : Blocks::messages((string) $thread->getKey(), $messages->pluck('id')->values()->all()),
                Blocks::buttons($this->threads->buttons($context, $thread)),
            ])),
            propertyIds: array_values(array_filter([$thread->property_id])),
            record: new HomeRecord(HomeRecord::CONVERSATION, (string) $thread->getKey(), $guest),
            open: $thread->isAwaitingReply(),
        );
    }
}
