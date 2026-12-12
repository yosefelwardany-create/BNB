<?php

declare(strict_types=1);

namespace App\Domain\Channels\Services;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Support\GoLive;
use App\Domain\Integrations\Contracts\ChannelAdapterInterface;
use App\Domain\Integrations\Exceptions\ChannexRequestException;
use App\Domain\Integrations\Providers\Channels\ChannexChannelAdapter;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Reservations\Exceptions\AdjustmentRefusedException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Reservations\Models\ReservationRevision;
use App\Domain\Reservations\Services\BookedRate;
use App\Domain\Reservations\Services\ChangeRequests;
use App\Domain\Reservations\Services\ChangeRequestSummary;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * A guest's own request to change an Airbnb booking, as Channex relays it.
 *
 * Arrives as an `alteration_request` webhook or as an event in Channex's live
 * feed (read in the bookings stage of every pull). Either way it is recorded
 * once per live-feed event, linked to its booking and conversation where they
 * can be found, with the dates, guests and price the guest asked for, and left
 * pending for a person.
 *
 * A person accepts or declines it ({@see resolve()}), which calls Channex's
 * `live_feed/{id}/resolve`. Nothing here answers a guest on its own. One that
 * arrived before go-live is history: kept and shown, never notified.
 */
class AlterationRequests
{
    public function __construct(
        private readonly ChannelAdapterRegistry $adapters,
        private readonly Notifier $notifier,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Read the change requests in the connection's live feed.
     *
     * @return array{seen: int, recorded: int}
     *
     * @throws ChannexRequestException
     */
    public function pull(ChannelAccount $account): array
    {
        $events = $this->channex()->alterationRequestEvents($account);
        $recorded = 0;

        foreach ($events as $event) {
            if ($this->record($account, $event)?->wasRecentlyCreated === true) {
                $recorded++;
            }
        }

        return ['seen' => count($events), 'recorded' => $recorded];
    }

    /**
     * The change request an `alteration_request` webhook is about.
     *
     * Read from the live feed when the webhook names its event, and from the
     * webhook's own body otherwise. Null when neither says which request it
     * is or which booking it is for: the live feed is read instead.
     *
     * @param  array<string, mixed>  $body  the webhook's whole body
     */
    public function fromWebhook(ChannelAccount $account, array $body): ?ReservationAlterationRequest
    {
        $payload = is_array($body['payload'] ?? null) ? $body['payload'] : [];
        $eventId = self::text($payload['live_feed_event_id'] ?? null);
        $event = null;

        if ($eventId !== null) {
            try {
                $event = $this->channex()->liveFeedEvent($account, $eventId);
            } catch (ChannexRequestException) {
                $event = null;
            }
        }

        $event ??= [
            'id' => $eventId,
            'event' => 'alteration_request',
            'inserted_at' => self::text($body['timestamp'] ?? null),
            'payload' => $payload,
        ];

        return $this->record($account, $event);
    }

    /**
     * Record one live-feed event (flattened), or bring one already recorded
     * up to date: linked where it was not, and closed if it was answered on
     * Airbnb or in Channex.
     *
     * Idempotent on the live-feed event id, or on Airbnb's alteration id
     * where no event id is known.
     *
     * @param  array<string, mixed>  $event
     */
    public function record(ChannelAccount $account, array $event): ?ReservationAlterationRequest
    {
        $payload = is_array($event['payload'] ?? null) ? $event['payload'] : [];
        $eventId = self::text($event['id'] ?? null);
        $alterationId = self::text($payload['id'] ?? null);
        $stay = ChannexChannelAdapter::stayOf(is_array($payload['bms'] ?? null) ? $payload['bms'] : []);
        $bookingId = $stay['booking_id'] ?? self::text($payload['booking_id'] ?? null);

        // Nothing to tell it apart by, or nothing to say which booking it is
        // about: the live feed is the better source.
        if (($eventId === null && $alterationId === null)
            || ($eventId === null && $bookingId === null && $stay['ota_reservation_code'] === null)) {
            return null;
        }

        $existing = ReservationAlterationRequest::query()
            ->where('channel_account_id', $account->getKey())
            ->where(function ($query) use ($eventId, $alterationId): void {
                if ($eventId !== null) {
                    $query->where('live_feed_event_id', $eventId);
                }

                if ($alterationId !== null) {
                    $query->orWhere(fn ($q) => $q->where('external_alteration_id', $alterationId)
                        ->when($eventId !== null, fn ($inner) => $inner->whereNull('live_feed_event_id')));
                }
            })
            ->first();

        $reservation = $existing?->reservation ?? $this->reservationFor($account, $bookingId, $stay['ota_reservation_code']);
        $conversation = $existing?->conversation ?? $this->conversationFor($account, $reservation, self::text($payload['message_thread_id'] ?? null) ?? $stay['message_thread_id']);
        $closedAs = self::closedAs($payload);

        $requested = array_filter([
            'requested_check_in' => $stay['check_in'],
            'requested_check_out' => $stay['check_out'],
            'requested_guests' => $stay['guests'],
            'requested_total' => $stay['total'],
            'requested_nightly_rate' => $stay['nightly_rate'],
        ], static fn (mixed $value): bool => $value !== null);

        if ($existing !== null) {
            $existing->forceFill(array_filter([
                'live_feed_event_id' => $existing->live_feed_event_id ?? $eventId,
                'external_alteration_id' => $existing->external_alteration_id ?? $alterationId,
                'external_booking_id' => $existing->external_booking_id ?? $bookingId,
                'reservation_id' => $existing->reservation_id ?? $reservation?->getKey(),
                'conversation_id' => $existing->conversation_id ?? $conversation?->getKey(),
            ], static fn (mixed $value): bool => $value !== null));

            foreach ($requested as $column => $value) {
                $existing->{$column} ??= $value;
            }

            if ($existing->isPending() && $closedAs !== null) {
                $existing->forceFill([
                    'status' => $closedAs,
                    'resolved_at' => now(),
                    'resolution_source' => ReservationAlterationRequest::RESOLVED_ON_CHANNEL,
                ]);
            }

            $existing->save();

            return $existing;
        }

        $receivedAt = self::moment(self::text($event['inserted_at'] ?? null)) ?? CarbonImmutable::now();
        $isHistory = $receivedAt->lessThan(GoLive::at());
        $figures = $this->figures($reservation, $stay);

        $request = ReservationAlterationRequest::query()->create(array_merge([
            'organization_id' => $account->organization_id,
            'channel_account_id' => $account->getKey(),
            'reservation_id' => $reservation?->getKey(),
            'conversation_id' => $conversation?->getKey(),
            'live_feed_event_id' => $eventId,
            'external_alteration_id' => $alterationId,
            'external_booking_id' => $bookingId,
            'status' => $closedAs ?? ReservationAlterationRequest::PENDING,
            'currency' => $stay['currency'] ?? ($reservation === null ? null : BookedRate::currencyOf($reservation)),
            'current_check_in' => $reservation?->check_in_date->toDateString(),
            'current_check_out' => $reservation?->check_out_date->toDateString(),
            'current_guests' => $reservation?->totalGuests(),
            'current_total' => $reservation === null ? null : self::totalOf($reservation),
            'received_at' => $receivedAt,
            'is_history' => $isHistory,
            'resolved_at' => $closedAs === null ? null : now(),
            'resolution_source' => $closedAs === null ? null : ReservationAlterationRequest::RESOLVED_ON_CHANNEL,
            // What the request said, without the guest's contact details or
            // card: the booking summary is all the screens need.
            'payload' => array_filter([
                'live_feed_event_id' => $eventId,
                'alteration_id' => $alterationId,
                'resolved' => $payload['resolved'] ?? null,
                'resolution' => self::text($payload['resolution'] ?? null) ?? self::text($payload['status'] ?? null),
                'booking' => array_filter($stay, static fn (mixed $value): bool => $value !== null),
            ], static fn (mixed $value): bool => $value !== null && $value !== []),
        ], $figures, $requested));

        if ($request->isPending() && ! $isHistory) {
            $this->tellStaff($request, $reservation, $conversation);
        }

        return $request;
    }

    /**
     * The change requests of one booking, newest first, linking any that
     * arrived before the booking could be found.
     *
     * @return Collection<int, ReservationAlterationRequest>
     */
    public function forReservation(Reservation $reservation): Collection
    {
        $bookingId = $reservation->source_metadata['channex_booking_id'] ?? null;
        $codes = array_values(array_filter([$reservation->external_reservation_id, $reservation->external_confirmation_code]));

        if ($reservation->channel_account_id !== null && (is_string($bookingId) || $codes !== [])) {
            ReservationAlterationRequest::query()
                ->whereNull('reservation_id')
                ->where('channel_account_id', $reservation->channel_account_id)
                ->where(function ($query) use ($bookingId, $codes): void {
                    if (is_string($bookingId) && $bookingId !== '') {
                        $query->where('external_booking_id', $bookingId);
                    }

                    foreach ($codes as $code) {
                        $query->orWhere('payload->booking->ota_reservation_code', $code);
                    }
                })
                ->update(['reservation_id' => $reservation->getKey()]);
        }

        return ReservationAlterationRequest::query()
            ->with(['resolvedBy', 'createdBy', 'reservation.property', 'channelAccount'])
            ->where('reservation_id', $reservation->getKey())
            ->orderByDesc('received_at')
            ->get();
    }

    /**
     * Why this request cannot be answered from Habitat, or null when it can.
     */
    public function cannotResolve(ReservationAlterationRequest $request): ?string
    {
        if (! $request->isPending()) {
            return 'It has been answered.';
        }

        $account = $request->channelAccount;

        if ($account === null || $account->channel !== 'channex'
            || ! $this->adapters->make('channex')->supports(ChannelAdapterInterface::CAPABILITY_RESOLVE_ALTERATIONS)) {
            return 'This change request did not come through Channex. Answer it on Airbnb.';
        }

        if ($request->live_feed_event_id === null) {
            return 'Channex did not say which live-feed event this is, so it can only be answered on Airbnb.';
        }

        return null;
    }

    /**
     * Accept or decline a guest's change request, as a person decided.
     *
     * Channex's answer decides the outcome: on an error the reason is kept on
     * the request, which stays pending, and the error is raised so the person
     * sees it. Never called by anything but a person's confirmation.
     *
     * @throws AdjustmentRefusedException
     */
    public function resolve(ReservationAlterationRequest $request, bool $accept, User $user): ReservationAlterationRequest
    {
        $reason = $this->cannotResolve($request);

        if ($reason !== null) {
            throw new AdjustmentRefusedException($reason);
        }

        try {
            $this->channex()->resolveAlteration($request->channelAccount, (string) $request->live_feed_event_id, $accept);
        } catch (ChannexRequestException $e) {
            $request->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500)])->save();

