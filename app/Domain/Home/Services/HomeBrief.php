<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Home\Data\Attention;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Models\HomeDay;
use App\Domain\Home\Support\AtOnce;
use App\Domain\Home\Support\Words;
use App\Domain\Messaging\Models\Message;
use App\Domain\Pricing\Services\RevenueAnalytics;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The one sentence in the middle of the room, and what changed since the
 * person last looked. Every word of it is counted from live records; on a
 * quiet day it says so and stops.
 */
class HomeBrief
{
    /** Points of occupancy lost in a week before it is worth a line. */
    public const SLIP = 5.0;

    /** How long that is good for. */
    private const SLIP_SECONDS = 600;

    public function __construct(private readonly HomeStays $stays, private readonly RevenueAnalytics $revenue) {}

    /**
     * @param  Collection<int, Attention>  $attention
     * @return array<string, mixed>
     */
    public function say(HomeContext $context, Collection $attention): array
    {
        return [
            ...$this->sentence($context, $attention),
            'glance' => $context->can('reservations.view') ? ['properties' => $context->properties->count(), ...$this->today($context)] : null,
            'slip' => $this->slipping($context)['headline'] ?? null,
        ];
    }

    /**
     * @param  Collection<int, Attention>  $attention
     * @return array{sentence: string, tone: string, detail: string|null}
     */
    private function sentence(HomeContext $context, Collection $attention): array
    {
        $urgent = $attention->filter(fn (Attention $item): bool => $item->interrupts())->values();
        $stays = $context->can('reservations.view') ? $this->today($context) : null;
        $slip = $this->slip($context);

        if ($urgent->isNotEmpty()) {
            return ['sentence' => $this->urgent($urgent), 'tone' => 'needs_you', 'detail' => $slip ?? ($stays === null ? null : $this->stayLine($stays))];
        }

        if ($stays !== null && $stays['arrivals'] > 0) {
            return [
                'sentence' => $this->arrivals($stays),
                'tone' => $stays['ready'] === $stays['arrivals'] ? 'good' : 'busy',
                'detail' => $slip ?? $this->stayLine($stays, withArrivals: false),
            ];
        }

        return [
            'sentence' => match (true) {
                $context->properties->isEmpty() => 'There are no properties here yet.',
                $attention->isNotEmpty() => 'Nothing urgent. '.Words::spelled((int) $attention->sum(fn (Attention $item): int => $item->count), 'thing').' can wait until you have a moment.',
                default => 'All quiet. Nothing needs you right now.',
            },
            'tone' => 'quiet',
            'detail' => $slip ?? ($stays === null ? null : $this->stayLine($stays)),
        ];
    }

    /**
     * Arrivals, departures and stays on each property's own today.
     *
     * @return array{arrivals: int, ready: int, not_ready: int, unknown: int, departures: int, staying: int}
     */
    public function today(HomeContext $context): array
    {
        ['arrivals' => $arrivals, 'departures' => $departures, 'staying' => $staying] = $this->stays->today($context);
        $states = $arrivals->countBy(fn (Reservation $stay): string => $this->stays->readiness($stay)['state']);

        return [
            'arrivals' => $arrivals->count(),
            'ready' => (int) ($states[HomeStays::READY] ?? 0),
            'not_ready' => (int) ($states[HomeStays::NOT_READY] ?? 0),
            'unknown' => (int) ($states[HomeStays::UNKNOWN] ?? 0),
            'departures' => $departures->count(),
            'staying' => $staying->count(),
        ];
    }

    /**
     * The last seven nights against the seven before, and the properties the
     * difference came from. Null when it did not fall by much, or when the
     * person may not see the figures.
     */
    public function slip(HomeContext $context): ?string
    {
        return $this->slipping($context)['text'] ?? null;
    }

    /**
     * Nights lost at each property, when the whole slipped by enough to say so.
     *
     * @return array<string, int>
     */
    public function lost(HomeContext $context): array
    {
        return $this->slipping($context)['lost'] ?? [];
    }

    /** @return array{text: string, headline: string, lost: array<string, int>}|null */
    public function slipping(HomeContext $context): ?array
    {
        if (! $context->can('revenue.view') || $context->properties->isEmpty()) {
            return null;
        }

        $ids = $context->ids();
        sort($ids);

        // Past nights hardly move, and working them out is most of the room's
        // work. Kept for a few minutes, by exactly the properties asked about.
        return $context->once('slip:'.implode(',', $ids), fn (): array => Cache::remember(
            'home:slip:v2:'.$context->organization->getKey().':'.$context->today->toDateString().':'.sha1(implode(',', $ids)),
            self::SLIP_SECONDS,
            fn (): array => $this->slipped($context, $ids) ?? [],
        )) ?: null;
    }

