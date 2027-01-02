<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Services\HomeStays;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/** Who arrives, who leaves, who is staying; today or tomorrow. */
class StaysTool extends Looks
{
    public function __construct(private readonly HomeStays $stays) {}

    public static function key(): string
    {
        return 'stays';
    }

    public function describe(): string
    {
        return 'Who arrives, leaves or stays, today or tomorrow, and whether each place is ready';
    }

    public function permissions(): array
    {
        return ['reservations.view'];
    }

    public function arguments(): array
    {
        return [
            'which' => ['required', Rule::in(['arrivals', 'departures', 'staying', 'all'])],
            'day' => ['sometimes', Rule::in(['today', 'tomorrow'])],
        ];
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        if ($arguments['which'] === 'all') {
            $in = $this->read($context, ['which' => 'arrivals'] + $arguments);
            $out = $this->read($context, ['which' => 'departures'] + $arguments);

            return new HomeAnswer($in->body.' '.$out->body, [...array_slice($in->blocks, 0, -1), ...$out->blocks], open: $in->open);
        }

        $offset = ($arguments['day'] ?? 'today') === 'tomorrow' ? 1 : 0;
        $day = $offset === 1 ? 'tomorrow' : 'today';

        /** @var Collection<int, Reservation> $stays */
        $stays = match ($arguments['which']) {
            'arrivals' => $this->stays->arrivals($context->properties, $offset),
            'departures' => $this->stays->departures($context->properties, $offset),
            default => $this->stays->staying($context->properties),
        };

        $body = match ($arguments['which']) {
            'arrivals' => $this->arrivals($stays, $day),
            'departures' => $stays->isEmpty() ? "Nobody leaves {$day}." : Words::spelled($stays->count(), 'guest leaves', 'guests leave')." {$day}.",
            default => $stays->isEmpty() ? 'Nobody is staying tonight.' : Words::spelled($stays->count(), 'guest is', 'guests are').' staying tonight.',
        };

        $records = $stays->map(fn (Reservation $stay): array => $arguments['which'] === 'arrivals'
            ? $this->arrivalRecord($context, $stay, $this->stays)
            : Blocks::record(
                title: HomeStays::guest($stay),
                subtitle: $arguments['which'] === 'departures'
                    ? 'Check-out '.Words::localTime($stay->departureMoment(), $stay->property)
                    : 'Until '.Words::date($stay->check_out_date),
                meta: $this->place($context, $stay->property_id),
                propertyId: $stay->property_id,
                buttons: [Blocks::link('Open the booking', '/reservations?search='.$stay->confirmation_code)],
            ))->values()->all();

        return new HomeAnswer($body, [
            ...($records === [] ? [] : [Blocks::records(null, $records)]),
            Blocks::coverage($context),
        ]);
    }

    /** @param  Collection<int, Reservation>  $stays */
    private function arrivals(Collection $stays, string $day): string
    {
        if ($stays->isEmpty()) {
            return "Nobody arrives {$day}.";
        }

        $states = $stays->countBy(fn (Reservation $stay): string => $this->stays->readiness($stay)['state']);
        $ready = (int) ($states[HomeStays::READY] ?? 0);
        $not = (int) ($states[HomeStays::NOT_READY] ?? 0);
        $unknown = (int) ($states[HomeStays::UNKNOWN] ?? 0);

        return Words::spelled($stays->count(), 'guest arrives', 'guests arrive')." {$day}. ".match (true) {
            $ready === $stays->count() => $ready === 1 ? 'The place is ready.' : 'Every place is ready.',
            default => ucfirst(Words::list(array_values(array_filter([
                $ready > 0 ? "{$ready} ready" : null,
                $not > 0 ? "{$not} not ready yet" : null,
                $unknown > 0 ? "{$unknown} with no check or finished clean on record" : null,
            ])))).'.',
        };
    }
}