            throw new AdjustmentRefusedException('Channex did not take the answer, so the request is still waiting: '.$e->getMessage());
        }

        $status = $accept ? ReservationAlterationRequest::ACCEPTED : ReservationAlterationRequest::DECLINED;

        $request->forceFill([
            'status' => $status,
            'resolved_at' => now(),
            'resolved_by_id' => $user->getKey(),
            'resolution_source' => ReservationAlterationRequest::RESOLVED_IN_HABITAT,
            'last_error' => null,
        ])->save();

        $this->audit->record(
            action: 'reservation.alteration_request.'.$status,
            subject: $request,
            oldValues: ['status' => ReservationAlterationRequest::PENDING],
            newValues: ['status' => $status],
        );

        return $request;
    }

    private function tellStaff(ReservationAlterationRequest $request, ?Reservation $reservation, ?Conversation $conversation): void
    {
        $reservation?->loadMissing('property');
        $property = $reservation?->property?->name;
        $dates = $request->requested_check_in !== null && $request->requested_check_out !== null
            ? sprintf('New dates asked for: %s to %s. ', $request->requested_check_in->format('j M Y'), $request->requested_check_out->format('j M Y'))
            : '';

        $this->notifier->notifyPermissionHolders(
            organizationId: $request->organization_id,
            permission: 'messages.view',
            type: 'reservation.alteration_request',
            title: sprintf('A guest asked to change their booking%s', $property === null ? '' : ' at '.$property),
            body: ChangeRequestSummary::line($request).'. '.$dates.'Accept or decline it here or in the thread; nothing is answered automatically.',
            subject: $request,
            url: $conversation !== null ? '/inbox?conversation='.$conversation->getKey() : '/reservations',
            priority: 'high',
            icon: 'calendar-clock',
            data: array_filter([
                'reservation_id' => $reservation?->getKey(),
                'conversation_id' => $conversation?->getKey(),
                'alteration_request_id' => $request->getKey(),
            ]),
        );

        $request->forceFill(['notified_at' => now()])->save();
    }

    /**
     * The payout before and after, and where the price came from: Airbnb's
     * own figures where the request carries them, estimated here at the
     * booked nightly rate where it does not.
     *
     * @param  array<string, mixed>  $stay  the booking as the guest wants it
     * @return array<string, mixed>
     */
    private function figures(?Reservation $reservation, array $stay): array
    {
        if ($reservation === null) {
            return [
                'price_source' => $stay['total'] === null ? null : ReservationAlterationRequest::PRICE_CHANNEL,
                'requested_payout' => $stay['payout'],
                'metadata' => $stay['payout'] === null ? null : ['payout_source' => ReservationAlterationRequest::PRICE_CHANNEL],
            ];
        }

        try {
            $booked = app(BookedRate::class)->for($reservation);
        } catch (\Throwable) {
            return ['price_source' => $stay['total'] === null ? null : ReservationAlterationRequest::PRICE_CHANNEL];
        }

        $total = $stay['total'];
        $source = $total === null ? null : ReservationAlterationRequest::PRICE_CHANNEL;
        $formula = null;

        if ($total === null && is_string($stay['check_in']) && is_string($stay['check_out'])) {
            try {
                $preview = BookedRate::preview($booked, (int) CarbonImmutable::parse($stay['check_in'])->diffInDays(CarbonImmutable::parse($stay['check_out'])));
                $total = $preview['total'];
                $formula = $preview['formula'];
                $source = ReservationAlterationRequest::PRICE_ESTIMATED;
            } catch (\InvalidArgumentException) {
                $total = null;
            }
        }

        [$payout, $payoutSource] = $stay['payout'] !== null
            ? [$stay['payout'], ReservationAlterationRequest::PRICE_CHANNEL]
            : ChangeRequests::payoutFor(self::totalOf($reservation), $booked['payout'], $total, $source);

        return array_filter([
            'current_payout' => $booked['payout'],
            'requested_payout' => $payout,
            'requested_total' => $stay['total'] === null ? $total : null,
            'price_source' => $source,
            'metadata' => array_filter(['payout_source' => $payoutSource, 'formula' => $formula]) ?: null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    private function reservationFor(ChannelAccount $account, ?string $bookingId, ?string $code): ?Reservation
    {
        $base = Reservation::query()->where('channel_account_id', $account->getKey());

        if ($bookingId !== null) {
            $found = (clone $base)->where('source_metadata->channex_booking_id', $bookingId)->first();

            if ($found !== null) {
                return $found;
            }

            $viaRevision = ReservationRevision::query()->where('external_booking_id', $bookingId)->value('reservation_id');

            if (is_string($viaRevision)) {
                $found = (clone $base)->whereKey($viaRevision)->first();

                if ($found !== null) {
                    return $found;
                }
            }
        }

        if ($code !== null) {
            return (clone $base)
                ->where(fn ($query) => $query->where('external_reservation_id', $code)->orWhere('external_confirmation_code', $code))
                ->first();
        }

        return null;
    }

    private function conversationFor(ChannelAccount $account, ?Reservation $reservation, ?string $threadId): ?Conversation
    {
        if ($threadId !== null) {
            $found = Conversation::query()
                ->where('channel_account_id', $account->getKey())
                ->where('external_thread_id', $threadId)
                ->first();

            if ($found !== null) {
                return $found;
            }
        }

        if ($reservation === null) {
            return null;
        }

        return Conversation::query()
            ->where('reservation_id', $reservation->getKey())
            ->where('participant_type', 'guest')
            ->orderByRaw('external_thread_id IS NULL')
            ->first();
    }

    /**
     * How a request was closed on Airbnb or in Channex, when the event says
     * it was: `resolved` with `resolution` "accepted", or `status` ACCEPTED,
     * DECLINED or CANCELED.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function closedAs(array $payload): ?string
    {
        $word = mb_strtolower((string) (self::text($payload['resolution'] ?? null) ?? self::text($payload['status'] ?? null) ?? ''));

        $status = match (true) {
            str_starts_with($word, 'accept') => ReservationAlterationRequest::ACCEPTED,
            str_starts_with($word, 'declin'), str_starts_with($word, 'denied') => ReservationAlterationRequest::DECLINED,
            str_starts_with($word, 'cancel'), str_starts_with($word, 'expire'), str_starts_with($word, 'withdr') => ReservationAlterationRequest::CANCELLED,
            default => null,
        };

        if ($status !== null) {
            return $status;
        }

        // Answered, but in words not known here: closed, not pending.
        return ($payload['resolved'] ?? false) === true ? ReservationAlterationRequest::CANCELLED : null;
    }

    private static function totalOf(Reservation $reservation): int
    {
        $reported = $reservation->source_metadata['total_amount'] ?? null;

        return is_numeric($reported) && (int) $reported > 0 ? (int) $reported : (int) $reservation->grand_total;
    }

    private function channex(): ChannexChannelAdapter
    {
        $adapter = $this->adapters->make('channex');

        if (! $adapter instanceof ChannexChannelAdapter) {
            throw new AdjustmentRefusedException('Channex is not available on this installation.');
        }

        return $adapter;
    }

    private static function text(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function moment(?string $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, 'UTC');
        } catch (\Throwable) {
            return null;
        }
    }
}