    /**
     * @param  list<string>  $ids
     * @return array{text: string, headline: string, lost: array<string, int>}|null
     */
    private function slipped(HomeContext $context, array $ids): ?array
    {
        $to = $context->today->subDay();
        $from = $to->subDays(6);

        $now = $this->revenue->occupancy($from, $to, $ids);
        $before = $this->revenue->occupancy($from->subDays(7), $from->subDay(), $ids);

        if ($before['nights_available'] === 0 || $now['nights_available'] === 0) {
            return null;
        }

        $points = round($before['occupancy_rate'] - $now['occupancy_rate'], 1);

        if ($points < self::SLIP) {
            return null;
        }

        $sold = $this->revenue->nightsSoldByProperty($from, $to, $ids);
        $soldBefore = $this->revenue->nightsSoldByProperty($from->subDays(7), $from->subDay(), $ids);

        $nights = $context->properties
            ->mapWithKeys(fn (Property $property): array => [(string) $property->getKey() => ($soldBefore[$property->getKey()] ?? 0) - ($sold[$property->getKey()] ?? 0)])
            ->filter(fn (int $fewer): bool => $fewer > 0)
            ->sortDesc();
        $lost = $nights
            ->map(fn (int $fewer, string $id): string => sprintf('%s (%s fewer)', $context->property($id)?->displayName(), Words::count($fewer, 'night')))
            ->values()
            ->all();

        $text = sprintf(
            'Occupancy slipped %s points: %s%% for %s, against %s%% for %s.%s',
            self::number($points),
            self::number($now['occupancy_rate']),
            Words::period($from, $to),
            self::number($before['occupancy_rate']),
            Words::period($from->subDays(7), $from->subDay()),
            $lost === [] ? '' : ' It comes from '.Words::list($lost).'.',
        );

        return [
            'text' => $text,
            'headline' => sprintf('Occupancy this week is %d%%, down from %d%%', (int) round($now['occupancy_rate']), (int) round($before['occupancy_rate'])),
            'lost' => $nights->all(),
        ];
    }

    /**
     * Bookings, cancellations and answers at each property since the last visit.
     *
     * @return array<string, array<string, int>>
     */
    public function news(HomeContext $context, ?HomeDay $last): array
    {
        $at = $last?->last_seen_at;

        if ($at === null || $at->lessThan(CarbonImmutable::now()->subDays(7)) || $context->properties->isEmpty()) {
            return [];
        }

        return $context->once('news:'.implode(',', $context->ids()), function () use ($context, $at): array {
            $asked = [];

            if ($context->can('reservations.view')) {
                $asked['booked'] = Reservation::query()->whereIn('property_id', $context->ids())
                    ->whereIn('status', [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value])
                    ->where('booked_at', '>', $at)->where('created_at', '>', $at)->select('property_id');
                $asked['cancelled'] = Reservation::query()->whereIn('property_id', $context->ids())->where('cancelled_at', '>', $at)->select('property_id');
            }

            if ($context->can('messages.view')) {
                $asked['answered'] = Message::query()
                    ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
                    ->whereIn('conversations.property_id', $context->ids())
                    ->where('messages.direction', Message::INBOUND)
                    ->where('messages.metadata->automatic_reply->status', 'sent')
                    ->where('messages.updated_at', '>', $at)
                    ->select('conversations.property_id');
            }

            return AtOnce::byProperty($asked);
        });
    }

