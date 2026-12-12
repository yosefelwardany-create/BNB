<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Services;

use App\Domain\Availability\Models\CalendarBlock;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Services\TurnoverScheduler;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a change to a booking's dates or times runs into, before anybody
 * accepts it.
 *
 * Read on the same space the cleaning is scheduled on (the property, and the
 * unit where the booking has one, as {@see TurnoverScheduler}
 * does), so the warning and the clean agree:
 *
 * - **Blocking**: another booking, or a calendar block, on a night the change
 *   asks for; or a late check-out that runs past the next guest's arrival
 *   that same day (an early check-in before the last guest leaves). Habitat
 *   will not apply a change with a blocking conflict.
 * - **Warnings**: a same-day turnover the change creates or tightens, with
 *   the gap in minutes between one guest leaving and the next arriving, and
 *   whether it is shorter than the clean needs.
 * - The linked cleaning: the departure clean of this booking, and the clean
 *   before it when the arrival moves, with who has it and whether it started.
 *
 * Only the side that changes is read: an early check-in says nothing about
 * the departure, which was already what it is.
 *
 * Read-only. Nothing here changes a booking or a task.
 */
final class ChangeConflicts
{
    /**
     * @return array{timezone: string, arrival_at: string, departure_at: string, blocking: list<array<string, mixed>>, warnings: list<array<string, mixed>>, turnover: ?array<string, mixed>, turnover_before: ?array<string, mixed>}
     */
    public function check(
        Reservation $reservation,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
        ?string $checkInTime = null,
        ?string $checkOutTime = null,
    ): array {
        $reservation->loadMissing('property');
        $property = $reservation->property;
        $arrival = $this->arrivalAt($reservation, $checkIn, $checkInTime);
        $departure = $this->departureAt($reservation, $checkOut, $checkOutTime);

        $arrivalMoved = ! $arrival->equalTo($reservation->arrivalMoment());
        $departureMoved = ! $departure->equalTo($reservation->departureMoment());

        $blocking = [];
        $warnings = [];

        foreach ($this->neighbours($reservation)->overlapping($checkIn->toDateString(), $checkOut->toDateString())->orderBy('check_in_date')->get() as $other) {
            $theirArrival = $other->check_in_date->greaterThanOrEqualTo($checkIn);
            $blocking[] = [
                'type' => $theirArrival ? 'arrival' : 'stay',
                'guest' => self::who($other),
                'reservation_id' => $other->getKey(),
                'date' => ($theirArrival ? $other->check_in_date : $other->check_out_date)->toDateString(),
                'message' => $theirArrival
                    ? sprintf('Collides with %s\'s check-in on %s.', self::who($other), $other->check_in_date->format('D j M'))
                    : sprintf('Collides with %s\'s stay, until %s.', self::who($other), $other->check_out_date->format('D j M')),
            ];
        }

        foreach ($this->blocks($reservation, $checkIn, $checkOut) as $block) {
            $blocking[] = [
                'type' => 'block',
                'guest' => null,
                'reservation_id' => null,
                'date' => $block->start_date->toDateString(),
                'message' => sprintf(
                    'The calendar is blocked (%s) from %s to %s.',
                    mb_strtolower($block->label()),
                    $block->start_date->format('D j M'),
                    $block->end_date->format('D j M'),
                ),
            ];
        }

        $turnover = $this->turnoverOf($reservation);
        $turnoverBefore = null;

        if ($departureMoved) {
            $next = $this->nextArrival($reservation, $checkOut);

            if ($next !== null) {
                $theirArrival = $next->arrivalMoment();
                $gap = (int) floor($departure->diffInMinutes($theirArrival, false));
                $needed = $this->minutesNeeded($turnover, $property);

                if ($gap <= 0) {
                    $blocking[] = [
                        'type' => 'late_check_out',
                        'guest' => self::who($next),
                        'reservation_id' => $next->getKey(),
                        'date' => $next->check_in_date->toDateString(),
                        'at' => $theirArrival->toIso8601String(),
                        'message' => sprintf(
                            'Leaving at %s runs past %s\'s check-in at %s on %s.',
                            $departure->format('H:i'),
                            self::who($next),
                            $theirArrival->format('H:i'),
                            $theirArrival->format('D j M'),
                        ),
                    ];
                } else {
                    $warnings[] = [
                        'type' => 'same_day_departure',
                        'guest' => self::who($next),
                        'reservation_id' => $next->getKey(),
                        'date' => $next->check_in_date->toDateString(),
                        'at' => $theirArrival->toIso8601String(),
                        'gap_minutes' => $gap,
                        'needed_minutes' => $needed,
                        'too_short' => $gap < $needed,
                        'message' => sprintf(
                            'Same-day turnover: %s arrives at %s on %s, %s after this guest leaves%s.',
                            self::who($next),
                            $theirArrival->format('H:i'),
                            $theirArrival->format('D j M'),
                            self::duration($gap),
                            $gap < $needed ? sprintf(', shorter than the %s the clean needs', self::duration($needed)) : '',
                        ),
                    ];
                }
            }
        }

        if ($arrivalMoved) {
            $previous = $this->previousDeparture($reservation, $checkIn);

            if ($previous !== null) {
                $theirDeparture = $previous->departureMoment();
                $gap = (int) floor($theirDeparture->diffInMinutes($arrival, false));
                $before = $this->turnoverOf($previous);
                $needed = $this->minutesNeeded($before, $property);
                $turnoverBefore = $before === null ? null : self::task($before);

                if ($gap <= 0) {
                    $blocking[] = [
                        'type' => 'early_check_in',
                        'guest' => self::who($previous),
                        'reservation_id' => $previous->getKey(),
                        'date' => $previous->check_out_date->toDateString(),
                        'at' => $theirDeparture->toIso8601String(),
                        'message' => sprintf(
                            'Arriving at %s is before %s leaves at %s on %s.',
                            $arrival->format('H:i'),
                            self::who($previous),
                            $theirDeparture->format('H:i'),
                            $theirDeparture->format('D j M'),
                        ),
                    ];
                } else {
                    $warnings[] = [
                        'type' => 'same_day_arrival',
                        'guest' => self::who($previous),
                        'reservation_id' => $previous->getKey(),
                        'date' => $previous->check_out_date->toDateString(),
                        'at' => $theirDeparture->toIso8601String(),
                        'gap_minutes' => $gap,
                        'needed_minutes' => $needed,
                        'too_short' => $gap < $needed,
                        'message' => sprintf(
                            'Same-day turnover: %s leaves at %s on %s, %s before this guest arrives%s.',
                            self::who($previous),
                            $theirDeparture->format('H:i'),
                            $theirDeparture->format('D j M'),
                            self::duration($gap),
                            $gap < $needed ? sprintf(', shorter than the %s the clean needs', self::duration($needed)) : '',
                        ),
                    ];
                }
            }
        }

        return [
            'timezone' => (string) ($property?->timezone ?? config('app.timezone')),
            'arrival_at' => $arrival->toIso8601String(),
            'departure_at' => $departure->toIso8601String(),
            'arrival_moved' => $arrivalMoved,
            'departure_moved' => $departureMoved,
            'blocking' => $blocking,
            'warnings' => $warnings,
            'turnover' => $turnover === null ? null : self::task($turnover),
            'turnover_before' => $turnoverBefore,
        ];
    }

