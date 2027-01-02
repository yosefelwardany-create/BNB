<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Write;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Agents\Services\AgentRoster;
use App\Domain\Agents\Services\ConversationPause;
use App\Domain\Home\Data\ActionDraft;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\TargetOutcome;
use App\Domain\Home\Data\ToolCall;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Services\HomeThreads;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Users\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Let the agent answer one guest again. Everything that holds it now is
 * named first, because all of it is lifted at once.
 */
class ResumeRepliesTool extends OnAConversation
{
    public function __construct(HomeThreads $threads, private readonly ConversationPause $pauses)
    {
        parent::__construct($threads);
    }

    public static function key(): string
    {
        return 'resume_guest_replies';
    }

    public function describe(): string
    {
        return 'Let the agent answer one guest again';
    }

    public function permissions(): array
    {
        return ['messages.view', 'messages.send', 'properties.update'];
    }

    public function prepare(HomeContext $context, array $arguments): ActionDraft
    {
        $thread = $this->thread($context, $arguments);
        $guest = $thread->displayTitle();
        $applies = $this->pauses->applies($thread);
        $reasons = $this->pauses->reasons($thread);
        $labels = array_column($reasons, 'label');
        $alone = $applies && AgentRoster::repliesOnItsOwn(AgentBrief::fromSettings($thread->property->settings));

        return new ActionDraft(
            title: 'Resume replies for '.$guest,
            effect: match (true) {
                $reasons === [] => 'There is nothing to resume.',
                $alone => "The agent may answer {$guest} by itself again, starting with the guest’s next message. This lifts: ".Words::list($labels, 6).'. Every other guest is untouched.',
                default => 'This lifts: '.Words::list($labels, 6).". The agent at {$thread->property?->displayName()} does not send replies by itself, so it goes back to drafting them for a person.",
            },
            consequence: HomeAction::SETTING,
            targets: [$this->target(
                $thread,
                match (true) {
                    ! $applies => HomeActionTarget::INELIGIBLE,
                    $reasons === [] => HomeActionTarget::ALREADY,
                    default => HomeActionTarget::READY,
                },
                // The reasons themselves: a new one since the preview is one
                // nobody has read, and must not be lifted with the others.
                $this->state($this->held($reasons), $reasons === [] ? 'Not paused' : 'Paused: '.Words::list($labels, 6)),
                $this->state([], 'The agent may answer'),
                $applies ? null : 'Only a guest conversation on a property has an agent to resume.',
            )],
            confirmLabel: 'Resume replies',
            arguments: ['conversation_id' => $thread->getKey()],
            body: $reasons === [] ? "Replies for {$guest} are not paused." : "This lets the agent answer {$guest} again.",
        );
    }

    public function current(HomeActionTarget $target, HomeAction $action): mixed
    {
        $thread = $this->threadOf($target);

        return $thread === null ? null : $this->held($this->pauses->reasons($thread));
    }

    public function run(HomeAction $action, HomeActionTarget $target, User $user): TargetOutcome
    {
        $thread = $this->threadOf($target);

        if ($thread === null || $thread->property === null || ! Gate::forUser($user)->allows('send', $thread) || ! Gate::forUser($user)->allows('update', $thread->property)) {
            return TargetOutcome::failed('That conversation is no longer available to you.', again: false);
        }

        $this->pauses->resume($thread, $user);

        return $this->pauses->isPaused($thread->refresh())
            ? TargetOutcome::failed('It was sent, and the conversation still reads as paused. Look at it in the inbox.')
            : TargetOutcome::done('The agent may answer this guest again.');
    }

    public function undo(HomeAction $action): ?ToolCall
    {
        $target = $action->targets->first();

        return $target !== null && $this->current($target, $action) === []
            ? new ToolCall(PauseRepliesTool::key(), ['conversation_id' => $target->record_id])
            : null;
    }

    public function undoNote(HomeAction $action): ?string
    {
        return 'Undo pauses this guest again by hand. A reply already sent stays sent.';
    }

    public function after(HomeAction $action): array
    {
        $target = $action->targets->first();
        $thread = $target === null ? null : $this->threadOf($target);

        if ($thread === null) {
            return [];
        }

        return $this->pauses->isPaused($thread)
            ? [Blocks::notice('Now: the agent is paused for this guest again.', 'warning')]
            : [
                Blocks::notice('Now: the agent may answer this guest.', 'good'),
                Blocks::buttons([Blocks::tool('Pause replies for this guest', PauseRepliesTool::key(), ['conversation_id' => $thread->getKey()], array_values(array_filter([$thread->property_id])))]),
            ];
    }

    /**
     * @param  list<array<string, mixed>>  $reasons
     * @return list<string>
     */
    private function held(array $reasons): array
    {
        return array_map(static fn (array $reason): string => $reason['key'].'@'.($reason['since'] ?? ''), $reasons);
    }
}
