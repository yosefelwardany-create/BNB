<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Services;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Availability\Exceptions\DatesUnavailableException;
use App\Domain\Channels\Services\AlterationRequests;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Reservations\Exceptions\AdjustmentRefusedException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Reservations\Models\ReservationCharge;
use App\Domain\Reservations\Models\ReservationRevision;
use App\Domain\Reservations\Support\StaffRecipients;
use App\Domain\Users\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Change requests: logging one, and what a person decides about it.
 *
 * Three routes, by who can change the booking:
 *
 * - **channex**: the guest's own Airbnb request, relayed by Channex, on a
 *   connection that can answer it. Accept and Decline call Channex's
 *   `live_feed/{id}/resolve` ({@see AlterationRequests::resolve()}); Airbnb
 *   changes the booking and tells the guest. Accepted is not applied: the
 *   request says "waiting for Airbnb's updated booking" until the importer
 *   records the revision that carries it out ({@see channelApplied()}).
 * - **habitat**: a booking Habitat owns (direct, website, entered by hand).
 *   Accepting changes it here, in one transaction through the reservation
 *   service (availability re-checked under lock), writes a revision and an
 *   audit entry, and then reschedules and flags the cleaning.
 * - **manual**: a booking a channel owns that Habitat cannot change (Hostex,
 *   another site, an Airbnb booking not through Channex, or a request staff
 *   logged on an Airbnb booking, which Airbnb never sent). Accept is not
 *   offered; the person changes it on the channel and marks the request as
 *   handled, which records the decision and changes nothing anywhere.
 *
 * Decline answers Channex for a channex request, and records who and when for
 * the rest. Nothing here decides on its own: every decision is a person's,
 * confirmed, and audited. A request from before go-live is history and is
 * never offered for a decision.
 */
class ChangeRequests
{
    public const ROUTE_CHANNEX = 'channex';

    public const ROUTE_HABITAT = 'habitat';

    public const ROUTE_MANUAL = 'manual';

    public const ROUTE_NONE = 'none';

    public function __construct(
        private readonly AlterationRequests $alterations,
        private readonly ChangeConflicts $conflicts,
        private readonly ChangeTurnover $turnover,
        private readonly BookedRate $rates,
        private readonly ReservationService $reservations,
        private readonly ReservationAdjustments $adjustments,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly StaffRecipients $recipients,
    ) {}

