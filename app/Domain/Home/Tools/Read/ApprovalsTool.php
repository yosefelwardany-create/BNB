<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Agents\Models\AgentAction;
use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Services\HomeAttention;
use App\Domain\Home\Services\HomeStays;
use App\Domain\Home\Support\AgentNames;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Reservations\Services\ChangeRequests;
use App\Domain\Reservations\Services\ChangeRequestSummary;
use Illuminate\Support\Str;

/**
 * Everything waiting for a yes or a no: booking changes, what agents ask to
 * do, and what they suggest learning. Each stays a person's decision; the
 * buttons make a preview and run nothing.
 */
class ApprovalsTool extends Looks
{
    public function __construct(private readonly HomeAttention $attention, private readonly ChangeRequests $changes) {}

    public static function key(): string
    {
        return 'approvals';
    }

    public function describe(): string
    {
        return 'What waits for your approval: booking changes, agent requests and learning suggestions';
    }

    public function permissions(): array
    {
        return ['properties.view'];
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $changes = $this->attention->pendingChanges($context);
        $actions = $this->attention->openActions($context);
        $learning = $this->attention->proposals($context);
        $total = $changes->count() + $actions->count() + $learning->count();

        $counts = array_values(array_filter([
            $changes->isEmpty() ? null : Words::count($changes->count(), 'booking change'),
            $actions->isEmpty() ? null : Words::count($actions->count(), 'agent request'),
            $learning->isEmpty() ? null : Words::count($learning->count(), 'learning suggestion'),
        ]));

        return new HomeAnswer(
            $total === 0 ? 'Nothing is waiting for your approval.' : ucfirst(Words::list($counts)).' '.($total === 1 ? 'is' : 'are').' waiting for a decision.',
            array_values(array_filter([
                $changes->isEmpty() ? null : Blocks::records('Booking changes', $changes->take(15)->map(fn (ReservationAlterationRequest $request): array => $this->change($context, $request))->values()->all()),
                $actions->isEmpty() ? null : Blocks::records('Agents ask to', $actions->take(15)->map(fn (AgentAction $action): array => $this->action($context, $action))->values()->all()),
                $learning->isEmpty() ? null : Blocks::records('Suggestions to learn', $learning->take(15)->map(fn (AgentLearningProposal $proposal): array => $this->proposal($context, $proposal))->values()->all()),
                Blocks::coverage($context, $context->can('reservations.view') ? [] : [['name' => 'Booking changes', 'why' => 'You do not have access to bookings.']]),
            ])),
            open: $total > 0,
        );
    }

    /** @return array<string, mixed> */
    private function change(HomeContext $context, ReservationAlterationRequest $request): array
    {
        $route = $this->changes->route($request);
        $ids = [$request->reservation->property_id];
        $may = $context->can('reservations.update') && ($request->conversation_id === null || $context->can('messages.send'));
        $decide = fn (string $label, string $decision): array => Blocks::tool($label, 'decide_change_request', ['change_request_id' => $request->getKey(), 'decision' => $decision], $ids);

        return Blocks::record(
            title: HomeStays::guest($request->reservation),
            subtitle: ChangeRequestSummary::line($request),
            meta: $this->line($this->place($context, $request->reservation->property_id), $route['unsupported']),
            tone: 'warning',
            propertyId: $request->reservation->property_id,
            buttons: [
                $may && $route['can_accept'] ? $decide($route['accept_label'] ?? 'Accept', 'accept') : null,
                $may && $route['can_decline'] ? $decide('Decline', 'decline') : null,
                $may && $route['can_mark_handled'] ? $decide('Mark as handled', 'handled') : null,
                Blocks::link('Open the booking', '/reservations?search='.$request->reservation->confirmation_code),
            ],
        );
    }

    /** @return array<string, mixed> */
    private function action(HomeContext $context, AgentAction $action): array
    {
        $property = $context->property($action->property_id);
        $may = $context->can('properties.update') && $context->can($action->capability->permission());
        $decide = fn (string $label, string $decision): array => Blocks::tool($label, 'decide_agent_action', ['agent_action_id' => $action->getKey(), 'decision' => $decision], [$action->property_id]);

        return Blocks::record(
            title: $action->capability->label(),
            subtitle: Str::limit($action->summary, 300),
            meta: $this->line(AgentNames::speaker($property), $this->place($context, $action->property_id), $action->expires_at === null ? null : 'runs out '.Words::until($action->expires_at)),
            propertyId: $action->property_id,
            buttons: [
                $may ? $decide('Approve', 'approve') : null,
                $may ? $decide('Reject', 'reject') : null,
                Blocks::link('Open', '/agent?property='.$action->property_id.'&section=approvals'),
            ],
        );
    }

    /** @return array<string, mixed> */
    private function proposal(HomeContext $context, AgentLearningProposal $proposal): array
    {
        $property = $context->property($proposal->property_id);
        $may = $context->can('agents.manage');
        $decide = fn (string $label, string $decision): array => Blocks::tool($label, 'decide_learning', ['proposal_id' => $proposal->getKey(), 'decision' => $decision], [$proposal->property_id]);

        return Blocks::record(
            title: (string) ($proposal->topic ?? 'Something to remember'),
            subtitle: Str::limit((string) $proposal->proposed_content, 300),
            meta: $this->line(AgentNames::speaker($property), $this->place($context, $proposal->property_id)),
            propertyId: $proposal->property_id,
            buttons: [
                $may ? $decide('Approve', 'approve') : null,
                $may ? $decide('Reject', 'reject') : null,
                Blocks::link('Open', '/agent?property='.$proposal->property_id.'&section=learning'),
            ],
        );
    }
}
