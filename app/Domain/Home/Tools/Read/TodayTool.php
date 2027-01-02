<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Data\Attention;
use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Services\HomeAttention;
use App\Domain\Home\Services\HomeBrief;
use App\Domain\Home\Services\HomeStays;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Pricing\Services\RevenueAnalytics;
use App\Domain\Reservations\Models\Reservation;

/**
 * "How are we doing today? What needs me before the next check-in?"
 *
 * The most urgent decision first, then who arrives and whether they can, who
 * leaves, and the figures. Each line opens the record it came from.
 */
class TodayTool extends Looks
{
    public function __construct(
        private readonly HomeAttention $attention,
        private readonly HomeBrief $brief,
        private readonly HomeStays $stays,
        private readonly RevenueAnalytics $revenue,
    ) {}

    public static function key(): string
    {
        return 'today';
    }

    public function describe(): string
    {
        return 'How today is going: what needs you, arrivals, departures, readiness and occupancy';
    }

    public function permissions(): array
    {
        return ['properties.view'];
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $attention = $this->attention->for($context);
        $urgent = $attention->filter(fn (Attention $item): bool => $item->interrupts());
        $brief = $this->brief->say($context, $attention);
        $mayStays = $context->can('reservations.view');
        $arrivals = $mayStays ? $this->stays->arrivals($context->properties) : collect();
        $next = $arrivals->first(fn (Reservation $stay): bool => $stay->arrivalMoment()->isFuture());

        $body = $brief['sentence'];

        if ($next !== null) {
            $body .= ' The next check-in is '.HomeStays::guest($next).' at '.$next->property->displayName().', '
                .Words::until($next->arrivalMoment()).' ('.Words::localTime($next->arrivalMoment(), $next->property).' there).';
        } elseif ($mayStays) {
            $body .= $arrivals->isEmpty() ? ' Nobody arrives today.' : ' Every check-in time today has passed.';
        }

        $blocks = [Blocks::records(
            'Needs you first',
            $urgent->map(fn (Attention $item): array => $this->item($context, $item))->values()->all(),
            'Nothing urgent is waiting for you.',
        )];

        if ($mayStays) {
            $blocks[] = Blocks::records(
                'Arriving today',
                $arrivals->map(fn (Reservation $stay): array => $this->arrivalRecord($context, $stay, $this->stays))->all(),
                'Nobody arrives today.',
            );

            $blocks[] = Blocks::records(
                'Leaving today',
                $this->stays->departures($context->properties)->map(fn (Reservation $stay): array => Blocks::record(
                    title: HomeStays::guest($stay),
                    subtitle: $stay->departureMoment()->isPast() ? 'Check-out time has passed' : 'Check-out '.Words::until($stay->departureMoment()),
                    meta: $this->line($this->place($context, $stay->property_id), 'check-out '.Words::localTime($stay->departureMoment(), $stay->property)),
                    propertyId: $stay->property_id,
                    buttons: [Blocks::link('Open the booking', '/reservations?search='.$stay->confirmation_code)],
                ))->all(),
                'Nobody leaves today.',
            );
        }

        $figures = $this->figures($context, $attention->reject(fn (Attention $item): bool => $item->interrupts())->sum(fn (Attention $item): int => $item->count));

        if ($figures !== []) {
            $blocks[] = Blocks::figures($figures);
        }

        if (($slip = $this->brief->slip($context)) !== null) {
            $blocks[] = Blocks::notice($slip, 'warning');
        }

        $blocks[] = Blocks::coverage($context, $this->missing($context));

        return new HomeAnswer($body, $blocks, open: $urgent->isNotEmpty());
    }

    /** @return array<string, mixed> */
    private function item(HomeContext $context, Attention $item): array
    {
        return Blocks::record(
            title: $item->title,
            subtitle: $item->explanation,
            meta: $this->place($context, $item->property?->getKey()),
            tone: 'warning',
            propertyId: $item->property?->getKey(),
            buttons: [
                match ($item->kind) {
                    Attention::GUEST_WAITING => Blocks::ask('Show who is waiting', 'Which guests are waiting?', collect([$item->property])),
                    Attention::UNCHECKED_ARRIVAL => Blocks::ask('Why is it unchecked?', 'Why is this apartment still unchecked?', collect([$item->property])),
                    Attention::CHANGE_REQUEST => Blocks::ask('Show what is asked', 'What is waiting for my approval?', collect([$item->property])),
                    default => null,
                },
                Blocks::link('Open', $item->href),
            ],
        );
    }

    /** @return list<array<string, mixed>> */
    private function figures(HomeContext $context, int $quiet): array
    {
        $figures = [];

        if ($context->can('reservations.view')) {
            $figures[] = Blocks::figure('Staying tonight', $this->stays->staying($context->properties)->count(), href: '/reservations');
        }

        if ($context->can('revenue.view') && $context->properties->isNotEmpty()) {
            $next = $this->revenue->occupancy($context->today, $context->today->addDays(6), $context->ids());
            $figures[] = Blocks::figure(
                'Booked, next 7 nights',
                HomeBrief::number($next['occupancy_rate']).'%',
                sprintf('%d of %d nights, %s', $next['nights_sold'], $next['nights_available'], Words::period($context->today, $context->today->addDays(6))),
                href: '/revenue',
            );
        }

        $figures[] = Blocks::figure('Can wait', $quiet, 'Approvals, suggestions and reviews');

        return $figures;
    }

    /**
     * What could not be looked at, and why: a gap is said, never papered over.
     *
     * @return list<array{name: string, why: string}>
     */
    private function missing(HomeContext $context): array
    {
        return array_values(array_filter([
            $context->can('reservations.view') ? null : ['name' => 'Arrivals and departures', 'why' => 'You do not have access to bookings.'],
            $context->can('messages.view') ? null : ['name' => 'Guests waiting', 'why' => 'You do not have access to the inbox.'],
            $context->can('inspections.manage|inspections.perform') ? null : ['name' => 'Unchecked apartments', 'why' => 'You do not have access to photo checks.'],
            $context->can('revenue.view') ? null : ['name' => 'Occupancy', 'why' => 'You do not have access to revenue.'],
        ]));
    }
}