    /**
     * The first blocking conflict, in words, or null.
     *
     * @param  array{blocking: list<array<string, mixed>>}  $conflicts
     */
    public static function blockingReason(array $conflicts): ?string
    {
        $first = $conflicts['blocking'][0] ?? null;

        return $first === null ? null : (string) $first['message'];
    }

    /**
     * When the guest arrives under the change.
     */
    public function arrivalAt(Reservation $reservation, CarbonImmutable $checkIn, ?string $time): CarbonImmutable
    {
        return $this->moment($reservation->property, $checkIn, $time ?? self::time($reservation->check_in_time) ?? self::time($reservation->property?->check_in_time) ?? '15:00');
    }

    /**
     * When the guest leaves under the change.
     */
    public function departureAt(Reservation $reservation, CarbonImmutable $checkOut, ?string $time): CarbonImmutable
    {
        return $this->moment($reservation->property, $checkOut, $time ?? self::time($reservation->check_out_time) ?? self::time($reservation->property?->check_out_time) ?? '11:00');
    }

    /**
     * The booking that arrives the day this one leaves, on the same space.
     */
    public function nextArrival(Reservation $reservation, ?CarbonImmutable $checkOut = null): ?Reservation
    {
        return $this->neighbours($reservation)
            ->whereDate('check_in_date', ($checkOut ?? $reservation->check_out_date)->toDateString())
            ->with('property')
            ->first();
    }

