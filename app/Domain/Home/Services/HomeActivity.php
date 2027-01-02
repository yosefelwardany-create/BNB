<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Agents\Models\AgentAsk;
use App\Domain\Agents\Models\AgentLearningRun;
use App\Domain\Agents\Models\ReplySuggestion;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Models\HomeEntry;
use App\Domain\Messaging\Models\AttachmentReading;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Operations\Models\PhotoShot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What each agent is doing at this moment, from the records that work leaves
 * while it runs.
 *
 * An agent is never shown busy for show: no row, no typing. A row that started
 * too long ago belongs to a worker that died, so it is not shown either.
 */
class HomeActivity
{
    /** Nothing an agent does takes longer than this. */
    public const MINUTES = 5;

    /**
     * @return Collection<string, array{activity: string, label: string, since: string}> By property id.
     */
    public function for(HomeContext $context): Collection
    {
        $ids = $context->ids();
        $fresh = CarbonImmutable::now()->subMinutes(self::MINUTES);

        if ($ids === []) {
            return collect();
        }

        // Which guest it is about is told only to somebody who reads the inbox.
        $named = $context->can('messages.view');

        /** @var Collection<string, array{activity: string, label: string, since: string}> $now */
        $now = collect();
        $add = function (?string $propertyId, string $activity, string $label, mixed $since) use ($now): void {
            if ($propertyId !== null && ! $now->has($propertyId)) {
                $now->put($propertyId, ['activity' => $activity, 'label' => $label, 'since' => CarbonImmutable::parse($since)->toIso8601String()]);
            }
        };

        // In this order: what reaches a guest soonest is what it is "doing".
        Message::query()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->whereIn('conversations.property_id', $ids)
            ->whereIn('messages.metadata->automatic_reply->status', ['processing', 'sending'])
            ->where('messages.updated_at', '>=', $fresh)
            ->select('messages.*')
            ->with('conversation.guest')
            ->get()
            ->each(fn (Message $message) => $add(
                $message->conversation->property_id,
                'typing',
                $named ? 'Writing to '.$message->conversation->displayTitle() : 'Writing to a guest',
                $message->metadata['automatic_reply']['started_at'] ?? $message->updated_at,
            ));

        PhotoShot::query()
            ->with('check')
            ->where('status', PhotoShot::CHECKING)
            ->where('checking_at', '>=', CarbonImmutable::now()->subMinutes(PhotoShot::STALE_MINUTES))
            ->whereHas('check', fn ($query) => $query->whereIn('property_id', $ids))
            ->get()
            ->each(fn (PhotoShot $shot) => $add($shot->check->property_id, 'reviewing_photo', 'Comparing a photo with its reference', $shot->checking_at));

        AttachmentReading::query()
            ->where('status', AttachmentReading::STATUS_PENDING)
            ->where('started_at', '>=', $fresh)
            ->whereIn('conversation_id', Conversation::query()->whereIn('property_id', $ids)->select('id'))
            ->get()
            ->pipe(function (Collection $readings) use ($add): void {
                $places = Conversation::query()->whereIn('id', $readings->pluck('conversation_id'))->pluck('property_id', 'id');
                $readings->each(fn (AttachmentReading $reading) => $add($places[$reading->conversation_id] ?? null, 'reading', 'Looking at a file from a conversation', $reading->started_at));
            });

        HomeEntry::query()
            ->whereIn('property_id', $ids)
            ->where('user_id', $context->user->getKey())
            ->where('status', HomeEntry::PENDING)
            ->where('created_at', '>=', $fresh)
            ->get()
            ->each(fn (HomeEntry $entry) => $add($entry->property_id, 'thinking', 'Working on your question', $entry->created_at));

        ReplySuggestion::query()
            ->whereIn('property_id', $ids)
            ->where('status', ReplySuggestion::STATUS_PENDING)
            ->where('created_at', '>=', $fresh)
            ->get()
            ->each(fn (ReplySuggestion $suggestion) => $add($suggestion->property_id, 'thinking', 'Drafting replies for a person', $suggestion->created_at));

        AgentAsk::query()
            ->pending()
            ->whereIn('property_id', $ids)
            ->where('created_at', '>=', $fresh)
            ->get()
            ->each(fn (AgentAsk $ask) => $add($ask->property_id, 'thinking', 'Answering a question from the team', $ask->created_at));

        AgentLearningRun::query()
            ->whereIn('property_id', $ids)
            ->where('status', AgentLearningRun::STATUS_RUNNING)
            ->where('created_at', '>=', CarbonImmutable::now()->subMinutes(15))
            ->get()
            ->each(fn (AgentLearningRun $run) => $add($run->property_id, 'learning', 'Reading finished conversations', $run->created_at));

        return $now;
    }
}
