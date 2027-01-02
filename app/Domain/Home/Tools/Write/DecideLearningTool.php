<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Write;

use App\Domain\Agents\Exceptions\LearningConflictException;
use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Agents\Services\LearningProposals;
use App\Domain\Home\Data\ActionDraft;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\TargetDraft;
use App\Domain\Home\Data\TargetOutcome;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Services\HomeAttention;
use App\Domain\Home\Support\AgentNames;
use App\Domain\Users\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Let an agent remember something, or not. What it learns stays at its property. */
class DecideLearningTool extends Changes
{
    public function __construct(private readonly LearningProposals $proposals, private readonly HomeAttention $attention) {}

    public static function key(): string
    {
        return 'decide_learning';
    }

    public function describe(): string
    {
        return 'Approve or reject what an agent suggests learning';
    }

    public function permissions(): array
    {
        return ['agents.manage'];
    }

    public function arguments(): array
    {
        return ['proposal_id' => ['required', 'string', 'max:26'], 'decision' => ['required', Rule::in(['approve', 'reject'])]];
    }

    public function prepare(HomeContext $context, array $arguments): ActionDraft
    {
        $proposal = $this->attention->proposals($context)->firstWhere('id', $arguments['proposal_id']);

        if (! $proposal instanceof AgentLearningProposal) {
            $this->refuse('That suggestion is no longer waiting for a decision.');
        }

        $approve = $arguments['decision'] === 'approve';
        $property = $context->property($proposal->property_id);
        $agent = AgentNames::speaker($property);

        return new ActionDraft(
            title: ($approve ? 'Learn: ' : 'Do not learn: ').Str::limit((string) ($proposal->topic ?? 'a suggestion'), 120),
            effect: $approve
                ? "{$agent} remembers this at {$property?->displayName()} only: “".Str::limit((string) $proposal->proposed_content, 600).'” It is kept for your team, and guests are not told it.'
                : "{$agent} does not remember it. What it knows stays as it is.",
            consequence: HomeAction::RECORD,
            targets: [new TargetDraft(
                $property,
                HomeActionTarget::READY,
                $this->state('open', $proposal->current_content === null ? 'Not known yet' : Str::limit((string) $proposal->current_content, 300)),
                $this->state($arguments['decision'], $approve ? Str::limit((string) $proposal->proposed_content, 300) : 'Not learned'),
                null,
                'learning',
                (string) $proposal->getKey(),
                Str::limit((string) ($proposal->topic ?? 'A suggestion'), 200),
            )],
            confirmLabel: $approve ? 'Let it learn this' : 'Reject it',
            arguments: $arguments,
        );
    }

    public function current(HomeActionTarget $target, HomeAction $action): mixed
    {
        return AgentLearningProposal::query()->whereKey($target->record_id)->open()->exists() ? 'open' : 'decided';
    }

    public function run(HomeAction $action, HomeActionTarget $target, User $user): TargetOutcome
    {
        $proposal = AgentLearningProposal::query()->with('property')->where('property_id', $target->property_id)->findOrFail($target->record_id);

        if (! Gate::forUser($user)->allows('view', $proposal->property)) {
            return TargetOutcome::failed('That property is no longer available to you.', again: false);
        }

        try {
            $action->arguments['decision'] === 'approve' ? $this->proposals->approve($proposal, $user) : $this->proposals->reject($proposal, $user);
        } catch (LearningConflictException $e) {
            return TargetOutcome::failed($e->getMessage(), again: false);
        }

        return TargetOutcome::done();
    }

    public function undoNote(HomeAction $action): ?string
    {
        return 'What an agent knows can be changed or removed on its own page.';
    }
}