    /**
     * Log a request the guest made by message, for any booking. Changes
     * nothing on the booking.
     *
     * @param  array{kind: string, check_in?: ?string, check_out?: ?string, check_in_time?: ?string, check_out_time?: ?string, guests?: ?int, total?: ?int, guest_note?: ?string}  $input  amounts in minor units
     *
     * @throws AdjustmentRefusedException
     */
    public function log(Reservation $reservation, array $input, User $user, ?Conversation $conversation = null): ReservationAlterationRequest
    {
        if ($reservation->status->isCancelled() || $reservation->status->isEnquiry()) {
            throw new AdjustmentRefusedException('A change request is logged on a booking: this one is '.mb_strtolower($reservation->status->label()).'.');
        }

        $reservation->loadMissing('property');
        $kind = $input['kind'];

        if (! isset(ReservationAlterationRequest::KINDS[$kind])) {
            throw new AdjustmentRefusedException('Choose what kind of change the guest asked for.');
        }

        $currentIn = $reservation->check_in_date;
        $currentOut = $reservation->check_out_date;
        $checkIn = isset($input['check_in']) && $input['check_in'] !== null ? CarbonImmutable::parse($input['check_in'])->startOfDay() : $currentIn;
        $checkOut = isset($input['check_out']) && $input['check_out'] !== null ? CarbonImmutable::parse($input['check_out'])->startOfDay() : $currentOut;

        if (! $checkOut->greaterThan($checkIn)) {
            throw new AdjustmentRefusedException('Check-out must be after check-in.');
        }

        // The times as they stand now: the booking's own, or the property's.
        $currentInTime = ChangeConflicts::time($reservation->check_in_time) ?? ChangeConflicts::time($reservation->property?->check_in_time) ?? '15:00';
        $currentOutTime = ChangeConflicts::time($reservation->check_out_time) ?? ChangeConflicts::time($reservation->property?->check_out_time) ?? '11:00';
        $inTime = ChangeConflicts::time($input['check_in_time'] ?? null);
        $outTime = ChangeConflicts::time($input['check_out_time'] ?? null);
        $guests = isset($input['guests']) ? (int) $input['guests'] : null;
        $typedTotal = isset($input['total']) ? (int) $input['total'] : null;

        $missing = match ($kind) {
            ReservationAlterationRequest::KIND_EARLY_CHECK_IN => $inTime === null ? 'Give the arrival time the guest asked for.' : null,
            ReservationAlterationRequest::KIND_LATE_CHECK_OUT => $outTime === null ? 'Give the departure time the guest asked for.' : null,
            ReservationAlterationRequest::KIND_GUEST_COUNT => $guests === null ? 'Give the number of guests asked for.' : null,
            ReservationAlterationRequest::KIND_PRICE => $typedTotal === null ? 'Give the new total.' : null,
            default => null,
        };

        if ($missing !== null) {
            throw new AdjustmentRefusedException($missing);
        }

        $datesMoved = ! $checkIn->isSameDay($currentIn) || ! $checkOut->isSameDay($currentOut);
        $changesSomething = $datesMoved
            || ($inTime !== null && $inTime !== $currentInTime)
            || ($outTime !== null && $outTime !== $currentOutTime)
            || ($guests !== null && $guests !== $reservation->totalGuests())
            || $typedTotal !== null;

        if (! $changesSomething) {
            throw new AdjustmentRefusedException('That is the booking as it is now: change the dates, a time, the guests or the price.');
        }

        $booked = $this->rates->for($reservation);
        $currency = $booked['currency'];
        $currentNights = (int) $currentIn->diffInDays($currentOut);
        $nights = (int) $checkIn->diffInDays($checkOut);
        $formula = null;

        if ($typedTotal !== null) {
            $requestedTotal = $typedTotal;
            $priceSource = ReservationAlterationRequest::PRICE_STAFF;
        } elseif ($nights !== $currentNights) {
            try {
                $preview = BookedRate::preview($booked, $nights);
                $requestedTotal = $preview['total'];
                $formula = $preview['formula'];
                $priceSource = ReservationAlterationRequest::PRICE_ESTIMATED;
            } catch (InvalidArgumentException) {
                $requestedTotal = null;
                $priceSource = null;
            }
        } else {
            $requestedTotal = $booked['total'];
            $priceSource = ReservationAlterationRequest::PRICE_UNCHANGED;
        }

        [$requestedPayout, $payoutSource] = self::payoutFor($booked['total'], $booked['payout'], $requestedTotal, $priceSource);

        $request = ReservationAlterationRequest::query()->create([
            'organization_id' => $reservation->organization_id,
            'channel_account_id' => $reservation->channel_account_id,
            'reservation_id' => $reservation->getKey(),
            'conversation_id' => $conversation?->getKey() ?? $this->threadOf($reservation)?->getKey(),
            'origin' => ReservationAlterationRequest::ORIGIN_STAFF,
            'kind' => $kind,
            'status' => ReservationAlterationRequest::PENDING,
            'currency' => $currency,
            'current_check_in' => $currentIn->toDateString(),
            'current_check_out' => $currentOut->toDateString(),
            'current_check_in_time' => $currentInTime,
            'current_check_out_time' => $currentOutTime,
            'current_guests' => $reservation->totalGuests(),
            'current_total' => $booked['total'],
            'current_payout' => $booked['payout'],
            'requested_check_in' => $checkIn->toDateString(),
            'requested_check_out' => $checkOut->toDateString(),
            'requested_check_in_time' => $inTime,
            'requested_check_out_time' => $outTime,
            'requested_guests' => $guests,
            'requested_total' => $requestedTotal,
            'requested_nightly_rate' => $nights > 0 && $requestedTotal !== null ? BookedRate::divide(max(0, $requestedTotal - (int) $booked['extras']), $nights) : null,
            'requested_payout' => $requestedPayout,
            'price_source' => $priceSource,
            'guest_note' => isset($input['guest_note']) && trim((string) $input['guest_note']) !== '' ? trim((string) $input['guest_note']) : null,
            'created_by_id' => $user->getKey(),
            'received_at' => now(),
            'is_history' => false,
            'metadata' => array_filter([
                'formula' => $formula,
                'payout_source' => $payoutSource,
            ]),
        ]);

        $request->setRelation('createdBy', $user);

        $this->audit->record(
            action: 'reservation.alteration_request.logged',
            subject: $request,
            newValues: [
                'kind' => $kind,
                'check_in' => $checkIn->toDateString(),
                'check_out' => $checkOut->toDateString(),
                'check_in_time' => $inTime,
                'check_out_time' => $outTime,
                'guests' => $guests,
                'total' => $requestedTotal,
            ],
            description: 'Change request logged from a thread',
        );

        $this->tellDeciders($request, $reservation, $user);

        return $request;
    }

