<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Availability\Models\CalendarBlock;
use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Support\AgentNames;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;

/** Whether nights are free, and what stands on them when they are not. */
class AvailabilityTool extends Looks
{
    public static function key(): string
    {
        return 'availability';
    }

    public function describe(): string
    {
        return 'Which nights are free, booked or blocked';
    }

    public function permissions(): array
    {
        return ['calendar.view'];
    }

    public function arguments(): array
    {
        return ['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']];
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $from = CarbonImmutable::parse($arguments['from']);
        $to = CarbonImmutable::parse($arguments['to']);
        // The night of `to` is asked about too, so the stay ends the morning after.
        $until = $to->addDay()->toDateString();

        $stays = Reservation::query()->whereIn('property_id', $context->ids())->blocking()->overlapping($from->toDateString(), $until)->get()->groupBy('property_id');
        $blocks = CalendarBlock::query()->whereIn('property_id', $context->ids())->overlapping($from->toDateString(), $until)->get()->groupBy('property_id');

        $free = $context->properties->filter(fn (Property $property): bool => ! $stays->has($property->getKey()) && ! $blocks->has($property->getKey()))->values();
        $nights = (int) $from->diffInDays($to) + 1;
        $when = $nights === 1 ? 'the night of '.Words::date($from) : 'the nights of '.Words::period($from, $to);

        return new HomeAnswer(
            match (true) {
                $context->properties->count() === 1 => $context->properties->first()->displayName().($free->isEmpty() ? ' is not free for all of ' : ' is free for ').$when.'.',
                $free->isEmpty() => "Nothing is free for all of {$when}.",
                default => AgentNames::some($free, 6).($free->count() === 1 ? ' is' : ' are')." free for {$when}.",
            },
            [
                Blocks::table(null, [['property', 'Property', 'text'], ['state', 'Those nights', 'text']], $context->properties->map(fn (Property $property): array => [
                    'property' => $property->displayName(),
                    'state' => $this->line(
                        $stays->has($property->getKey()) ? 'booked '.Words::list($stays[$property->getKey()]->map(fn (Reservation $stay): string => Words::period($stay->check_in_date, $stay->check_out_date))->all()) : null,
                        $blocks->has($property->getKey()) ? 'blocked '.Words::list($blocks[$property->getKey()]->map(fn (CalendarBlock $block): string => Words::period($block->start_date, $block->end_date->subDay()))->all()) : null,
                    ) ?? 'Free',
                    '_href' => '/calendar',
                ])->all()),
                $context->can('calendar.update') && $free->isNotEmpty() ? Blocks::buttons([Blocks::tool('Preview blocking them', 'block_dates', ['from' => $from->toDateString(), 'to' => $to->toDateString()], $free->pluck('id')->values()->all())]) : Blocks::coverage($context),
            ],
        );
    }
}
