<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Services\HomeStays;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Reservations\Models\Reservation;

/** A booking by its code or its guest's name. */
class FindBookingTool extends Looks
{
    public static function key(): string
    {
        return 'find_booking';
    }

    public function describe(): string
    {
        return 'Find a booking by guest or code';
    }

    public function permissions(): array
    {
        return ['reservations.view'];
    }

    public function arguments(): array
    {
        return ['search' => ['required', 'string', 'min:2', 'max:80']];
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $term = trim($arguments['search']);
        $like = '%'.addcslashes($term, '%_\\').'%';

        $found = Reservation::query()->with('guest')
            ->whereIn('property_id', $context->ids())
            ->where(fn ($any) => $any
                ->where('confirmation_code', 'ilike', $like)
                ->orWhere('external_confirmation_code', 'ilike', $like)
                ->orWhereHas('guest', fn ($guest) => $guest->where('display_name', 'ilike', $like)))
            ->orderByDesc('check_in_date')->orderByDesc('id')
            ->limit(8)->get();

        $threads = ! $context->can('messages.view') || $found->isEmpty() ? collect() : Conversation::query()
            ->whereIn('reservation_id', $found->pluck('id')->values()->all())->get()->keyBy('reservation_id');
        $only = $found->count() === 1 ? $found->first() : null;

        return new HomeAnswer(
            match (true) {
                $found->isEmpty() => 'No booking matches “'.$term.'” at these properties.',
                $only !== null => 'One booking matches.',
                default => Words::count($found->count(), 'booking').' match. The newest come first.',
            },
            [
                ...($found->isEmpty() ? [] : [Blocks::records(null, $found->map(fn (Reservation $stay): array => Blocks::record(
                    title: HomeStays::guest($stay),
                    subtitle: $this->line(Words::period($stay->check_in_date, $stay->check_out_date), $stay->status->label()),
                    meta: $this->line($stay->confirmation_code, $this->place($context, $stay->property_id)),
                    propertyId: $stay->property_id,
                    buttons: [
                        $threads->has($stay->getKey()) ? Blocks::ask('Show the messages', 'Show me the last 5 messages.', collect([$context->property($stay->property_id)]), new HomeRecord(HomeRecord::CONVERSATION, (string) $threads[$stay->getKey()]->getKey(), HomeStays::guest($stay))) : null,
                        Blocks::link('Open the booking', '/reservations?search='.$stay->confirmation_code),
                    ],
                ))->all())]),
                Blocks::coverage($context),
            ],
            propertyIds: $only === null ? null : [$only->property_id],
            record: $only === null ? null : new HomeRecord(HomeRecord::RESERVATION, (string) $only->getKey(), HomeStays::guest($only).' · '.$only->confirmation_code),
        );
    }
}