    /**
     * Who can decide this request and how, in words for the card.
     *
     * @return array{route: string, channel: ?string, can_accept: bool, can_decline: bool, can_mark_handled: bool, accept_label: ?string, explanation: string, unsupported: ?string, airbnb_url: ?string}
     */
    public function route(ReservationAlterationRequest $request): array
    {
        $reservation = $request->reservation;
        $channel = $reservation === null ? 'the channel' : self::channelName($reservation);
        $base = [
            'route' => self::ROUTE_NONE,
            'channel' => $channel,
            'can_accept' => false,
            'can_decline' => false,
            'can_mark_handled' => false,
            'accept_label' => null,
            'explanation' => '',
            'unsupported' => null,
            'airbnb_url' => null,
        ];

        if ($request->is_history) {
            return ['explanation' => 'From before go-live, kept as history. It is not answered from Habitat.'] + $base;
        }

        if (! $request->isPending()) {
            return ['explanation' => 'Answered.'] + $base;
        }

        if ($request->origin === ReservationAlterationRequest::ORIGIN_CHANNEX && $this->alterations->cannotResolve($request) === null) {
            return [
                'route' => self::ROUTE_CHANNEX,
                'channel' => 'Airbnb',
                'can_accept' => true,
                'can_decline' => true,
                'accept_label' => 'Accept on Airbnb',
                'explanation' => 'Answering here answers the guest on Airbnb, through Channex. Airbnb changes the booking and Habitat picks up the updated booking.',
            ] + $base;
        }

        if ($reservation !== null && self::ownedByHabitat($reservation)) {
            return [
                'route' => self::ROUTE_HABITAT,
                'channel' => 'Habitat',
                'can_accept' => true,
                'can_decline' => true,
                'accept_label' => 'Accept & apply',
                'explanation' => 'This booking is Habitat\'s own: accepting changes it here, at once. Nothing is sent to the guest.',
            ] + $base;
        }

        $reason = $request->origin === ReservationAlterationRequest::ORIGIN_CHANNEX
            ? (string) $this->alterations->cannotResolve($request)
            : sprintf('Habitat cannot change this booking on %s. Change it on %s; Habitat picks up the updated booking. Then mark this request as handled.', $channel, $channel);

        $airbnbUrl = null;

        if ($reservation !== null && $reservation->bookingChannel() === 'airbnb') {
            $airbnbUrl = $this->adjustments->channelFor($reservation)['airbnb_url'];
        }

        return [
            'route' => self::ROUTE_MANUAL,
            'can_decline' => true,
            'can_mark_handled' => true,
            'explanation' => 'Marking it as handled records the decision. It changes nothing on the channel.',
            'unsupported' => $reason,
            'airbnb_url' => $airbnbUrl,
        ] + $base;
    }

