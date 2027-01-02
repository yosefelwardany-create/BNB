<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Home\Data\Attention;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Models\HomeDay;
use App\Domain\Home\Support\Words;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Collection;

/**
 * What each agent has to say, in one short line: the most important thing at
 * its own property and nothing else. Counted from live records, so an agent
 * with nothing to tell says that.
 */
class HomeLines
{
    /** A guest without an answer, or a door about to open on a place nobody checked. */
    public const URGENT = 'urgent';

    /** Worth a look when there is a moment. */
    public const NOTE = 'note';

    public const WORKING = 'working';

    public const GOOD = 'good';

    public const INFO = 'info';

    /** Nothing to tell. */
    public const CALM = 'calm';

    public function __construct(private readonly HomeStays $stays, private readonly HomeBrief $brief) {}

    /**
     * @param  Collection<int, Attention>  $attention
     * @param  Collection<string, array{activity: string, label: string, since: string}>  $activity
     * @param  array<string, string>  $offline
     * @return array<string, array{level: string, text: string, detail: string|null, key: string|null, deadline_at: string|null}>
     */
    public function for(HomeContext $context, Collection $attention, Collection $activity, array $offline, ?HomeDay $last): array
    {
        $today = $context->can('reservations.view') ? $this->stays->today($context) : null;
        $news = $this->brief->news($context, $last);
        $lost = $this->brief->lost($context);

        return $context->properties->mapWithKeys(function (Property $property) use ($attention, $activity, $offline, $today, $news, $lost): array {
            $id = (string) $property->getKey();
            $needs = $attention->filter(fn (Attention $item): bool => $item->property?->getKey() === $id)
                // Within one property, the more pressing comes first.
                ->sortBy(fn (Attention $item): int => self::level($item) === self::URGENT ? 0 : ($item->interrupts() ? 1 : 2));

            return [$id => $this->needs($needs)
                ?? (isset($offline[$id]) ? self::line(self::NOTE, $offline[$id]) : null)
                ?? ($activity->has($id) ? self::line(self::WORKING, $activity->get($id)['label']) : null)
                ?? $this->coming($property, $today)
                ?? $this->news($news[$id] ?? [])
                ?? (($lost[$id] ?? 0) > 1 ? self::line(self::INFO, $lost[$id].' fewer nights booked this week', 'The last 7 nights against the 7 before.') : null)
                ?? $this->tonight($property, $today)];
        })->all();
    }

    public static function level(Attention $item): string
    {
        return in_array($item->kind, [Attention::GUEST_WAITING, Attention::UNCHECKED_ARRIVAL], true) ? self::URGENT : self::NOTE;
    }

    /** @param  Collection<int, Attention>  $needs */
    private function needs(Collection $needs): ?array
    {
        $first = $needs->first();

        return $first === null ? null : [
            ...self::line(self::level($first), $first->title, $first->explanation),
            'key' => $first->key(),
            // An unchecked arrival says how long is left in its own words.
            'deadline_at' => $first->kind === Attention::UNCHECKED_ARRIVAL ? null : $first->deadline?->toIso8601String(),
        ];
    }

    /**
     * Who comes today, and whether the place is known to be ready for them.
     *
     * @param  array{arrivals: Collection<int, Reservation>, departures: Collection<int, Reservation>, staying: Collection<int, Reservation>}|null  $today
     */
    private function coming(Property $property, ?array $today): ?array
    {
        /** @var Reservation|null $stay */
        $stay = $today === null ? null : $today['arrivals']->firstWhere('property_id', $property->getKey());

        if ($stay === null) {
            return null;
        }

        $ready = $this->stays->readiness($stay);
        $words = HomeStays::guest($stay).' arrives at '.Words::localTime($stay->arrivalMoment(), $property);

        return match ($ready['state']) {
            HomeStays::READY => self::line(self::GOOD, $words.', all ready'),
            HomeStays::NOT_READY => self::line(self::NOTE, $words.', not ready yet', $ready['reason']),
            default => self::line(self::INFO, $words, 'Whether it is clean is not recorded.'),
        };
    }

    /** @param  array<string, int>  $news */
    private function news(array $news): ?array
    {
        return match (true) {
            ($news['booked'] ?? 0) > 0 => self::line(self::GOOD, Words::spelled($news['booked'], 'new booking').' since you were here'),
            ($news['cancelled'] ?? 0) > 0 => self::line(self::INFO, Words::spelled($news['cancelled'], 'booking').' cancelled since you were here'),
            ($news['answered'] ?? 0) > 0 => self::line(self::GOOD, 'Answered '.Words::count($news['answered'], 'guest message').' since you were here'),
            default => null,
        };
    }

    /** @param  array{arrivals: Collection<int, Reservation>, departures: Collection<int, Reservation>, staying: Collection<int, Reservation>}|null  $today */
    private function tonight(Property $property, ?array $today): array
    {
        if (! AgentBrief::fromSettings($property->settings)->enabled) {
            return self::line(self::CALM, 'Off. You answer the guests here');
        }

        if ($today === null) {
            return self::line(self::CALM, 'All quiet');
        }

        $staying = $today['staying']->firstWhere('property_id', $property->getKey());
        $leaving = $today['departures']->firstWhere('property_id', $property->getKey());

        return self::line(self::CALM, match (true) {
            $leaving !== null => HomeStays::guest($leaving).($leaving->departureMoment()->isPast() ? ' was due out at ' : ' leaves at ').Words::localTime($leaving->departureMoment(), $property),
            $staying !== null => HomeStays::guest($staying).' stays until '.$staying->check_out_date->format('j M'),
            default => 'Empty tonight',
        });
    }

    /** @return array{level: string, text: string, detail: string|null, key: string|null, deadline_at: string|null} */
    private static function line(string $level, string $text, ?string $detail = null): array
    {
        return ['level' => $level, 'text' => $text, 'detail' => $detail, 'key' => null, 'deadline_at' => null];
    }
}
