<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Write;

use App\Domain\Availability\Events\CalendarBlockChanged;
use App\Domain\Availability\Models\CalendarBlock;
use App\Domain\Home\Data\ActionDraft;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\TargetDraft;
use App\Domain\Home\Data\TargetOutcome;
use App\Domain\Home\Data\ToolCall;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Support\Words;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Take nights off sale. Nights that are sold are never covered up. */
class BlockDatesTool extends Changes
{
    public static function key(): string
    {
        return 'block_dates';
    }

    public function describe(): string
    {
        return 'Block nights in the calendar';
    }

    public function permissions(): array
    {
        return ['calendar.update'];
    }

    /** `from` and `to` are the first and the last night. */
    public function arguments(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'title' => ['sometimes', 'nullable', 'string', 'max:160'],
        ];
    }

    public function prepare(HomeContext $context, array $arguments): ActionDraft
    {
        $from = CarbonImmutable::parse($arguments['from']);
        $to = CarbonImmutable::parse($arguments['to']);

        if ($arguments['to'] < $context->dayThere()->toDateString()) {
            $this->refuse('Those nights are already over.');
        }

        if ($from->diffInDays($to) > 365) {
            $this->refuse('Pick a year or less.');
        }

        if ($context->properties->isEmpty()) {
            $this->refuse('Say which property to block.');
        }

        $nights = (int) $from->diffInDays($to) + 1;
        $when = $nights === 1 ? 'the night of '.Words::date($from) : Words::count($nights, 'night').', '.Words::period($from, $to);
        $targets = $context->properties->map(function (Property $property) use ($arguments): TargetDraft {
            [$sold, $covered] = $this->standing($property, $arguments);

            return new TargetDraft(
                $property,
                $sold !== null ? HomeActionTarget::INELIGIBLE : ($covered ? HomeActionTarget::ALREADY : HomeActionTarget::READY),
                $this->state($sold === null ? 'free' : 'sold', $sold !== null ? 'Booked' : ($covered ? 'Blocked' : 'Open')),
                $this->state('blocked', 'Blocked'),
                $sold,
            );
        })->values()->all();
        $ready = count(array_filter($targets, static fn (TargetDraft $target): bool => $target->isReady()));

        return new ActionDraft(
            title: 'Block '.$when,
            effect: "Nobody can book {$when} at ".($ready === 1 ? 'this property' : Words::count($ready, 'property', 'properties')).' until the block is removed. Connected channels are told to close those nights too.',
            consequence: HomeAction::CHANNEL,
            targets: $targets,
            confirmLabel: $ready > 1 ? 'Block at '.$ready.' properties' : 'Block the dates',
            arguments: $arguments,
            body: $ready === 0 ? 'None of these can be blocked for all of those nights.' : null,
        );
    }

    public function current(HomeActionTarget $target, HomeAction $action): mixed
    {
        $property = Property::query()->find($target->property_id);

        return $property === null || $this->standing($property, $action->arguments)[0] !== null ? 'sold' : 'free';
    }

    public function run(HomeAction $action, HomeActionTarget $target, User $user): TargetOutcome
    {
        $property = Property::query()->findOrFail($target->property_id);

        if (! Gate::forUser($user)->allows('view', $property)) {
            return TargetOutcome::failed('That property is no longer available to you.', again: false);
        }

        $block = DB::transaction(function () use ($action, $property, $user): CalendarBlock|string {
            // Two people blocking the same nights at once make one block.
            Property::query()->whereKey($property->getKey())->lockForUpdate()->first();
            [$sold, $covered] = $this->standing($property, $action->arguments);

            return $sold ?? ($covered ? 'covered' : CalendarBlock::query()->create([
                'organization_id' => $property->organization_id,
                'property_id' => $property->getKey(),
                'kind' => CalendarBlock::KIND_MANUAL,
                'start_date' => $action->arguments['from'],
                'end_date' => CarbonImmutable::parse($action->arguments['to'])->addDay()->toDateString(),
                'title' => $action->arguments['title'] ?? 'Blocked from Home',
                'created_by_id' => $user->getKey(),
            ]));
        });

        if ($block === 'covered') {
            return TargetOutcome::already('Those nights were already blocked.');
        }

        if (is_string($block)) {
            return TargetOutcome::failed($block, again: false);
        }

        CalendarBlockChanged::dispatch($block, CalendarBlockChanged::ACTION_CREATED);

        return TargetOutcome::done('Blocked in Habitat. Connected channels are told next; whether they closed the nights shows on the Channels page.', ['block_id' => $block->getKey()]);
    }

    public function undo(HomeAction $action): ?ToolCall
    {
        $blocks = $action->targets->map(fn (HomeActionTarget $target): ?string => $target->result['block_id'] ?? null)->filter()->values()->all();
        $blocks = CalendarBlock::query()->whereKey($blocks)->pluck('id')->all();

        return $blocks === [] ? null : new ToolCall(UnblockDatesTool::key(), ['block_ids' => $blocks]);
    }

    /**
     * What stands on those nights: a reason they cannot be blocked, and
     * whether they are all blocked already.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{0: string|null, 1: bool}
     */
    private function standing(Property $property, array $arguments): array
    {
        $until = CarbonImmutable::parse($arguments['to'])->addDay()->toDateString();
        $sold = Reservation::query()->where('property_id', $property->getKey())->blocking()->overlapping($arguments['from'], $until)->orderBy('check_in_date')->get();

        if ($sold->isNotEmpty()) {
            return ['Already booked: '.Words::list($sold->map(fn (Reservation $stay): string => $stay->confirmation_code.', '.Words::period($stay->check_in_date, $stay->check_out_date))->all()).'.', false];
        }

        return [null, CalendarBlock::query()
            ->where('property_id', $property->getKey())->whereNull('unit_id')
            ->where('start_date', '<=', $arguments['from'])->where('end_date', '>=', $until)
            ->exists()];
    }
}