    /**
     * What a person decided: accept, decline or handled.
     *
     * @throws AdjustmentRefusedException
     */
    public function decide(ReservationAlterationRequest $request, string $decision, User $user): ReservationAlterationRequest
    {
        if ($request->is_history) {
            throw new AdjustmentRefusedException('This request arrived before go-live and is kept as history. Answer it on the channel.');
        }

        if (! $request->isPending()) {
            throw new AdjustmentRefusedException('It has been answered.');
        }

        $route = $this->route($request);

        return match ($decision) {
            'accept' => match ($route['route']) {
                self::ROUTE_CHANNEX => $this->answerOnChannex($request, true, $user),
                self::ROUTE_HABITAT => $this->apply($request, $user),
                default => throw new AdjustmentRefusedException((string) ($route['unsupported'] ?? 'This request cannot be accepted from Habitat.')),
            },
            'decline' => $route['route'] === self::ROUTE_CHANNEX
                ? $this->answerOnChannex($request, false, $user)
                : $this->close($request, ReservationAlterationRequest::DECLINED, $user),
            'handled' => $route['route'] === self::ROUTE_MANUAL
                ? $this->close($request, ReservationAlterationRequest::HANDLED, $user)
                : throw new AdjustmentRefusedException($route['route'] === self::ROUTE_CHANNEX
                    ? 'Answer this one on Airbnb from here: accept or decline it.'
                    : 'Habitat can change this booking itself: accept or decline it.'),
            default => throw new AdjustmentRefusedException('Accept, decline or mark it as handled.'),
        };
    }

    /**
     * The importer recorded a revision that carries out a change request a
     * person accepted: the booking is now what was asked.
     */
    public function channelApplied(ReservationAlterationRequest $request, ReservationRevision $revision): void
    {
        if ($request->applied_at !== null) {
            return;
        }

        $request->forceFill([
            'applied_at' => now(),
            'metadata' => array_merge($request->metadata ?? [], array_filter([
                'applied_by_revision' => $revision->getKey(),
                // The dates are written after this, by the importer; the
                // cleaning follows once they are ({@see afterChannelUpdate()}).
                'turnover_pending' => ChangeRequestSummary::datesMoved($request) ? true : null,
            ])),
        ])->save();

        $this->audit->record(
            action: 'reservation.alteration_request.applied',
            subject: $request,
            newValues: ['applied_by_revision' => $revision->getKey()],
            description: 'The channel\'s updated booking arrived',
        );
    }

    /**
     * After the importer has written the channel's new dates: the cleaning,
     * for each request the change carried out.
     */
    public function afterChannelUpdate(Reservation $reservation): void
    {
        $requests = ReservationAlterationRequest::query()
            ->where('reservation_id', $reservation->getKey())
            ->whereNotNull('applied_at')
            ->where('metadata->turnover_pending', true)
            ->get();

        foreach ($requests as $request) {
            $this->followTurnover($request, $reservation, $request->resolvedBy);
        }
    }

    /**
     * Whether Habitat owns this booking and may change it itself: one taken
     * here (direct, on the booking website, or entered by hand) and kept on
     * no channel connection. Anything a channel manager or a calendar feed
     * brought in belongs to that channel.
     */
    public static function ownedByHabitat(Reservation $reservation): bool
    {
        return $reservation->channel_account_id === null
            && in_array($reservation->bookingChannel(), ['direct', 'website', 'manual'], true);
    }

    /**
     * The name of where the booking lives, for "change it on …".
     */
    public static function channelName(Reservation $reservation): string
    {
        $site = match ($reservation->bookingChannel()) {
            'airbnb' => 'Airbnb',
            'booking.com' => 'Booking.com',
            'expedia' => 'Expedia',
            'vrbo' => 'Vrbo',
            'agoda' => 'Agoda',
            'direct', 'website', 'manual' => null,
            default => null,
        };

        return match (true) {
            $reservation->source === 'hostex' => $site === null ? 'Hostex' : $site.' (through Hostex)',
            $site !== null => $site,
            $reservation->source === 'ical' => 'the channel the calendar comes from',
            default => 'the channel',
        };
    }

