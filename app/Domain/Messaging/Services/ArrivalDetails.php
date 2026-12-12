<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Agents\Services\PropertyKnowledge;
use App\Domain\Locks\Models\AccessCode;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Messaging\Support\AttentionQueue;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Where a booking's arrival details (the door code and how to get in) stand,
 * for the guest sidebar: sent and when, queued, held back and why, nothing
 * on file, or not sent yet and how soon the guest arrives.
 *
 * Never the code itself: this says whether it went, not what it is.
 *
 * "Sent" is the inbox queue's rule ({@see AttentionQueue::arrivalDetailsSentSql()}):
 * a message from a template carrying the door code or the arrival
 * instructions went out. "Held back" is the agent's own policy
 * ({@see PropertyKnowledge::reasonsToWithhold()}): not confirmed, a balance
 * outstanding, payment not verified for a channel booking.
 *
 * Three queries, whatever the thread holds.
 */
final class ArrivalDetails
{
    public const SENT = 'sent';

    public const SCHEDULED = 'scheduled';

    public const WITHHELD = 'withheld';

    public const NO_CODE = 'no_code';

    public const NOT_SENT = 'not_sent';

    public const ENDED = 'ended';

    public const NO_BOOKING = 'no_booking';

    public const RULE = 'Counted as sent when a message from a template that carries the door code or the arrival instructions went out to the guest. A code typed into a reply by hand is not recognised.';

    public function __construct(private readonly PropertyKnowledge $knowledge) {}

    /**
     * @return array{state: string, at: string|null, arrives_in_days: int|null, withheld: string|null, reasons: list<string>, rule: string}
     */
    public function status(?Reservation $reservation): array
    {
        $result = fn (string $state, ?string $at = null, ?int $days = null, ?string $withheld = null, array $reasons = []): array => [
            'state' => $state,
            'at' => $at,
            'arrives_in_days' => $days,
            'withheld' => $withheld,
            'reasons' => array_values($reasons),
            'rule' => self::RULE,
        ];

        if ($reservation === null) {
            return $result(self::NO_BOOKING);
        }

        $reservation->loadMissing('property');
        $property = $reservation->property;
        $zone = $property?->timezone ?? 'UTC';
        $today = CarbonImmutable::now($zone)->startOfDay();
        $arrival = CarbonImmutable::parse($reservation->check_in_date->toDateString(), $zone);
        $departure = CarbonImmutable::parse($reservation->check_out_date->toDateString(), $zone);
        $days = (int) $today->diffInDays($arrival, false);

        $sentAt = $this->sentAt($reservation);

        if ($sentAt !== null) {
            return $result(self::SENT, $sentAt->toIso8601String(), $days);
        }

        if ($today->greaterThan($departure)) {
            return $result(self::ENDED, null, $days);
        }

        [$withheld, $reasons] = $this->withheld($reservation);

        if ($withheld !== null) {
            return $result(self::WITHHELD, null, $days, $withheld, $reasons);
        }

        if (! $this->hasSomethingToSend($reservation)) {
            return $result(self::NO_CODE, null, $days);
        }

        $queued = $this->queuedFor($reservation);

        if ($queued !== null) {
            return $result(self::SCHEDULED, $queued->toIso8601String(), $days);
        }

        return $result(self::NOT_SENT, null, $days);
    }

    private function sentAt(Reservation $reservation): ?CarbonImmutable
    {
        [$sql, $bindings] = AttentionQueue::arrivalDetailsSentAtSql('?');
        // The booking's id goes where each source names its column.
        $bindings = [$reservation->getKey(), ...array_slice($bindings, 0, 2), $reservation->getKey(), ...array_slice($bindings, 2)];
        $at = DB::selectOne('SELECT '.$sql.' AS sent_at', $bindings)?->sent_at;

        return $at === null ? null : CarbonImmutable::parse($at);
    }

    /**
     * The agent's reasons to hold the details back, short of the timing ones
     * (the day-before rule and a finished stay are said another way here).
     *
     * @return array{0: string|null, 1: list<string>}
     */
    private function withheld(Reservation $reservation): array
    {
        $status = $reservation->status;
        $key = match (true) {
            ! in_array($status, [ReservationStatus::Confirmed, ReservationStatus::CheckedIn], true) => 'not_confirmed',
            (int) $reservation->balance_due > 0 => 'balance_unpaid',
            $reservation->source === 'hostex' && $reservation->balance_due === null => 'payment_unverified',
            default => null,
        };

        if ($key === null) {
            return [null, []];
        }

        $reasons = array_values(array_filter(
            $this->knowledge->reasonsToWithhold($reservation),
            fn (string $reason): bool => ! str_starts_with($reason, 'Arrival is ') && $reason !== 'The stay has ended.',
        ));

        return [$key, $reasons];
    }

    /**
     * A door code, arrival instructions or a working smart-lock code on
     * file. Read to see whether they exist; never returned.
     */
    private function hasSomethingToSend(Reservation $reservation): bool
    {
        $property = $reservation->property;

        if ($property !== null && (trim((string) $property->door_code) !== '' || trim((string) $property->check_in_instructions) !== '')) {
            return true;
        }

        return AccessCode::query()
            ->where('reservation_id', $reservation->getKey())
            ->where('status', AccessCode::ACTIVE)
            ->where('is_simulated', false)
            ->exists();
    }

    /** When a scheduled arrival message is due to go, if one is waiting. */
    private function queuedFor(Reservation $reservation): ?CarbonImmutable
    {
        $at = ScheduledMessage::query()
            ->where('scheduled_messages.reservation_id', $reservation->getKey())
            ->where('scheduled_messages.status', ScheduledMessage::STATUS_PENDING)
            ->join('message_templates', 'message_templates.id', '=', 'scheduled_messages.message_template_id')
            ->where(function ($query): void {
                foreach (AttentionQueue::ARRIVAL_PLACEHOLDERS as $placeholder) {
                    $query->orWhere('message_templates.body', 'like', '%'.addcslashes($placeholder, '%_\\').'%');
                }
            })
            ->min('scheduled_messages.send_at');

        return $at === null ? null : CarbonImmutable::parse($at);
    }
}