    /**
     * What changed since the person last looked, good news included.
     *
     * @param  Collection<int, Attention>  $attention
     * @return array{at: string, changes: list<array{text: string, tone: string, property_id: string|null}>}|null
     */
    public function since(HomeContext $context, Collection $attention, ?HomeDay $last): ?array
    {
        $at = $last?->last_seen_at;

        if ($at === null || $at->lessThan(CarbonImmutable::now()->subDays(7))) {
            return null;
        }

        $seen = (array) ($last->seen['attention'] ?? []);
        $now = $attention->mapWithKeys(fn (Attention $item): array => [$item->key() => $item->count])->all();
        $changes = [];
        $add = function (string $text, string $tone, ?string $propertyId = null) use (&$changes): void {
            $changes[] = ['text' => $text, 'tone' => $tone, 'property_id' => $propertyId];
        };

        foreach ($attention as $item) {
            if ($item->interrupts() && $item->count > (int) ($seen[$item->key()]['count'] ?? 0)) {
                $add(($item->property === null ? '' : $item->property->displayName().': ').$item->title, 'warning', $item->property?->getKey());
            }
        }

        foreach ($seen as $key => $was) {
            $property = $context->property($was['property_id'] ?? null);

            // Only for a property still in sight, and only said as good news
            // when the same thing is truly gone.
            if (! isset($now[$key]) && ($was['interrupt'] ?? false) && $property !== null) {
                $add('Cleared at '.$property->displayName().': '.lcfirst((string) $was['label']), 'good', $property->getKey());
            }
        }

        $news = collect($this->news($context, $last));
        $count = ['booked' => (int) $news->sum('booked'), 'cancelled' => (int) $news->sum('cancelled'), 'answered' => (int) $news->sum('answered')];

        if ($count['booked'] > 0) {
            $add(Words::spelled($count['booked'], 'new booking').' came in', 'good');
        }

        if ($count['cancelled'] > 0) {
            $add(Words::spelled($count['cancelled'], 'booking was', 'bookings were').' cancelled', 'info');
        }

        if ($count['answered'] > 0) {
            $add(Words::spelled($count['answered'], 'guest message was', 'guest messages were').' answered by your agents', 'good');
        }

        return $changes === [] ? null : ['at' => $at->toIso8601String(), 'changes' => array_slice($changes, 0, 8)];
    }

    /**
     * What to remember of this visit, to tell the next one what changed.
     *
     * @param  Collection<int, Attention>  $attention
     * @return array{attention: array<string, array<string, mixed>>}
     */
    public static function snapshot(Collection $attention): array
    {
        return ['attention' => $attention->mapWithKeys(fn (Attention $item): array => [$item->key() => [
            'count' => $item->count,
            'interrupt' => $item->interrupts(),
            'property_id' => $item->property?->getKey(),
            // Kept without a guest's name: a day's record outlives access to it.
            'label' => match ($item->kind) {
                Attention::GUEST_WAITING => 'Guests waiting for a person',
                Attention::UNCHECKED_ARRIVAL => 'Arrival to an unchecked apartment',
                Attention::CHANGE_REQUEST => 'Booking change awaiting a decision',
                default => 'Something waiting for you',
            },
        ]])->all()];
    }

    public static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }

    /** @param  Collection<int, Attention>  $urgent */
    private function urgent(Collection $urgent): string
    {
        $first = $urgent->first();

        if ($urgent->count() === 1) {
            return ($first->property === null ? '' : $first->property->displayName().': ').$first->title.'.';
        }

        $counted = $urgent->groupBy(fn (Attention $item): string => $item->kind)
            ->map(fn (Collection $items, string $kind): string => match ($kind) {
                Attention::GUEST_WAITING => Words::count((int) $items->sum(fn (Attention $item): int => $item->count), 'guest').' waiting',
                Attention::UNCHECKED_ARRIVAL => Words::count((int) $items->sum(fn (Attention $item): int => $item->count), 'unchecked arrival'),
                default => Words::count((int) $items->sum(fn (Attention $item): int => $item->count), 'booking change').' to decide',
            })->values()->all();

        $places = $urgent->pluck('property')->filter()->unique(fn (Property $property): string => $property->getKey())->values();

        return Words::spelled($places->count(), 'property needs', 'properties need').' you: '.Words::list($counted).'.';
    }

    /** @param  array<string, int>  $stays */
    private function arrivals(array $stays): string
    {
        $count = $stays['arrivals'];

        if ($stays['ready'] === $count) {
            return $count === 1 ? 'Today’s one arrival is ready.' : 'All '.lcfirst(Words::spelled($count, 'arrival')).' are ready.';
        }

        $parts = array_values(array_filter([
            $stays['ready'] > 0 ? $stays['ready'].' ready' : null,
            $stays['not_ready'] > 0 ? $stays['not_ready'].' not ready yet' : null,
            $stays['unknown'] > 0 ? $stays['unknown'].' not known' : null,
        ]));

        return Words::spelled($count, 'arrival').' today: '.Words::list($parts).'.';
    }

    /** @param  array<string, int>  $stays */
    private function stayLine(array $stays, bool $withArrivals = true): ?string
    {
        $parts = array_values(array_filter([
            $withArrivals && $stays['arrivals'] > 0 ? Words::count($stays['arrivals'], 'arrival') : null,
            $stays['departures'] > 0 ? Words::count($stays['departures'], 'departure') : null,
            $stays['staying'] > 0 ? Words::count($stays['staying'], 'stay').' tonight' : null,
        ]));

        return $parts === [] ? null : ucfirst(Words::list($parts)).'.';
    }
}
