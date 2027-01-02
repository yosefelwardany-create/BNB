<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Write;

use App\Domain\Home\Data\ActionDraft;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\TargetOutcome;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Services\HomeThreads;
use App\Domain\Messaging\Services\Handoffs;
use App\Domain\Users\Models\User;
use Illuminate\Support\Facades\Gate;

/** A person has dealt with what the agent handed over. */
class MarkHandledTool extends OnAConversation
{
    public function __construct(HomeThreads $threads, private readonly Handoffs $handoffs)
    {
        parent::__construct($threads);
    }

    public static function key(): string
    {
        return 'mark_handled';
    }

    public function describe(): string
    {
        return 'Mark a conversation the agent handed over as handled';
    }

    public function permissions(): array
    {
        return ['messages.view'];
    }

    public function prepare(HomeContext $context, array $arguments): ActionDraft
    {
        $thread = $this->thread($context, $arguments);
        $guest = $thread->displayTitle();
        $waits = $thread->needs_human_at !== null;
        $unanswered = $waits && $thread->isAwaitingReply();

        return new ActionDraft(
            title: 'Mark '.$guest.' as handled',
            effect: 'Takes the hand-off off this conversation. Nothing is sent to the guest.'.($unanswered ? ' The guest’s last message has not been answered.' : ''),
            consequence: HomeAction::RECORD,
            targets: [$this->target(
                $thread,
                $waits ? HomeActionTarget::READY : HomeActionTarget::ALREADY,
                $this->state($thread->needs_human_at?->toIso8601String(), $waits ? 'Waiting for a person' : 'Nobody is waited for'),
                $this->state(null, 'Handled'),
            )],
            confirmLabel: 'Mark as handled',
            arguments: ['conversation_id' => $thread->getKey()],
            body: $waits ? null : 'This conversation is not waiting for a person.',
            acknowledge: $unanswered ? 'This guest’s last message has no answer yet. Mark it as handled anyway.' : null,
        );
    }

    public function current(HomeActionTarget $target, HomeAction $action): mixed
    {
        return $this->threadOf($target)?->needs_human_at?->toIso8601String();
    }

    public function run(HomeAction $action, HomeActionTarget $target, User $user): TargetOutcome
    {
        $thread = $this->threadOf($target);

        if ($thread === null || ! Gate::forUser($user)->allows('manage', $thread)) {
            return TargetOutcome::failed('That conversation is no longer available to you.', again: false);
        }

        $this->handoffs->clear($thread);

        // Handing back a hand-off is not an answer: the inbox keeps an
        // unanswered guest in its queue, and so does the room.
        return TargetOutcome::done('Nothing was sent to the guest.'.($thread->refresh()->isAwaitingReply()
            ? ' Their last message still has no answer, so they stay on the list of guests waiting until somebody writes.'
            : ''));
    }

    public function undoNote(HomeAction $action): ?string
    {
        return 'A hand-off is made by the agent, so it cannot be put back from here.';
    }
}
