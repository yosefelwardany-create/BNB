<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Services;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Reservations\Exceptions\AdjustmentRefusedException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAdjustment;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Changes to a booking that staff work out here: new dates, guests or a
 * price, and what is done about them.
 *
 * Channex documents no host-initiated alteration, so Habitat cannot place a
 * change request on Airbnb. What it does:
 *
 * - works the new price out ({@see BookedRate}) and saves the adjustment as a
 *   draft or as proposed;
 * - gives staff the exact numbers to copy and a link to the reservation on
 *   Airbnb, where they send the change request (Airbnb sends it to the guest);
 * - posts a courteous message in the guest's Channex thread saying a change
 *   request is coming and what it contains, only when a person confirmed the
 *   text ({@see notifyGuest()}).
 *
 * For a booking that is not an Airbnb booking through Channex, sending is not
 * supported; the draft and the numbers are still there.
 */
class ReservationAdjustments
{
    public const AIRBNB_SENDS = 'Airbnb sends the change request to the guest; Habitat cannot place it for you.';

    public const NOT_SUPPORTED = 'Sending a change request is not supported for this channel.';

    private const AIRBNB_RESERVATION_URL = 'https://www.airbnb.com/hosting/reservations/details/';

    public function __construct(
        private readonly BookedRate $rates,
        private readonly ConversationService $conversations,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * What can be done about a change to this booking, on its channel.
     *
     * @return array{source: string, booking_channel: string, supported: bool, notice: string, airbnb_url: ?string, airbnb_url_missing: ?string, can_message_guest: bool, message_unsupported_reason: ?string, can_resolve_alterations: bool, conversation_id: ?string}
     */
    public function channelFor(Reservation $reservation): array
    {
        $site = $reservation->bookingChannel();
        $isAirbnb = $site === 'airbnb';
        $throughChannex = $this->throughChannex($reservation);
        $supported = $isAirbnb && $throughChannex;
        $code = self::airbnbCode($reservation);
        $thread = $supported ? $this->threadFor($reservation) : null;

        $messageReason = match (true) {
            ! $supported => self::NOT_SUPPORTED,
            $thread === null => 'There is no Channex conversation with this guest yet, so no message can be posted here. Tell them on Airbnb.',
            default => null,
        };

        return [
            'source' => (string) $reservation->source,
            'booking_channel' => $site,
            'supported' => $supported,
            'notice' => $supported ? self::AIRBNB_SENDS : self::NOT_SUPPORTED,
            'airbnb_url' => $isAirbnb && $code !== null ? self::AIRBNB_RESERVATION_URL.rawurlencode($code) : null,
            'airbnb_url_missing' => $isAirbnb && $code === null
                ? 'Airbnb\'s confirmation code for this booking is not stored, so it cannot be opened on Airbnb from here. Find it on Airbnb by the guest\'s name and dates.'
                : null,
            'can_message_guest' => $messageReason === null,
            'message_unsupported_reason' => $messageReason,
            'can_resolve_alterations' => $throughChannex,
            'conversation_id' => $thread?->getKey(),
        ];
    }

    /**
     * What a change comes to, without saving anything.
     *
     * @param  array{check_in: string, check_out: string, guests?: ?int, total?: ?int, nightly_rate?: ?int}  $input  amounts in minor units
     * @return array<string, mixed>
     *
     * @throws AdjustmentRefusedException
     */
    public function preview(Reservation $reservation, array $input): array
    {
        $checkIn = CarbonImmutable::parse($input['check_in'])->startOfDay();
        $checkOut = CarbonImmutable::parse($input['check_out'])->startOfDay();
        $booked = $this->rates->for($reservation);

        try {
            $preview = BookedRate::preview(
                $booked,
                (int) $checkIn->diffInDays($checkOut, false),
                $input['total'] ?? null,
                $input['nightly_rate'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            throw new AdjustmentRefusedException($e->getMessage());
        }

        return $preview + [
            'check_in' => $checkIn->toDateString(),
            'check_out' => $checkOut->toDateString(),
            'guests' => $input['guests'] ?? $reservation->totalGuests(),
            'currency' => $booked['currency'],
            'booked' => $booked,
        ];
    }

    /**
     * Save a change as a draft, or as proposed. Sends nothing.
     *
     * @param  array{check_in: string, check_out: string, guests?: ?int, total?: ?int, nightly_rate?: ?int, note?: ?string}  $input
     *
     * @throws AdjustmentRefusedException
     */
    public function create(Reservation $reservation, array $input, User $user, string $status = ReservationAdjustment::PROPOSED): ReservationAdjustment
    {
        if (! in_array($status, [ReservationAdjustment::DRAFT, ReservationAdjustment::PROPOSED], true)) {
            throw new AdjustmentRefusedException('A new adjustment is saved as a draft or as proposed.');
        }

        if ($reservation->status->isCancelled() || $reservation->status->isEnquiry()) {
            throw new AdjustmentRefusedException('Only a booking can be adjusted: this one is '.mb_strtolower($reservation->status->label()).'.');
        }

        $preview = $this->preview($reservation, $input);
        $booked = $preview['booked'];

        $adjustment = ReservationAdjustment::query()->create([
            'organization_id' => $reservation->organization_id,
            'reservation_id' => $reservation->getKey(),
            'status' => $status,
            'currency' => $booked['currency'],
            'before_check_in' => $reservation->check_in_date->toDateString(),
            'before_check_out' => $reservation->check_out_date->toDateString(),
            'before_guests' => $reservation->totalGuests(),
            'before_total' => $booked['total'],
            'before_nightly_rate' => $booked['nightly_rate'],
            'proposed_check_in' => $preview['check_in'],
            'proposed_check_out' => $preview['check_out'],
            'proposed_guests' => $preview['guests'],
            'proposed_total' => $preview['total'],
            'proposed_nightly_rate' => $preview['nightly_rate'],
            'extras' => $preview['extras'],
            'price_basis' => $preview['price_basis'],
            'note' => isset($input['note']) && trim((string) $input['note']) !== '' ? trim((string) $input['note']) : null,
            'created_by_id' => $user->getKey(),
            'metadata' => ['formula' => $preview['formula'], 'booked_formula' => $booked['formula']],
        ]);

        $this->audit->record(
            action: 'reservation.adjustment.created',
            subject: $adjustment,
            newValues: ['status' => $status, 'check_in' => $preview['check_in'], 'check_out' => $preview['check_out'], 'total' => $preview['total']],
        );

        return $adjustment;
    }

    /**
     * Move an adjustment on: a draft proposed, the guest's answer on Airbnb
     * recorded, or one withdrawn. Sends nothing.
     *
     * @throws AdjustmentRefusedException
     */
    public function setStatus(ReservationAdjustment $adjustment, string $status, User $user): ReservationAdjustment
    {
        $allowed = match ($adjustment->status) {
            ReservationAdjustment::DRAFT => [ReservationAdjustment::PROPOSED, ReservationAdjustment::CANCELLED],
            ReservationAdjustment::PROPOSED, ReservationAdjustment::GUEST_NOTIFIED => [
                ReservationAdjustment::ACCEPTED, ReservationAdjustment::DECLINED, ReservationAdjustment::CANCELLED,
            ],
            default => [],
        };

        if (! in_array($status, $allowed, true)) {
            throw new AdjustmentRefusedException(sprintf(
                'An adjustment that is %s cannot become %s.',
                mb_strtolower(ReservationAdjustment::LABELS[$adjustment->status] ?? $adjustment->status),
                mb_strtolower(ReservationAdjustment::LABELS[$status] ?? $status),
            ));
        }

        $previous = $adjustment->status;
        $closing = in_array($status, [ReservationAdjustment::ACCEPTED, ReservationAdjustment::DECLINED, ReservationAdjustment::CANCELLED], true);

        $adjustment->forceFill([
            'status' => $status,
            'resolved_at' => $closing ? now() : null,
            'resolved_by_id' => $closing ? $user->getKey() : null,
        ])->save();

        $this->audit->record(
            action: 'reservation.adjustment.'.$status,
            subject: $adjustment,
            oldValues: ['status' => $previous],
            newValues: ['status' => $status],
        );

        return $adjustment;
    }

    /**
     * The courtesy message, filled in with the numbers, for staff to read and
     * edit before anything is sent.
     */
    public function courtesyMessage(ReservationAdjustment $adjustment): string
    {
        $reservation = $adjustment->reservation;
        $name = trim((string) $reservation?->guest?->first_name);
        $greeting = $name === '' || mb_strtolower($name) === 'guest' ? 'Hello,' : 'Hello '.$name.',';
        $currency = $adjustment->currency;
        $nights = $adjustment->proposedNights();

        $lines = [
            $greeting,
            '',
            'We are sending you a change request through Airbnb for your stay. It will show:',
            '',
            sprintf(
                '• Dates: %s to %s (%s)',
                $adjustment->proposed_check_in->format('D j M Y'),
                $adjustment->proposed_check_out->format('D j M Y'),
                BookedRate::nightsText($nights),
            ),
        ];

        if ($adjustment->proposed_guests !== null) {
            $lines[] = sprintf('• Guests: %d', $adjustment->proposed_guests);
        }

        $lines[] = sprintf(
            '• New total: %s %s (was %s %s)',
            $currency,
            BookedRate::format($adjustment->proposed_total, $currency),
            $currency,
            BookedRate::format($adjustment->before_total, $currency),
        );
        $lines[] = '';
        $lines[] = 'Airbnb will send it to you to review, and nothing changes until you accept it there. If anything looks wrong, just reply here.';

        return implode("\n", $lines);
    }

    /**
     * The numbers to type into Airbnb's change request, exactly.
     */
    public function copyText(ReservationAdjustment $adjustment): string
    {
        $currency = $adjustment->currency;
        $code = $adjustment->reservation === null ? null : self::airbnbCode($adjustment->reservation);

        return implode("\n", array_filter([
            $code === null ? null : 'Reservation: '.$code,
            sprintf('Check-in: %s', $adjustment->proposed_check_in->toDateString()),
            sprintf('Check-out: %s', $adjustment->proposed_check_out->toDateString()),
            sprintf('Nights: %d', $adjustment->proposedNights()),
            $adjustment->proposed_guests === null ? null : sprintf('Guests: %d', $adjustment->proposed_guests),
            sprintf('New total: %s %s', BookedRate::format($adjustment->proposed_total, $currency), $currency),
            sprintf('Nightly rate: %s %s', BookedRate::format($adjustment->proposed_nightly_rate, $currency), $currency),
            sprintf('Difference: %s%s %s', $adjustment->proposed_total - $adjustment->before_total >= 0 ? '+' : '', BookedRate::format($adjustment->proposed_total - $adjustment->before_total, $currency), $currency),
        ]));
    }

    /**
     * Post the courtesy message in the guest's Channex thread.
     *
     * Only ever called from a person's confirmation, with the text they read
     * and possibly edited. Goes out the way any reply typed in the inbox does
     * ({@see ConversationService::send()}). A message that fails is left in the
     * thread as failed, and the adjustment is not marked as told.
     *
     * @throws AdjustmentRefusedException
     */
    public function notifyGuest(ReservationAdjustment $adjustment, string $body, User $user): ReservationAdjustment
    {
        $reservation = $adjustment->reservation;

        if ($reservation === null) {
            throw new AdjustmentRefusedException('This adjustment\'s booking no longer exists.');
        }

        if (! in_array($adjustment->status, [ReservationAdjustment::DRAFT, ReservationAdjustment::PROPOSED], true)) {
            throw new AdjustmentRefusedException($adjustment->status === ReservationAdjustment::GUEST_NOTIFIED
                ? 'The guest has already been told about this change.'
                : 'This adjustment is closed, so nothing is sent about it.');
        }

        $channel = $this->channelFor($reservation);

        if (! $channel['can_message_guest']) {
            throw new AdjustmentRefusedException((string) $channel['message_unsupported_reason']);
        }

        $conversation = $this->threadFor($reservation);

        if ($conversation === null) {
            throw new AdjustmentRefusedException('There is no Channex conversation with this guest to post in.');
        }

        $message = $this->conversations->send($conversation, [
            'body' => trim($body),
            'transport' => 'channel',
            'metadata' => ['reservation_adjustment_id' => $adjustment->getKey()],
        ]);

        if ($message->status === 'failed') {
            $reason = (string) ($message->failure_reason ?: 'The channel refused it.');
            $adjustment->forceFill([
                'last_error' => mb_substr($reason, 0, 500),
                'conversation_id' => $conversation->getKey(),
            ])->save();

            throw new AdjustmentRefusedException('The message could not be posted: '.$reason);
        }

        $adjustment->forceFill([
            'status' => ReservationAdjustment::GUEST_NOTIFIED,
            'notified_at' => now(),
            'notified_by_id' => $user->getKey(),
            'conversation_id' => $conversation->getKey(),
            'message_id' => $message->getKey(),
            'last_error' => null,
        ])->save();

        $this->audit->record(
            action: 'reservation.adjustment.guest_notified',
            subject: $adjustment,
            newValues: ['message_id' => $message->getKey()],
        );

        return $adjustment;
    }

    /**
     * Airbnb's confirmation code for a booking ("HMABC12345"), when stored.
     */
    public static function airbnbCode(Reservation $reservation): ?string
    {
        foreach ([$reservation->external_confirmation_code, $reservation->external_reservation_id] as $candidate) {
            $code = trim((string) $candidate);

            // A Channex inquiry is kept under its live-feed event, which is no
            // Airbnb reservation, and a link built from one would open nothing.
            if ($code !== '' && preg_match('/^[A-Z0-9]{6,20}$/i', $code) === 1) {
                return strtoupper($code);
            }
        }

        return null;
    }

    private function throughChannex(Reservation $reservation): bool
    {
        if ($reservation->source !== 'channex' || $reservation->channel_account_id === null) {
            return false;
        }

        return $reservation->channelAccount()->where('channel', 'channex')->exists();
    }

    /**
     * The guest's Channex conversation, which a reply reaches through.
     */
    private function threadFor(Reservation $reservation): ?Conversation
    {
        return Conversation::query()
            ->where('reservation_id', $reservation->getKey())
            ->where('participant_type', 'guest')
            ->where('channel', 'channex')
            ->whereNotNull('external_thread_id')
            ->latest('last_message_at')
            ->first();
    }
}
