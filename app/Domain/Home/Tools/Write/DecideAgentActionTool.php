<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Write;

use App\Domain\Agents\Enums\AgentCapability;
use App\Domain\Agents\Exceptions\AgentNotConfiguredException;
use App\Domain\Agents\Models\AgentAction;
use App\Domain\Agents\Services\AgentActions;
use App\Domain\Home\Data\ActionDraft;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\TargetDraft;
use App\Domain\Home\Data\TargetOutcome;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Services\HomeAttention;
use App\Domain\Home\Services\HomeThreads;
use App\Domain\Home\Support\AgentNames;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Say yes or no to what an agent asked to do. */
class DecideAgentActionTool extends Changes
{
    /** These reach a guest, or the public, in words. */
    private const SPEAKS = [AgentCapability::SendMessage, AgentCapability::ReplyToReview];

    public function __construct(
        private readonly AgentActions $actions,
        private readonly HomeAttention $attention,
        private readonly AccessControl $access,
        private readonly HomeThreads $threads,
    ) {}

    public static function key(): string
    {
        return 'decide_agent_action';
    }

    public function describe(): string
    {
        return 'Approve or reject what an agent asks to do';
    }

    public function permissions(): array
    {
        return ['properties.update'];
    }

    public function arguments(): array
    {
        return ['agent_action_id' => ['required', 'string', 'max:26'], 'decision' => ['required', Rule::in(['approve', 'reject'])]];
    }

    public function prepare(HomeContext $context, array $arguments): ActionDraft
    {
        $asked = $this->attention->openActions($context)->firstWhere('id', $arguments['agent_action_id']);

        if (! $asked instanceof AgentAction) {
            $this->refuse('That is no longer waiting for a decision.');
        }

        $asked->loadMissing(['conversation.guest']);
        $approve = $arguments['decision'] === 'approve';

        if ($approve && $asked->conversation !== null && $this->threads->isHistory($asked->conversation)) {
            $this->refuse('That conversation was imported from before Habitat went live here, so it is only kept to read. Answer the guest on the channel.');
        }

        $property = $context->property($asked->property_id);
        $what = $asked->capability->label();
        $may = $context->can($asked->capability->permission());
        $speaks = $approve && in_array($asked->capability, self::SPEAKS, true);
        $guest = $asked->capability === AgentCapability::SendMessage;
        $body = trim((string) ($asked->arguments['body'] ?? $asked->arguments['reply'] ?? ''));

        return new ActionDraft(
            title: ($approve ? 'Approve: ' : 'Reject: ').$what,
            effect: match (true) {
                ! $approve => 'The agent does not do it. Nothing else changes.',
                $guest => AgentNames::speaker($property).' sends exactly this message to the guest. It cannot be taken back.',
                $speaks => AgentNames::speaker($property).' posts exactly this reply in public. It cannot be taken back.',
                default => AgentNames::speaker($property).' does this once, at '.$property?->displayName().': '.$asked->summary,
            },
            consequence: match (true) {
                $approve && $guest => HomeAction::GUEST_MESSAGE,
                $speaks || ($approve && $asked->capability->isLivePropertyWrite()) => HomeAction::CHANNEL,
                default => HomeAction::RECORD,
            },
            targets: [new TargetDraft(
                $property,
                $may ? HomeActionTarget::READY : HomeActionTarget::UNAVAILABLE,
                $this->state($asked->status, 'Waiting for a decision'),
                $this->state($arguments['decision'], $approve ? 'Approved' : 'Rejected'),
                $may ? null : 'Deciding this needs the permission “'.$asked->capability->permission().'”.',
                'agent_action',
                (string) $asked->getKey(),
                $what,
            )],
            confirmLabel: match (true) {
                ! $approve => 'Reject it',
                $guest => 'Approve and send',
                default => 'Approve it',
            },
            arguments: $arguments,
            body: $asked->summary,
            messagePreview: $speaks && $body !== '' ? ['to' => $guest ? ($asked->conversation?->displayTitle() ?? 'The guest') : 'Everybody who reads the review', 'via' => $guest ? 'the guest’s own conversation' : 'the review', 'body' => $body] : null,
        );
    }

    public function current(HomeActionTarget $target, HomeAction $action): mixed
    {
        $asked = AgentAction::query()->find($target->record_id);

        return $asked === null || ($asked->status === AgentAction::STATUS_PROPOSED && ! $asked->isOpen()) ? AgentAction::STATUS_EXPIRED : $asked->status;
    }

    public function run(HomeAction $action, HomeActionTarget $target, User $user): TargetOutcome
    {
        $asked = AgentAction::query()->with(['property', 'conversation'])->where('property_id', $target->property_id)->findOrFail($target->record_id);

        if (! Gate::forUser($user)->allows('update', $asked->property) || ! $this->access->allows($user, $asked->capability->permission(), $asked->organization_id)) {
            return TargetOutcome::failed('You are not allowed to decide this.', again: false);
        }

        try {
            $done = $action->arguments['decision'] === 'approve'
                ? $this->actions->approve($asked, $user)
                : $this->actions->reject($asked, $user);
        } catch (AgentNotConfiguredException $e) {
            return TargetOutcome::failed($e->getMessage(), again: false);
        }

        return match ($done->status) {
            AgentAction::STATUS_EXECUTED => TargetOutcome::done($done->capability === AgentCapability::SendMessage ? 'Handed to the conversation. Its delivery shows in the inbox.' : 'Done.'),
            AgentAction::STATUS_REJECTED => TargetOutcome::done('Rejected.'),
            AgentAction::STATUS_APPROVED => TargetOutcome::unconfirmed((string) ($done->outcome ?? 'Approved and queued. It is not confirmed yet.')),
            default => TargetOutcome::failed((string) ($done->outcome ?? 'It did not go through.'), again: false),
        };
    }

    public function undoNote(HomeAction $action): ?string
    {
        return 'A decision cannot be taken back from here.';
    }
}
