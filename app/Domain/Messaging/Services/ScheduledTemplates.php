<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Channels\Support\GoLive;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\MessageTemplate;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Messaging\Models\ScheduledTemplateActivation;
use App\Domain\Messaging\Support\ScheduleTiming;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use App\Domain\WhatsApp\Support\WhatsApp;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Templates that queue a message for each guest at a point of their stay.
 *
 * A template written for a property ("the day before check-in at 10:00: your
 * arrival details") is switched on for one or more properties by a person,
 * after a preview of who would get it. From then on every upcoming booking on
 * those properties gets an ordinary scheduled message, in that person's name,
 * which staff see in the thread and can change or cancel like any other.
 *
 * The guards, each one on purpose:
 *  - nothing happens for a property until a person switched the template on;
 *  - never a stay that is over, a booking that is not confirmed, or a time
 *    that has passed;
 *  - never a thread that is history: one whose last message is from before
 *    go-live ({@see GoLive}) is left alone, as the automatic replies leave it;
 *  - once per booking per template, enforced by a unique key, however often
 *    it runs;
 *  - a message somebody edited by hand is theirs: a changed booking or an
 *    edited template does not overwrite it.
 */
class ScheduledTemplates
{
    public const QUEUE = 'queue';

    public const ALREADY_QUEUED = 'already_queued';

    public const HISTORY = 'history';

    public const TIME_PASSED = 'time_passed';

    public const NO_CONVERSATION = 'no_conversation';

    public const NOT_STAYING = 'not_staying';

    /** Bookings that still have a stay to send to. */
    private const LIVE = [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value];

    /** A message about one of these is still worth sending. */
    private const SENDABLE = [
        ReservationStatus::Confirmed->value,
        ReservationStatus::CheckedIn->value,
        ReservationStatus::CheckedOut->value,
    ];

    public function __construct(private readonly ConversationService $conversations) {}

    /**
     * What switching a template on for these properties would do, without
     * doing it.
     *
     * @param  list<string>  $propertyIds
     * @return array{will_queue: int, skipped: array<string, int>, timing_label: string|null, sample: list<array<string, mixed>>}
     */
    public function preview(MessageTemplate $template, array $propertyIds): array
    {
        $rows = $this->evaluate($template, $propertyIds);
        $skipped = [self::ALREADY_QUEUED => 0, self::HISTORY => 0, self::TIME_PASSED => 0, self::NO_CONVERSATION => 0];
        $sample = [];
        $count = 0;

        foreach ($rows as $row) {
            if ($row['outcome'] === self::NOT_STAYING) {
                continue;
            }

            if ($row['outcome'] !== self::QUEUE) {
                $skipped[$row['outcome']]++;

                continue;
            }

            $count++;

            if (count($sample) < 10 && $row['conversation'] !== null) {
                $reservation = $row['reservation'];
                $sample[] = [
                    'reservation_id' => $reservation->getKey(),
                    'conversation_id' => $row['conversation']->getKey(),
                    'guest_first_name' => $reservation->guest?->first_name,
                    'property_name' => $reservation->property?->name,
                    'check_in' => $reservation->check_in_date?->toDateString(),
                    'check_out' => $reservation->check_out_date?->toDateString(),
                    'send_at' => $row['send_at']?->toIso8601String(),
                    'timezone' => $reservation->property?->timezone,
                    'body' => $this->conversations->renderForConversation($row['conversation'], $template)['body'],
                ];
            }
        }

        return [
            'will_queue' => $count,
            'skipped' => $skipped,
            'timing_label' => $template->scheduleTiming()?->describe(),
            'sample' => $sample,
        ];
    }

    /**
     * Switch a template on for properties, and queue what is due.
     *
     * @param  list<string>  $propertyIds
     * @return int how many messages were queued
     */
    public function activate(MessageTemplate $template, array $propertyIds, User $user): int
    {
        foreach (array_unique($propertyIds) as $propertyId) {
            ScheduledTemplateActivation::query()->updateOrCreate(
                ['message_template_id' => $template->getKey(), 'property_id' => $propertyId],
                [
                    'organization_id' => $template->organization_id,
                    'activated_by_id' => $user->getKey(),
                    'activated_at' => CarbonImmutable::now(),
                    'deactivated_at' => null,
                    'deactivated_by_id' => null,
                ],
            );
        }

        return $this->materialise($template, array_values(array_unique($propertyIds)), $user->getKey());
    }

    /**
     * Switch it off for one property. What it queued and has not gone is
     * cancelled; what has gone stays as the record.
     *
     * @return int how many waiting messages were cancelled
     */
    public function deactivate(MessageTemplate $template, string $propertyId, User $user): int
    {
        ScheduledTemplateActivation::query()
            ->where('message_template_id', $template->getKey())
            ->where('property_id', $propertyId)
            ->active()
            ->update(['deactivated_at' => CarbonImmutable::now(), 'deactivated_by_id' => $user->getKey()]);

        return ScheduledMessage::query()
            ->where('message_template_id', $template->getKey())
            ->where('status', ScheduledMessage::STATUS_PENDING)
            ->whereHas('reservation', fn ($query) => $query->where('property_id', $propertyId))
            ->update([
                'status' => ScheduledMessage::STATUS_CANCELLED,
                'cancelled_at' => CarbonImmutable::now(),
                'cancelled_by_id' => $user->getKey(),
            ]);
    }

    /**
     * Queue the template's message for every booking that should have one
     * and does not yet.
     *
     * @param  list<string>  $propertyIds
     */
    public function materialise(MessageTemplate $template, array $propertyIds, ?string $authorId): int
    {
        $timing = $template->scheduleTiming();

        if ($timing === null) {
            return 0;
        }

        $queued = 0;

        foreach ($this->evaluate($template, $propertyIds) as $row) {
            if ($row['outcome'] !== self::QUEUE || $row['conversation'] === null || $row['send_at'] === null) {
                continue;
            }

            try {
                // One statement, so the unique key decides a race between two
                // runs rather than a check made a moment earlier.
                DB::transaction(fn () => ScheduledMessage::query()->create([
                    'organization_id' => $template->organization_id,
                    'conversation_id' => $row['conversation']->getKey(),
                    'created_by_id' => $authorId,
                    'reservation_id' => $row['reservation']->getKey(),
                    'message_template_id' => $template->getKey(),
                    'timing' => $timing->toArray(),
                    'body' => $this->conversations->renderForConversation($row['conversation'], $template)['body'],
                    'send_at' => $row['send_at'],
                ]));
                $queued++;
            } catch (UniqueConstraintViolationException) {
                continue;
            }
        }

        return $queued;
    }

    /**
     * Keep waiting messages true to their booking.
     *
     * A booking that moved takes its messages with it; one that was
     * cancelled takes them away; one whose new time has already passed is
     * marked as not sent, with why, rather than sent late. Anything a person
     * edited by hand is left exactly as they left it.
     *
     * @return array{moved: int, cancelled: int, expired: int}
     */
    public function reconcile(): array
    {
        $result = ['moved' => 0, 'cancelled' => 0, 'expired' => 0];
        $now = CarbonImmutable::now();

        $waiting = ScheduledMessage::query()
            ->where('status', ScheduledMessage::STATUS_PENDING)
            ->whereNotNull('reservation_id')
            ->whereNull('edited_at')
            ->with(['reservation.property', 'reservation.guest', 'template', 'conversation.guest', 'conversation.property'])
            ->limit(2000)
            ->get();

        foreach ($waiting as $scheduled) {
            $reservation = $scheduled->reservation;

            if ($reservation === null) {
                continue;
            }

            $scheduled->conversation?->setRelation('reservation', $reservation);

            $status = $reservation->status instanceof ReservationStatus ? $reservation->status->value : (string) $reservation->status;

            if (! in_array($status, self::SENDABLE, true)) {
                $result['cancelled'] += $this->claim($scheduled, [
                    'status' => ScheduledMessage::STATUS_CANCELLED,
                    'cancelled_at' => $now,
                ]);

                continue;
            }

            $timing = $scheduled->template?->scheduleTiming() ?? $scheduled->timingRule();

            if ($timing === null) {
                continue;
            }

            $sendAt = $timing->momentFor($reservation);
            $changes = [];

            if ($sendAt !== null && ! $sendAt->equalTo($scheduled->send_at)) {
                if ($sendAt->lessThanOrEqualTo($now)) {
                    $result['expired'] += $this->claim($scheduled, [
                        'status' => ScheduledMessage::STATUS_FAILED,
                        'failure_reason' => "Not sent: the booking's dates changed and its new time has already passed.",
                    ]);

                    continue;
                }

                $changes['send_at'] = $sendAt;
                $changes['timing'] = $timing->toArray();
            }

            // A template edited since, or a guest's name corrected: the words
            // follow, as long as nobody rewrote them by hand.
            if ($scheduled->template !== null && $scheduled->conversation !== null) {
                $body = $this->conversations->renderForConversation($scheduled->conversation, $scheduled->template)['body'];

                if ($body !== $scheduled->body) {
                    $changes['body'] = $body;
                }
            }

            if ($changes !== []) {
                $this->claim($scheduled, $changes);
                $result['moved'] += isset($changes['send_at']) ? 1 : 0;
            }
        }

        return $result;
    }

    /**
     * Each booking on these properties, and what the template would do for it.
     *
     * @param  list<string>  $propertyIds
     * @return list<array{reservation: Reservation, conversation: Conversation|null, send_at: CarbonImmutable|null, outcome: string}>
     */
    public function evaluate(MessageTemplate $template, array $propertyIds): array
    {
        $timing = $template->scheduleTiming();

        if ($timing === null || $propertyIds === []) {
            return [];
        }

        $now = CarbonImmutable::now();
        $goLive = GoLive::at();

        $reservations = Reservation::query()
            ->whereIn('property_id', $propertyIds)
            ->whereIn('status', self::LIVE)
            // Narrowed by date first: a stay that ended before yesterday has
            // nothing left to be sent about.
            ->where('check_out_date', '>=', $now->subDay()->toDateString())
            ->with(['property', 'guest'])
            ->orderBy('check_in_date')
            ->limit(1000)
            ->get();

        $already = ScheduledMessage::query()
            ->where('message_template_id', $template->getKey())
            ->whereIn('reservation_id', $reservations->modelKeys())
            ->pluck('reservation_id')
            ->flip();

        $threads = Conversation::query()
            ->whereIn('reservation_id', $reservations->modelKeys())
            ->where('participant_type', 'guest')
            // The booking's own threads, not a WhatsApp chat linked to it.
            ->where(fn ($query) => $query->whereNull('channel')->orWhere('channel', '!=', WhatsApp::CHANNEL))
            // The channel's own thread first, then the most recent.
            ->orderByRaw('CASE WHEN external_thread_id IS NULL THEN 1 ELSE 0 END')
            ->orderByRaw('last_message_at DESC NULLS LAST')
            ->with(['guest', 'property'])
            ->get()
            ->unique('reservation_id')
            ->keyBy('reservation_id');

        $rows = [];

        foreach ($reservations as $reservation) {
            $sendAt = $timing->momentFor($reservation);
            $conversation = $threads->get($reservation->getKey());
            $conversation?->setRelation('reservation', $reservation);

            $outcome = match (true) {
                $timing->anchor === ScheduleTiming::ANCHOR_ABSOLUTE && ! $this->staying($reservation, $sendAt) => self::NOT_STAYING,
                $already->has($reservation->getKey()) => self::ALREADY_QUEUED,
                $sendAt === null || $sendAt->lessThanOrEqualTo($now->addMinute()) => self::TIME_PASSED,
                $conversation === null => self::NO_CONVERSATION,
                $this->isHistory($conversation, $goLive) => self::HISTORY,
                default => self::QUEUE,
            };

            $rows[] = ['reservation' => $reservation, 'conversation' => $conversation, 'send_at' => $sendAt, 'outcome' => $outcome];
        }

        return $rows;
    }

    /**
     * A thread whose last word is from before go-live is history, and stays
     * that way until the guest or staff write again.
     */
    private function isHistory(Conversation $conversation, CarbonImmutable $goLive): bool
    {
        $last = $conversation->last_message_at ?? $conversation->created_at;

        return $last === null || CarbonImmutable::parse($last)->lessThan($goLive);
    }

    /** A fixed date reaches the guests staying on it, nobody else. */
    private function staying(Reservation $reservation, ?CarbonImmutable $moment): bool
    {
        if ($moment === null || $reservation->property === null) {
            return false;
        }

        $day = $moment->setTimezone($reservation->property->timezone ?: (string) config('app.timezone'))->toDateString();

        return $day >= $reservation->check_in_date->toDateString() && $day <= $reservation->check_out_date->toDateString();
    }

    /**
     * Change a message only if it is still waiting, so a send or a cancel
     * that won a moment ago is never undone.
     *
     * @param  array<string, mixed>  $changes
     */
    private function claim(ScheduledMessage $scheduled, array $changes): int
    {
        if (isset($changes['timing']) && is_array($changes['timing'])) {
            $changes['timing'] = json_encode($changes['timing']);
        }

        return ScheduledMessage::query()
            ->whereKey($scheduled->getKey())
            ->where('status', ScheduledMessage::STATUS_PENDING)
            ->whereNull('edited_at')
            ->update($changes + ['updated_at' => CarbonImmutable::now()]);
    }
}