    /**
     * What the payout comes to after the change: the channel's figure when it
     * gave one, the same share of the new total otherwise, or unchanged.
     *
     * @return array{0: ?int, 1: ?string}
     */
    public static function payoutFor(?int $currentTotal, ?int $currentPayout, ?int $requestedTotal, ?string $priceSource): array
    {
        if ($currentPayout === null || $requestedTotal === null) {
            return [null, null];
        }

        if ($priceSource === ReservationAlterationRequest::PRICE_UNCHANGED || $requestedTotal === $currentTotal) {
            return [$currentPayout, ReservationAlterationRequest::PRICE_UNCHANGED];
        }

        if ($currentTotal === null || $currentTotal <= 0) {
            return [null, null];
        }

        return [(int) round($requestedTotal * $currentPayout / $currentTotal), ReservationAlterationRequest::PRICE_ESTIMATED];
    }

    /**
     * @throws AdjustmentRefusedException
     */
    private function answerOnChannex(ReservationAlterationRequest $request, bool $accept, User $user): ReservationAlterationRequest
    {
        $reservation = $request->reservation;
        $conflicts = null;

        if ($accept && $reservation !== null) {
            $conflicts = $this->preview($request, $reservation);
        }

        try {
            $this->alterations->resolve($request, $accept, $user);
        } catch (AdjustmentRefusedException $e) {
            $this->audit->record(
                action: 'reservation.alteration_request.refused',
                subject: $request,
                newValues: ['decision' => $accept ? 'accept' : 'decline', 'error' => $request->fresh()?->last_error],
                description: 'Channex did not take the answer; the request is still waiting',
            );

            throw $e;
        }

        $request->forceFill([
            'channel_answer' => $accept
                ? 'Channex took the answer. Airbnb changes the booking and tells the guest.'
                : 'Channex took the answer. Airbnb tells the guest the change was declined.',
            'metadata' => array_merge($request->metadata ?? [], array_filter([
                'conflicts_at_decision' => $conflicts === null ? null : array_map(
                    static fn (array $conflict): string => (string) $conflict['message'],
                    $conflicts['blocking'],
                ),
            ])),
        ])->save();

        return $request;
    }

