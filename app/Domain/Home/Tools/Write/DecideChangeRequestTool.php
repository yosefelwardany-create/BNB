<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Write;

use App\Domain\Home\Data\ActionDraft;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Data\TargetDraft;
use App\Domain\Home\Data\TargetOutcome;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Services\HomeAttention;
use App\Domain\Home\Services\HomeStays;
use App\Domain\Home\Support\Words;
use App\Domain\Reservations\Exceptions\AdjustmentRefusedException;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Reservations\Services\ChangeRequests;
use App\Domain\Reservations\Services\ChangeRequestSummary;
use App\Domain\Users\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Answer a guest's request to change a booking, by the one route that booking
 * has: on Airbnb, in Habitat itself, or nowhere, when it can only be marked
 * as handled elsewhere.
 */
class DecideChangeRequestTool extends Changes
{
    public function __construct(private readonly ChangeRequests $changes, private readonly HomeAttention $attention) {}

    public static function key(): string
    {
        return 'decide_change_request';
    }

    public function describe(): string
    {
        return 'Accept or decline a booking change';
    }

    public function permissions(): array
    {
        // As its own screen: an answer reaches the guest on the channel.
        return ['reservations.view', 'reservations.update', 'messages.send'];
    }

    public function arguments(): array
    {
        return [
            'change_request_id' => ['sometimes', 'string', 'max:26'],
            'decision' => ['required', Rule::in(['accept', 'decline', 'handled'])],
        ];
    }

    public function prepare(HomeContext $context, array $arguments): ActionDraft
    {
        $pending = $this->attention->pendingChanges($context);
        $id = $arguments['change_request_id'] ?? $context->record(HomeRecord::CHANGE_REQUEST)?->id;
        $request = $id === null && $pending->count() === 1 ? $pending->first() : $pending->firstWhere('id', $id);

        if (! $request instanceof ReservationAlterationRequest) {
            $this->refuse($id === null ? 'Say which booking change you mean. Ask “What is waiting for my approval?” to see them.' : 'That booking change is no longer waiting for an answer.');
        }

        $decision = $arguments['decision'];
        $route = $this->changes->route($request);
        $guest = HomeStays::guest($request->reservation);
        $property = $context->property($request->reservation->property_id);
        $can = (bool) $route[['accept' => 'can_accept', 'decline' => 'can_decline', 'handled' => 'can_mark_handled'][$decision]];
        $asks = ChangeRequestSummary::line($request);
        $onChannel = $route['route'] === ChangeRequests::ROUTE_CHANNEX;
        $runs = $can && $decision === 'accept' ? $this->changes->preview($request, $request->reservation) : ['blocking' => [], 'warnings' => []];
        $blocked = Words::list(array_map(static fn (array $one): string => rtrim($one['message'], '.'), $runs['blocking']), 3);

        // Habitat will not apply a change that collides with another stay. A
        // channel will, so somebody has to say they have seen it.
        if ($blocked !== '' && ! $onChannel) {
            $can = false;
            $route['unsupported'] = $blocked.'. Habitat does not apply a change that collides.';
        }

        return new ActionDraft(
            title: ['accept' => 'Accept', 'decline' => 'Decline', 'handled' => 'Mark as handled:'][$decision].' the change for '.$guest,
            effect: match (true) {
                ! $can => 'There is nothing to confirm here.',
                $decision === 'handled' => 'Takes it off your list. Nothing is changed and nothing is sent.',
                $onChannel && $decision === 'accept' => "Answers {$guest} on {$route['channel']}: accepted. {$route['channel']} changes the booking, and Habitat picks the change up from there.",
                $onChannel => "Answers {$guest} on {$route['channel']}: declined. The booking stays as it is.",
                $decision === 'accept' => 'Changes this booking in Habitat at once. Nothing is sent to the guest.',
                default => 'Closes the request and leaves the booking as it is. Nothing is sent to the guest.',
            },
            consequence: $onChannel && $decision !== 'handled' ? HomeAction::CHANNEL : HomeAction::RECORD,
            targets: [new TargetDraft(
                $property,
                $can ? HomeActionTarget::READY : HomeActionTarget::INELIGIBLE,
                $this->state($request->status, 'Waiting for an answer'),
                $this->state($decision, ['accept' => 'Accepted', 'decline' => 'Declined', 'handled' => 'Handled elsewhere'][$decision]),
                $can ? null : (string) ($route['unsupported'] ?? $route['explanation']),
                HomeRecord::CHANGE_REQUEST,
                (string) $request->getKey(),
                $guest,
            )],
            confirmLabel: ['accept' => $route['accept_label'] ?? 'Accept', 'decline' => 'Decline the change', 'handled' => 'Mark as handled'][$decision],
            arguments: ['change_request_id' => $request->getKey(), 'decision' => $decision],
            body: implode(' ', [
                $guest.': '.$asks.($can ? '' : ' It cannot be answered this way from Habitat.'),
                ...($can ? array_column($runs['warnings'], 'message') : []),
            ]),
            acknowledge: $can && $blocked !== '' ? $blocked.'. Accepting it anyway double books the apartment.' : null,
        );
    }

    public function current(HomeActionTarget $target, HomeAction $action): mixed
    {
        return ReservationAlterationRequest::query()->whereKey($target->record_id)->value('status');
    }

    public function run(HomeAction $action, HomeActionTarget $target, User $user): TargetOutcome
    {
        $request = ReservationAlterationRequest::query()->with(['reservation.property', 'conversation'])->findOrFail($target->record_id);
        $gate = Gate::forUser($user);

        if ($request->reservation === null || ! $gate->allows('update', $request->reservation)
            || ($request->conversation !== null && ! $gate->allows('send', $request->conversation))) {
            return TargetOutcome::failed('You are not allowed to answer this booking change.', again: false);
        }

        $onChannel = $this->changes->route($request)['route'] === ChangeRequests::ROUTE_CHANNEX;

        try {
            $request = $this->changes->decide($request, $action->arguments['decision'], $user)->refresh();
        } catch (AdjustmentRefusedException $e) {
            return TargetOutcome::failed($e->getMessage(), again: $request->refresh()->isPending() && ! $onChannel);
        } catch (Throwable $e) {
            if (! $onChannel) {
                throw $e;
            }

            report($e);

            return TargetOutcome::unconfirmed('The answer stopped before the channel replied, so it is not known whether it arrived. Check the booking on the channel before answering again.');
        }

        return match (true) {
            $request->isPending() => TargetOutcome::failed('It still reads as waiting for an answer. Open the booking to see.', again: false),
            $onChannel && $action->arguments['decision'] === 'accept' => TargetOutcome::done('The channel took the answer. The booking here changes once the channel sends it back.'),
            $onChannel => TargetOutcome::done('The channel took the answer.'),
            default => TargetOutcome::done(),
        };
    }

    public function undoNote(HomeAction $action): ?string
    {
        return 'An answered request cannot be taken back. A booking can still be changed on its own page.';
    }
}