    /**
     * The booking that leaves the day this one arrives, on the same space.
     */
    public function previousDeparture(Reservation $reservation, ?CarbonImmutable $checkIn = null): ?Reservation
    {
        return $this->neighbours($reservation)
            ->whereDate('check_out_date', ($checkIn ?? $reservation->check_in_date)->toDateString())
            ->with('property')
            ->first();
    }

    /**
     * The departure clean of a booking, when one was scheduled.
     */
    public function turnoverOf(Reservation $reservation): ?Task
    {
        return Task::query()
            ->with('assignee')
            ->where('generation_key', 'turnover:'.$reservation->getKey())
            ->first();
    }

    /**
     * How long the clean takes: its own estimate, or the property's.
     */
    public function minutesNeeded(?Task $task, ?Property $property): int
    {
        $estimate = (int) ($task?->estimated_minutes ?? 0);

        return $estimate > 0 ? $estimate : (int) ($property?->cleaning_duration_minutes ?: 120);
    }

    /**
     * "2 h", "45 min", "1 h 30 min".
     */
    public static function duration(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return match (true) {
            $hours === 0 => $rest.' min',
            $rest === 0 => $hours.' h',
            default => sprintf('%d h %d min', $hours, $rest),
        };
    }

    /**
     * "15:00" from a time column ("15:00:00"), or null.
     */
    public static function time(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('H:i');
        }

        if (! is_string($value) || preg_match('/^(\d{1,2}):(\d{2})/', trim($value), $match) !== 1) {
            return null;
        }

        return sprintf('%02d:%s', (int) $match[1], $match[2]);
    }

    /**
     * Other bookings that hold the same space.
     *
     * @return Builder<Reservation>
     */
    private function neighbours(Reservation $reservation): Builder
    {
        return Reservation::query()
            ->where('property_id', $reservation->property_id)
            ->when(
                $reservation->unit_id !== null,
                // A booking with no unit holds the whole property.
                fn (Builder $query) => $query->where(fn (Builder $inner) => $inner->where('unit_id', $reservation->unit_id)->orWhereNull('unit_id')),
            )
            ->blocking()
            ->whereKeyNot($reservation->getKey());
    }

    /**
     * @return iterable<CalendarBlock>
     */
    private function blocks(Reservation $reservation, CarbonImmutable $checkIn, CarbonImmutable $checkOut): iterable
    {
        $ownCleaning = Task::query()->where('reservation_id', $reservation->getKey())->pluck('id')->all();

        return CalendarBlock::query()
            ->where('property_id', $reservation->property_id)
            ->overlapping($checkIn->toDateString(), $checkOut->toDateString())
            ->when(
                $reservation->unit_id !== null,
                fn (Builder $query) => $query->where(fn (Builder $inner) => $inner->where('unit_id', $reservation->unit_id)->orWhereNull('unit_id')),
            )
            // The clean of this very booking is not a conflict with it.
            ->when($ownCleaning !== [], fn (Builder $query) => $query->where(fn (Builder $inner) => $inner->whereNull('task_id')->orWhereNotIn('task_id', $ownCleaning)))
            ->orderBy('start_date')
            ->get();
    }

    private function moment(?Property $property, CarbonImmutable $date, string $time): CarbonImmutable
    {
        if ($property === null) {
            return CarbonImmutable::parse($date->toDateString().' '.$time);
        }

        return $property->localDateTime($date->toDateString(), $time);
    }

    /**
     * @return array<string, mixed>
     */
    private static function task(Task $task): array
    {
        return [
            'id' => $task->getKey(),
            'reference' => $task->reference,
            'title' => $task->title,
            'status' => $task->status->value,
            'status_label' => $task->status->label(),
            'priority' => $task->priority->value,
            'assignee' => $task->assignee?->fullName(),
            'assigned' => $task->assigned_to_id !== null,
            'started' => $task->started_at !== null,
            'scheduled_start' => $task->scheduled_start?->toIso8601String(),
            'scheduled_end' => $task->scheduled_end?->toIso8601String(),
            'due_at' => $task->due_at?->toIso8601String(),
            'estimated_minutes' => $task->estimated_minutes === null ? null : (int) $task->estimated_minutes,
        ];
    }

    /**
     * The other guest's first name, or the booking's code: enough to know
     * whose stay it is without a guest's full details.
     */
    private static function who(Reservation $reservation): string
    {
        $reservation->loadMissing('guest');
        $first = trim((string) $reservation->guest?->first_name);

        if ($first !== '' && mb_strtolower($first) !== 'guest') {
            return $first;
        }

        return (string) ($reservation->confirmation_code ?: $reservation->external_confirmation_code ?: 'another booking');
    }
}