    /**
     * Change a booking Habitat owns to what was asked.
     *
     * @throws AdjustmentRefusedException
     */
    private function apply(ReservationAlterationRequest $request, User $user): ReservationAlterationRequest
    {
        $reservation = $request->reservation;

        if ($reservation === null) {
            throw new AdjustmentRefusedException('This request\'s booking no longer exists.');
        }

        if ($reservation->status->isCancelled() || $reservation->status->isTerminal()) {
            throw new AdjustmentRefusedException('This booking is '.mb_strtolower($reservation->status->label()).', so it cannot be changed.');
        }

        $conflicts = $this->preview($request, $reservation);
        $blocked = ChangeConflicts::blockingReason($conflicts);

        if ($blocked !== null) {
            throw new AdjustmentRefusedException('Not applied: '.$blocked);
        }

        $checkIn = ChangeRequestSummary::requestedCheckIn($request) ?? $reservation->check_in_date;
        $checkOut = ChangeRequestSummary::requestedCheckOut($request) ?? $reservation->check_out_date;

        try {
            DB::transaction(function () use ($request, $reservation, $user, $checkIn, $checkOut): void {
                $locked = ReservationAlterationRequest::query()->whereKey($request->getKey())->lockForUpdate()->first();

                if ($locked === null || ! $locked->isPending()) {
                    throw new AdjustmentRefusedException('It has been answered.');
                }

                $before = [
                    'check_in' => $reservation->check_in_date->toDateString(),
                    'check_out' => $reservation->check_out_date->toDateString(),
                    'check_in_time' => ChangeConflicts::time($reservation->check_in_time),
                    'check_out_time' => ChangeConflicts::time($reservation->check_out_time),
                    'guests' => $reservation->totalGuests(),
                    'total' => (int) $reservation->grand_total,
                    'nightly_rate' => $this->rates->for($reservation)['nightly_rate'],
                ];

                $changes = [];

                if (! $checkIn->isSameDay($reservation->check_in_date) || ! $checkOut->isSameDay($reservation->check_out_date)) {
                    $changes['check_in'] = $checkIn;
                    $changes['check_out'] = $checkOut;
                }

                if ($request->requested_guests !== null && $request->requested_guests !== $reservation->totalGuests()) {
                    $children = min((int) $reservation->children, max(0, $request->requested_guests - 1));
                    $changes['adults'] = max(1, $request->requested_guests - $children);
                    $changes['children'] = $children;
                }

                if ($changes !== []) {
                    $this->reservations->modify($reservation, $changes, 'Change request accepted');
                    $reservation->refresh();
                }

                $times = array_filter([
                    'check_in_time' => ChangeConflicts::time($request->requested_check_in_time),
                    'check_out_time' => ChangeConflicts::time($request->requested_check_out_time),
                ]);

                if ($times !== []) {
                    $reservation->forceFill($times)->save();
                }

                // The total the person accepted, exactly: what the card showed.
                // A re-price at today's rates that differs is evened out by one
                // adjustment line, so the guest's bill is what was agreed.
                if ($request->requested_total !== null && $request->price_source !== null) {
                    $difference = $request->requested_total - (int) $reservation->fresh()->grand_total;

                    if ($difference !== 0) {
                        $this->reservations->addCharge(
                            $reservation,
                            ReservationCharge::KIND_ADJUSTMENT,
                            'Agreed price for the change request',
                            Money::of($difference, BookedRate::currencyOf($reservation)),
                            [
                                'origin' => ReservationCharge::ORIGIN_MANUAL,
                                'metadata' => ['alteration_request_id' => $request->getKey()],
                            ],
                        );
                    }
                }

                $reservation->refresh();
                $after = [
                    'check_in' => $reservation->check_in_date->toDateString(),
                    'check_out' => $reservation->check_out_date->toDateString(),
                    'check_in_time' => ChangeConflicts::time($reservation->check_in_time),
                    'check_out_time' => ChangeConflicts::time($reservation->check_out_time),
                    'guests' => $reservation->totalGuests(),
                    'total' => (int) $reservation->grand_total,
                ];

                $revision = ReservationRevision::query()->create([
                    'organization_id' => $reservation->organization_id,
                    'reservation_id' => $reservation->getKey(),
                    'source' => 'habitat',
                    'external_revision_id' => 'change-request:'.$request->getKey(),
                    'kind' => ReservationRevision::MODIFIED,
                    'changed_at' => now(),
                    'currency' => BookedRate::currencyOf($reservation),
                    'old_check_in' => $before['check_in'],
                    'old_check_out' => $before['check_out'],
                    'old_guests' => $before['guests'],
                    'old_total' => $before['total'],
                    'old_nightly_rate' => $before['nightly_rate'],
                    'new_check_in' => $after['check_in'],
                    'new_check_out' => $after['check_out'],
                    'new_guests' => $after['guests'],
                    'new_total' => $after['total'],
                    'new_nightly_rate' => $reservation->nights > 0 ? $this->rates->for($reservation)['nightly_rate'] : null,
                    'changed_by' => sprintf('Habitat: %s accepted by %s', mb_strtolower(ChangeRequestSummary::kindLabel(ChangeRequestSummary::kindOf($request))), $user->fullName()),
                    'alteration_request_id' => $request->getKey(),
                    'metadata' => array_filter([
                        'recorded_by' => 'change_request',
                        'check_in_time' => [$before['check_in_time'], $after['check_in_time']],
                        'check_out_time' => [$before['check_out_time'], $after['check_out_time']],
                    ]),
                ]);

                $request->forceFill([
                    'status' => ReservationAlterationRequest::ACCEPTED,
                    'resolved_at' => now(),
                    'resolved_by_id' => $user->getKey(),
                    'resolution_source' => ReservationAlterationRequest::RESOLVED_IN_HABITAT,
                    'applied_at' => now(),
                    'last_error' => null,
                    'metadata' => array_merge($request->metadata ?? [], [
                        'applied_by_revision' => $revision->getKey(),
                        'turnover_pending' => true,
                    ]),
                ])->save();

                $this->audit->record(
                    action: 'reservation.alteration_request.applied',
                    subject: $request,
                    oldValues: $before + ['status' => ReservationAlterationRequest::PENDING],
                    newValues: $after + ['status' => ReservationAlterationRequest::ACCEPTED],
                    description: 'Change request accepted and applied to the booking',
                );
            });
        } catch (DatesUnavailableException $e) {
            $request->forceFill(['last_error' => mb_substr('Not applied: '.$e->getMessage(), 0, 500)])->save();

            throw new AdjustmentRefusedException('Not applied: '.$e->getMessage());
        }

        $request->refresh();
        $this->followTurnover($request, $reservation->fresh() ?? $reservation, $user);

        return $request->refresh();
    }

