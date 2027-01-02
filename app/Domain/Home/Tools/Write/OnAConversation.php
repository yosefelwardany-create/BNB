<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Write;

use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Data\TargetDraft;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Services\HomeThreads;
use App\Domain\Messaging\Models\Conversation;

/** A change about one guest's conversation, and only that one. */
abstract class OnAConversation extends Changes
{
    public function __construct(protected readonly HomeThreads $threads) {}

    public function arguments(): array
    {
        return ['conversation_id' => ['sometimes', 'string', 'max:26']];
    }

    /** @param  array<string, mixed>  $arguments */
    protected function thread(HomeContext $context, array $arguments): Conversation
    {
        return $this->threads->find($context, $arguments['conversation_id'] ?? null)
            ?? $this->refuse('That conversation is not available to you here. Pick the guest again.');
    }

    protected function threadOf(HomeActionTarget $target): ?Conversation
    {
        return $target->record_id === null ? null : Conversation::query()->with(['guest', 'property', 'reservation'])->find($target->record_id);
    }

    /**
     * @param  array{value: mixed, label: string|null}|null  $before
     * @param  array{value: mixed, label: string|null}|null  $after
     */
    protected function target(Conversation $thread, string $status, ?array $before = null, ?array $after = null, ?string $reason = null): TargetDraft
    {
        return new TargetDraft(
            property: $thread->property,
            status: $status,
            before: $before,
            after: $after,
            reason: $reason,
            recordType: HomeRecord::CONVERSATION,
            recordId: (string) $thread->getKey(),
            recordLabel: $thread->displayTitle(),
        );
    }
}
