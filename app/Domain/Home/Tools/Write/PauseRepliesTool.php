<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Write;

use App\Domain\Agents\Services\ConversationPause;
use App\Domain\Home\Data\ActionDraft;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\TargetOutcome;
use App\Domain\Home\Data\ToolCall;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Services\HomeThreads;
use App\Domain\Home\Support\Blocks;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Support\Facades\Gate;

/** "Pause replies for this guest": the agent stops answering one guest. */
class PauseRepliesTool extends OnAConversation
{
    public function __construct(HomeThreads $threads, private readonly ConversationPause $pauses, private readonly AccessControl $access)
    {
        parent::__construct($threads);
    }

    public static function key(): string
    {
        return 'pause_guest_replies';
    }

    public function describe(): string
    {
        return 'Pause the agent’s replies for one guest';
    }

    public function permissions(): array
    {
        return ['messages.view', 'messages.send'];
    }

    public function prepare(HomeContext $context, array $arguments): ActionDraft
    {
        $thread = $this->thread($context, $arguments);
        $guest = $thread->displayTitle();
        $applies = $this->pauses->applies($thread);
        $manual = $thread->agent_paused_at !== null;
        $where = $thread->property?->displayName();

        return new ActionDraft(
            title: 'Pause replies for '.$guest,
            effect: "The agent stops answering {$guest}".($where === null ? '' : " at {$where}").' by itself. Messages still arrive, and a person can still answer. Every other guest is untouched.',
            consequence: HomeAction::SETTING,
            targets: [$this->target(
                $thread,
                match (true) {
                    ! $applies => HomeActionTarget::INELIGIBLE,
                    $manual => HomeActionTarget::ALREADY,
                    default => HomeActionTarget::READY,
                },
                $this->state($manual, $this->words($thread)),
                $this->state(true, 'Paused by you'),
                $applies ? null : 'Only a guest conversation on a property has an agent to pause.',
            )],
            confirmLabel: 'Pause replies',
            arguments: ['conversation_id' => $thread->getKey()],
            body: match (true) {
                ! $applies => 'There is no agent answering this conversation.',
                $manual => "Replies for {$guest} are already paused.",
                default => "This pauses the agent’s replies for {$guest} only.",
            },
        );
    }

    public function current(HomeActionTarget $target, HomeAction $action): mixed
    {
        return $this->threadOf($target)?->agent_paused_at !== null;
    }

    public function run(HomeAction $action, HomeActionTarget $target, User $user): TargetOutcome
    {
        $thread = $this->threadOf($target);

        if ($thread === null || ! Gate::forUser($user)->allows('send', $thread)) {
            return TargetOutcome::failed('That conversation is no longer available to you.', again: false);
        }

        if (! $this->pauses->applies($thread)) {
            return TargetOutcome::failed('Only a guest conversation on a property has an agent to pause.', again: false);
        }

        $this->pauses->pause($thread, $user);

        return $this->pauses->isPaused($thread->refresh())
            ? TargetOutcome::done('Paused. Every other guest is untouched.')
            : TargetOutcome::failed('It was sent, and the conversation still reads as not paused. Look at it in the inbox.');
    }

    public function undo(HomeAction $action): ?ToolCall
    {
        $target = $action->targets->first();
        $thread = $target === null ? null : $this->threadOf($target);

        // Resuming lifts every reason at once. Setting this one back must not
        // also lift a hand-off or a complaint that holds the agent back.
        return $thread?->agent_paused_at !== null && count($this->pauses->reasons($thread)) === 1
            && $action->user !== null && $this->access->allows($action->user, 'properties.update', $action->organization_id)
            ? new ToolCall(ResumeRepliesTool::key(), ['conversation_id' => $target->record_id])
            : null;
    }

    public function after(HomeAction $action): array
    {
        $target = $action->targets->first();
        $thread = $target === null ? null : $this->threadOf($target);

        if ($thread === null) {
            return [];
        }

        $paused = $this->pauses->isPaused($thread);
        $may = $paused && $thread->property_id !== null && $this->access->allows($action->user, 'properties.update', $action->organization_id);

        return array_values(array_filter([
            Blocks::notice('Now: '.lcfirst($this->words($thread)).'.', $paused ? 'warning' : 'good'),
            $may ? Blocks::buttons([Blocks::tool('Resume replies for this guest', ResumeRepliesTool::key(), ['conversation_id' => $thread->getKey()], [$thread->property_id])]) : null,
            $paused && ! $may ? Blocks::notice('Letting the agent answer again needs permission to manage this property’s agent.') : null,
        ]));
    }

    private function words(Conversation $thread): string
    {
        $reasons = $this->pauses->reasons($thread);

        return $reasons === [] ? 'The agent may answer this guest' : 'The agent is paused for this guest ('.$reasons[0]['label'].')';
    }
}