    /**
     * Decline, or mark as handled: recorded here, nothing sent or changed.
     */
    private function close(ReservationAlterationRequest $request, string $status, User $user): ReservationAlterationRequest
    {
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
            description: $status === ReservationAlterationRequest::HANDLED
                ? 'Marked as handled on the channel; nothing was changed from Habitat'
                : 'Declined in Habitat; nothing was sent to the channel',
        );

        return $request;
    }

    /**
     * What the change runs into now.
     *
     * @return array<string, mixed>
     */
    public function preview(ReservationAlterationRequest $request, Reservation $reservation): array
    {
        return $this->conflicts->check(
            $reservation,
            ChangeRequestSummary::requestedCheckIn($request) ?? $reservation->check_in_date,
            ChangeRequestSummary::requestedCheckOut($request) ?? $reservation->check_out_date,
            ChangeConflicts::time($request->requested_check_in_time),
            ChangeConflicts::time($request->requested_check_out_time),
        );
    }

    /**
     * Reschedule and flag the cleaning once the change is real. A failure
     * here never undoes the change; it is logged and said on the request.
     */
    private function followTurnover(ReservationAlterationRequest $request, Reservation $reservation, ?User $by): void
    {
        try {
            $result = $this->turnover->afterApplied($reservation, $request, $by);
        } catch (\Throwable $e) {
            Log::warning('Could not reschedule the cleaning after a change request.', [
                'alteration_request_id' => $request->getKey(),
                'error' => $e->getMessage(),
            ]);
            $result = ['error' => 'The cleaning could not be rescheduled automatically. Check it on the operations board.'];
        }

        $metadata = $request->metadata ?? [];
        unset($metadata['turnover_pending']);

        $request->forceFill(['metadata' => array_merge($metadata, ['turnover' => $result])])->save();
    }

    private function tellDeciders(ReservationAlterationRequest $request, Reservation $reservation, User $by): void
    {
        $people = $this->recipients->withPermission(
            (string) $reservation->organization_id,
            'reservations.update',
            $reservation->property_id,
            except: [$by->getKey()],
        );

        foreach ($people as $person) {
            $this->notifier->notify(
                recipient: $person,
                type: 'reservation.alteration_request',
                title: sprintf('%s logged a change request%s', $by->fullName(), $reservation->property === null ? '' : ' at '.$reservation->property->name),
                body: ChangeRequestSummary::line($request).'. Accept or decline it here or in the thread; nothing is answered automatically.',
                subject: $request,
                url: $request->conversation_id !== null ? '/inbox?conversation='.$request->conversation_id : '/reservations',
                priority: 'normal',
                icon: 'calendar-clock',
                data: array_filter([
                    'reservation_id' => $reservation->getKey(),
                    'conversation_id' => $request->conversation_id,
                    'alteration_request_id' => $request->getKey(),
                ]),
                organizationId: (string) $reservation->organization_id,
            );
        }

        $request->forceFill(['notified_at' => now()])->save();
    }

    private function threadOf(Reservation $reservation): ?Conversation
    {
        return Conversation::query()
            ->where('reservation_id', $reservation->getKey())
            ->where('participant_type', 'guest')
            ->latest('last_message_at')
            ->first();
    }
}
