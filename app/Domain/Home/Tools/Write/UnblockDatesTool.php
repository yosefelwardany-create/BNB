<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Write;

use App\Domain\Availability\Events\CalendarBlockChanged;
use App\Domain\Availability\Models\CalendarBlock;
use App\Domain\Home\Data\ActionDraft;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\TargetDraft;
use App\Domain\Home\Data\TargetOutcome;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Support\Words;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

/**
 * Put blocked nights back on sale. Whole blocks only, each shown with its
 * dates, and only ones a person made: an owner's stay or a repair is lifted
 * in the calendar, where what it is for can be seen.
 */
class UnblockDatesTool extends Changes
{
    public static function key(): string
    {
        return 'unblock_dates';
    }

    public function describe(): string
    {
        return 'Remove a block from the calendar';
    }

    public function permissions(): array
    {
        return ['calendar.update'];
    }

    public function arguments(): array
    {
        return [
            'block_ids' => ['sometimes', 'array', 'min:1', 'max:200'],
            'block_ids.*' => ['string', 'max:26'],
            'from' => ['required_without:block_ids', 'date_format:Y-m-d'],
            'to' => ['required_without:block_ids', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    public function prepare(HomeContext $context, array $arguments): ActionDraft
    {
        $blocks = CalendarBlock::query()->with('property')->whereIn('property_id', $context->ids())
            ->when(
                isset($arguments['block_ids']),
                fn ($query) => $query->whereKey($arguments['block_ids']),
                fn ($query) => $query->overlapping($arguments['from'], CarbonImmutable::parse($arguments['to'])->addDay()->toDateString()),
            )
            ->orderBy('start_date')->orderBy('id')->limit(200)->get();

        if ($blocks->isEmpty()) {
            $this->refuse('There is no block on those nights.');
        }

        $targets = $blocks->map(function (CalendarBlock $block): TargetDraft {
            $manual = $block->kind === CalendarBlock::KIND_MANUAL;
            $nights = Words::period($block->start_date, $block->end_date->subDay());

            return new TargetDraft(
                $block->property,
                $manual ? HomeActionTarget::READY : HomeActionTarget::INELIGIBLE,
                $this->state('blocked', 'Blocked '.$nights),
                $this->state('open', 'Open for booking'),
                $manual ? null : 'This block has its own purpose. Remove it in the calendar.',
                'calendar_block',
                (string) $block->getKey(),
                trim(($block->title ?? 'Block').', '.$nights, ', '),
            );
        })->all();
        $ready = count(array_filter($targets, static fn (TargetDraft $target): bool => $target->isReady()));

        return new ActionDraft(
            title: 'Remove '.($ready === 1 ? 'a block' : Words::count($ready, 'block')),
            effect: $ready === 0 ? 'There is nothing to remove from here.' : 'Puts all nights of '.($ready === 1 ? 'this block' : 'these blocks').' back on sale. Connected channels are told to open them too, and they can be booked at once.',
            consequence: HomeAction::CHANNEL,
            targets: $targets,
            confirmLabel: $ready > 1 ? 'Remove '.$ready.' blocks' : 'Remove the block',
            arguments: ['block_ids' => $blocks->pluck('id')->values()->all()],
        );
    }

    public function current(HomeActionTarget $target, HomeAction $action): mixed
    {
        return CalendarBlock::query()->whereKey($target->record_id)->exists() ? 'blocked' : 'open';
    }

    public function run(HomeAction $action, HomeActionTarget $target, User $user): TargetOutcome
    {
        $block = CalendarBlock::query()->with('property')->where('property_id', $target->property_id)->find($target->record_id);

        if ($block === null) {
            return TargetOutcome::already('That block was already gone.');
        }

        if ($block->kind !== CalendarBlock::KIND_MANUAL || ! Gate::forUser($user)->allows('view', $block->property)) {
            return TargetOutcome::failed('That block cannot be removed from here.', again: false);
        }

        $block->delete();
        CalendarBlockChanged::dispatch($block, CalendarBlockChanged::ACTION_REMOVED);

        return TargetOutcome::done('Open again in Habitat. Connected channels are told next.');
    }

    public function undoNote(HomeAction $action): ?string
    {
        return 'Block the nights again if you need them closed.';
    }
}
