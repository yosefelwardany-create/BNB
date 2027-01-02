<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Agents\Services\ConversationPause;
use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Support\Collection;

/** Which guest is meant, and what can be done about their conversation. */
class HomeThreads
{
    public function __construct(private readonly HomeAttention $attention, private readonly ConversationPause $pauses) {}

    /**
     * The conversation named, or the selected one, inside these properties.
     */
    public function find(HomeContext $context, ?string $id): ?Conversation
    {
        $id ??= $context->record(HomeRecord::CONVERSATION)?->id;

        if ($id === null || ! $context->can('messages.view')) {
            return null;
        }

        return Conversation::query()
            ->with(['guest', 'reservation', 'property'])
            ->whereKey($id)
            ->where(fn ($query) => $query
                ->whereIn('property_id', $context->ids())
                ->when($context->scope->isHabitat(), fn ($any) => $any->orWhereNull('property_id')))
            ->first();
    }

    /**
     * Conversations with a guest of this name, in these properties. By the
     * title the inbox shows too: an imported thread may have no guest record.
     *
     * @param  list<string>  $words
     * @return Collection<int, Conversation>
     */
    public function named(HomeContext $context, array $words): Collection
    {
        if ($words === [] || ! $context->can('messages.view')) {
            return collect();
        }

        return Conversation::query()
            ->with(['guest', 'reservation'])
            ->whereIn('property_id', $context->ids())
            ->where('participant_type', 'guest')
            // Every word has to fit: "Maya Torres" is not the other Maya.
            ->where(function ($all) use ($words): void {
                foreach ($words as $word) {
                    $like = addcslashes($word, '%_\\');

                    $all->where(fn ($any) => $any
                        ->where('subject', '~*', '\\m'.preg_quote($word).'\\M')
                        ->orWhereHas('guest', fn ($guest) => $guest->where('first_name', 'ilike', $like)->orWhere('last_name', 'ilike', $like)));
                }
            })
            ->orderByRaw('last_message_at DESC NULLS LAST')
            ->orderByDesc('id')
            ->limit(6)
            ->get();
    }

    /**
     * "Which guest?", with the likely ones to choose from. Asked instead of
     * guessing: the wrong guest is the one mistake this must not make.
     */
    public function which(HomeContext $context, string $then, ?Collection $among = null): HomeAnswer
    {
        $options = $among ?? $this->attention->waiting($context)->take(5);

        if ($options->isEmpty()) {
            $options = Conversation::query()
                ->with(['guest', 'reservation'])
                ->whereIn('property_id', $context->ids())
                ->where('participant_type', 'guest')
                ->inbox()
                ->orderByRaw('last_message_at DESC NULLS LAST')
                ->orderByDesc('id')
                ->limit(5)
                ->get();
        }

        if ($options->isEmpty()) {
            return new HomeAnswer('There is no open guest conversation here.');
        }

        return new HomeAnswer('Which guest do you mean?', [Blocks::choices('Pick the conversation', $options->map(function (Conversation $thread) use ($context, $then): array {
            $property = $context->property($thread->property_id);

            return Blocks::ask(
                $thread->displayTitle().($context->properties->count() > 1 && $property !== null ? ' at '.$property->displayName() : '')
                    .($thread->last_message_at === null ? '' : ', '.Words::until($thread->last_message_at)),
                $then,
                $property === null ? null : collect([$property]),
                new HomeRecord(HomeRecord::CONVERSATION, (string) $thread->getKey(), $thread->displayTitle()),
            );
        })->all())]);
    }

    /**
     * What this person may do about this conversation from here.
     *
     * @return list<array<string, mixed>|null>
     */
    public function buttons(HomeContext $context, Conversation $thread): array
    {
        $ids = array_values(array_filter([$thread->property_id]));
        $may = $context->can('messages.send') && $this->pauses->applies($thread);
        $paused = $may && $this->pauses->isPaused($thread);

        return [
            $may && ! $paused ? Blocks::tool('Pause replies for this guest', 'pause_guest_replies', ['conversation_id' => $thread->getKey()], $ids) : null,
            $paused && $context->can('properties.update') ? Blocks::tool('Resume replies for this guest', 'resume_guest_replies', ['conversation_id' => $thread->getKey()], $ids) : null,
            $thread->needs_human_at !== null ? Blocks::tool('Mark as handled', 'mark_handled', ['conversation_id' => $thread->getKey()], $ids) : null,
            Blocks::link('Open in the inbox', '/inbox?conversation='.$thread->getKey()),
        ];
    }
}
