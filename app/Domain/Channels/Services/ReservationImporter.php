<?php

declare(strict_types=1);

namespace App\Domain\Channels\Services;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Channels\Models\SyncJob;
use App\Domain\Channels\Support\ChannelCancellationPolicy;
use App\Domain\Guests\Services\GuestDirectory;
use App\Domain\Guests\Support\GuestName;
use App\Domain\Integrations\Contracts\AcknowledgesReservations;
use App\Domain\Integrations\DataObjects\ChannelReservationPayload;
use App\Domain\Integrations\Exceptions\HostexRequestException;
use App\Domain\Integrations\Providers\Channels\HostexChannelAdapter;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Enums\PaymentKind;
use App\Domain\Payments\Services\PaymentService;
use App\Domain\Platform\Services\SequenceGenerator;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Reservations\Services\ChangeRequests;
use App\Domain\Reservations\Services\ReservationRevisions;
use App\Domain\Reservations\Services\ReservationService;
use App\Support\Money\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Brings bookings in from the channels.
 *
 * The inbound direction is harder than the outbound one, because a channel
 * sends bookings for dates we may already have closed and there is nothing to
 * be done about it: the guest has paid, the OTA has confirmed, and refusing
 * the import would simply mean nobody knows about a guest who is arriving.
 *
 * So the rule here is **accept everything, and surface what conflicts**. An
 * imported booking that overlaps an existing one is created anyway and flagged,
 * because an overbooking somebody can see is a problem they can solve by moving
 * a guest, and an overbooking nobody imported is a guest standing outside a
 * locked door.
 *
 * That is the opposite of the direct booking path, which refuses unavailable
 * dates outright — and deliberately so. We control that one.
 *
 * Imports are idempotent on the channel's own reservation id. Every OTA
 * redelivers, and a redelivery must update the booking rather than create a
 * second one.
 */
class ReservationImporter
{
    public function __construct(
        private readonly ChannelAdapterRegistry $adapters,
        private readonly GuestDirectory $guests,
        private readonly ReservationService $reservations,
        private readonly PaymentService $payments,
        private readonly SequenceGenerator $sequences,
        private readonly TenantContext $tenancy,
    ) {}

    /**
     * Pull everything changed since the last import.
     *
     * @return array{imported: int, updated: int, cancelled: int, conflicts: int, failed: int}
     */
    public function importFor(ChannelAccount $account, ?CarbonImmutable $since = null): array
    {
        $adapter = $this->adapters->make($account->channel);

        $job = SyncJob::query()->create([
            'organization_id' => $account->organization_id,
            'channel_account_id' => $account->getKey(),
            'kind' => 'reservations',
            'direction' => 'pull',
            'status' => SyncJob::RUNNING,
            'started_at' => now(),
            'is_simulated' => ! $adapter->isLive(),
        ]);

        $counts = ['imported' => 0, 'updated' => 0, 'cancelled' => 0, 'conflicts' => 0, 'failed' => 0];
        if ($adapter instanceof HostexChannelAdapter) {
            $counts['coverage'] = $adapter->reservationCoverage($account);
        }

        try {
            $payloads = $adapter->importReservations(
                $account,
                $since?->toDateTimeImmutable(),
            );
        } catch (\Throwable $exception) {
            // The client builds this message from fixed text, status and path;
            // never expose raw provider errors, guest data or credentials.
            $message = $exception instanceof HostexRequestException
                ? $exception->getMessage()
                : 'The reservation request could not be processed. Retry Pull or inspect the server error type.';
            $counts = array_replace($counts, ['failed' => 1, 'issues' => [$message]]);
            Log::warning('Channel reservation request failed.', ['channel' => $account->channel, 'exception_type' => $exception::class]);
            $job->forceFill([
                'status' => SyncJob::FAILED,
                'finished_at' => now(),
                'error_message' => $message,
                'is_retryable' => $exception instanceof HostexRequestException && $exception->retryable,
                'attempts' => 1,
                'records_failed' => 1,
                'result' => $counts,
            ])->save();

            return $counts;
        }

        if ($adapter instanceof HostexChannelAdapter) {
            $counts['issues'] = $adapter->readIssues;
            $counts['failed'] += count($adapter->readIssues);
            $counts['coverage'] = $adapter->reservationCoverage($account);
        }

        foreach ($payloads as $payload) {
            try {
                $outcome = $this->importOne($account, $payload);

                $counts[$outcome['result']]++;

                // Told only once it is stored. A booking with nowhere to go
                // stays in the channel's queue, to be offered again.
                if ($outcome['result'] !== 'failed' && $adapter instanceof AcknowledgesReservations) {
                    $adapter->acknowledgeReservation($account, $payload);
                }

                if ($outcome['conflicted']) {
                    $counts['conflicts']++;
                }
            } catch (\Throwable $exception) {
                $counts['failed']++;
                $counts['issues'][] = $exception instanceof \RuntimeException && ! $exception instanceof QueryException
                    ? 'A reservation could not be imported. Check its mapping or legacy stay identity and retry.'
                    : 'A reservation failed validation or persistence; retry after reviewing the connection.';

                // One malformed booking must not abandon the rest of the
                // import: the other twenty guests are still arriving.
                Log::error('Failed to import a channel reservation.', [
                    'channel' => $account->channel,
                    'exception_type' => $exception::class,
                ]);
            }
        }

        $job->forceFill([
            'status' => $counts['failed'] > 0 ? SyncJob::FAILED : SyncJob::SUCCEEDED,
            'finished_at' => now(),
            'records_received' => count($payloads),
            'records_failed' => $counts['failed'],
            'result' => $counts,
        ])->save();

        if ($counts['failed'] === 0) {
            $account->forceFill(['last_imported_at' => now()])->save();
        }

        // What the import left open that a booking here has answered is
        // closed now. Local, and never fails the import.
        try {
            $counts['reconciled'] = app(ReservationStatusSync::class)->reconcile($account)['closed'];
        } catch (\Throwable $e) {
            Log::warning('Could not reconcile open inquiries after an import.', ['exception_type' => $e::class]);
        }

        return $counts;
    }

    /**
     * Import or update one booking.
     *
     * @return array{result: string, reservation: Reservation|null, conflicted: bool}
     */
    public function importOne(ChannelAccount $account, ChannelReservationPayload $payload): array
    {
        if ($account->channel === 'hostex') {
            return app(HostexReservationImporter::class)->import($account, $payload);
        }

        $mapping = ChannelListing::query()
            ->with('listing.property')
            ->where('channel_account_id', $account->getKey())
            ->where('external_listing_id', $payload->externalListingId)
            ->first();

        if ($mapping?->listing === null) {
            // A booking for a listing nobody mapped. Recorded rather than
            // silently dropped: somebody needs to map it, and until they do a
            // guest is arriving at a property we have no record for.
            Log::warning('A channel sent a booking for an unmapped listing.', [
                'channel' => $account->channel,
                'external_listing_id' => $payload->externalListingId,
                'external_reservation_id' => $payload->externalReservationId,
            ]);

            return ['result' => 'failed', 'reservation' => null, 'conflicted' => false];
        }

        $existing = Reservation::query()
            ->where('channel_account_id', $account->getKey())
            ->where('external_reservation_id', $payload->externalReservationId)
            ->first();

        if (($payload->raw['type'] ?? null) === 'inquiry') {
            return $this->inquiry($account, $mapping, $payload, $existing);
        }

        if ($existing !== null) {
            return $this->update($existing, $payload, $account);
        }

        $earlier = $this->sameStayFromAnotherConnection($account, $mapping, $payload);

        if ($earlier !== null) {
            return $this->update($this->moveTo($earlier, $account, $mapping, $payload), $payload, $account);
        }

        return $this->create($account, $mapping, $payload, $this->inquiryFor($account, $mapping, $payload));
    }

    /**
     * An Airbnb inquiry, or a change to one: a guest asking about dates.
     *
     * Kept as a reservation in the "inquiry" or "pre_approved" state so the
     * guest, the dates and the chat are in one place, but it holds no nights,
     * takes no money and flags no clash: nothing is booked. It never fires a
     * reservation event, so no automation writes to a guest who only asked.
     * A declined or expired one is closed quietly; one that became a booking
     * is the booking's now and left alone.
     *
     * @return array{result: string, reservation: Reservation|null, conflicted: bool}
     */
    private function inquiry(
        ChannelAccount $account,
        ChannelListing $mapping,
        ChannelReservationPayload $payload,
        ?Reservation $existing,
    ): array {
        $status = $this->statusFrom($payload);

        if ($existing !== null) {
            if (! $existing->status->isEnquiry()) {
                return ['result' => 'updated', 'reservation' => $existing, 'conflicted' => false];
            }

            $existing->forceFill(array_filter([
                'status' => $status->value,
                'cancelled_at' => $status === ReservationStatus::Cancelled ? now() : null,
                'check_in_date' => CarbonImmutable::parse($payload->checkIn)->toDateString(),
                'check_out_date' => CarbonImmutable::parse($payload->checkOut)->toDateString(),
                'nights' => $payload->nights(),
                'adults' => max(1, $payload->adults),
            ], static fn (mixed $value): bool => $value !== null))->save();

            return ['result' => $status === ReservationStatus::Cancelled ? 'cancelled' : 'updated', 'reservation' => $existing, 'conflicted' => false];
        }

        // Nothing to keep of one that is already over, or that the guest
        // has since booked: the booking is the record.
        if ($status === ReservationStatus::Cancelled || $this->bookedAlready($account, $mapping, $payload)) {
            return ['result' => 'updated', 'reservation' => null, 'conflicted' => false];
        }

        $property = $mapping->listing->property;
        // Channex's live feed does not always name the guest; the chat about
        // the same inquiry usually does, and a booking known as "Guest" is a
        // thread nobody can find.
        $guest = $this->guests->findOrCreate(['first_name' => GuestName::usable($payload->guestFirstName) ?? $this->nameFromThread($account, $payload) ?? 'Guest']);
        $reservation = new Reservation;
        $reservation->forceFill([
            'organization_id' => $account->organization_id,
            'confirmation_code' => $this->sequences->next(
                $account->organization_id,
                SequenceGenerator::RESERVATION,
                (string) config('pms.reservations.confirmation_code_prefix', 'HB'),
                6,
            ),
            'property_id' => $property->getKey(),
            'listing_id' => $mapping->listing_id,
            'guest_id' => $guest->getKey(),
            'status' => $status->value,
            'source' => $account->channel,
            'channel_account_id' => $account->getKey(),
            'external_reservation_id' => $payload->externalReservationId,
            'check_in_date' => CarbonImmutable::parse($payload->checkIn)->toDateString(),
            'check_out_date' => CarbonImmutable::parse($payload->checkOut)->toDateString(),
            'nights' => $payload->nights(),
            'adults' => max(1, $payload->adults),
            'children' => $payload->children,
            'infants' => $payload->infants,
            'pets' => $payload->pets,
            'currency' => $payload->currency,
            'base_currency' => $property->organization?->base_currency ?? $payload->currency,
            'booked_at' => $payload->bookedAt ?? now(),
            'source_metadata' => array_filter([
                'payout_amount' => $payload->payoutAmount ?: null,
                'booking_channel' => self::bookingChannelOf($payload),
                'message_thread_id' => $payload->raw['message_thread_id'] ?? null,
            ], static fn (mixed $value): bool => $value !== null),
        ])->save();

        // A chat that arrived before its inquiry did is put on it now, and on
        // its room if it was waiting for one.
        $thread = $payload->raw['message_thread_id'] ?? null;
        if (is_string($thread) && $thread !== '') {
            Conversation::query()
                ->where('channel_account_id', $account->getKey())
                ->where('external_thread_id', $thread)
                ->whereNull('reservation_id')
                ->get()
                ->each(function (Conversation $conversation) use ($reservation, $guest): void {
                    if (isset($conversation->metadata[ChannelMessageImporter::NEEDS_ROOM])) {
                        ChannelMessageImporter::placeOnRoom($conversation, (string) $reservation->listing_id, $reservation);

                        return;
                    }

                    $conversation->forceFill(['reservation_id' => $reservation->getKey(), 'guest_id' => $guest->getKey()])->save();
                });
        }

        // The property's agent may pre-approve it, where a person switched
        // that on; checked again, in full, when the job runs.
        app(InquiryAutoApproval::class)->consider($reservation);

        return ['result' => 'imported', 'reservation' => $reservation, 'conflicted' => false];
    }

    /**
     * The guest's name as the inquiry's own chat gives it: the conversation's
     * title, else the name on the guest's latest message. Null when there is
     * no chat yet or it names nobody.
     */
    private function nameFromThread(ChannelAccount $account, ChannelReservationPayload $payload): ?string
    {
        $thread = $payload->raw['message_thread_id'] ?? null;

        if (! is_string($thread) || $thread === '') {
            return null;
        }

        $conversation = Conversation::query()
            ->where('channel_account_id', $account->getKey())
            ->where('external_thread_id', $thread)
            ->first(['id', 'subject']);

        if ($conversation === null) {
            return null;
        }

        return GuestName::usable($conversation->subject)
            ?? GuestName::usable(Message::query()
                ->where('conversation_id', $conversation->getKey())
                ->where('direction', Message::INBOUND)
                ->latest('id')
                ->value('author_name'));
    }

    /**
     * Whether the guest of an inquiry has booked already: a booking on the
     * same connection and room for the same dates, or the inquiry's own chat
     * now sitting on a booking.
     */
    private function bookedAlready(ChannelAccount $account, ChannelListing $mapping, ChannelReservationPayload $payload): bool
    {
        $thread = $payload->raw['message_thread_id'] ?? null;

        if (is_string($thread) && $thread !== '' && Conversation::query()
            ->where('channel_account_id', $account->getKey())
            ->where('external_thread_id', $thread)
            ->whereHas('reservation', fn ($q) => $q->whereNotIn('status', self::ENQUIRIES))
            ->exists()) {
            return true;
        }

        return Reservation::query()
            ->where('channel_account_id', $account->getKey())
            ->where('listing_id', $mapping->listing_id)
            ->whereNotIn('status', [...self::ENQUIRIES, ReservationStatus::Cancelled->value])
            ->whereDate('check_in_date', CarbonImmutable::parse($payload->checkIn)->toDateString())
            ->whereDate('check_out_date', CarbonImmutable::parse($payload->checkOut)->toDateString())
            ->exists();
    }

    /**
     * The open inquiry a new booking is the answer to: same connection, same
     * room, same dates, and the same first name where both have one. The
     * booking takes it over, so the guest, the chat and the history are one
     * reservation rather than a stale question next to the stay.
     */
    private function inquiryFor(ChannelAccount $account, ChannelListing $mapping, ChannelReservationPayload $payload): ?Reservation
    {
        if ($this->statusFrom($payload)->isEnquiry() || $this->statusFrom($payload) === ReservationStatus::Cancelled) {
            return null;
        }

        // The chat is the surest link: Airbnb writes the booking into the
        // thread the guest asked in, and Channex names that thread on the
        // booking's revision. Matched on dates and name alone, a guest who
        // booked one night more than they asked about, or under a fuller name,
        // left the inquiry behind as "Inquiry" with the whole chat on it, next
        // to a booking with none.
        $byThread = ReservationStatusSync::openEnquiryOfThread($account, self::threadOf($payload));

        if ($byThread !== null) {
            return $byThread;
        }

        $candidates = Reservation::query()
            ->with('guest')
            ->where('channel_account_id', $account->getKey())
            ->where('listing_id', $mapping->listing_id)
            ->whereIn('status', self::ENQUIRIES)
            ->whereDate('check_in_date', CarbonImmutable::parse($payload->checkIn)->toDateString())
            ->whereDate('check_out_date', CarbonImmutable::parse($payload->checkOut)->toDateString())
            ->get()
            ->filter(function (Reservation $inquiry) use ($payload): bool {
                $asked = mb_strtolower(trim((string) $inquiry->guest?->first_name));
                $booked = mb_strtolower(trim((string) $payload->guestFirstName));

                return $asked === '' || $booked === '' || $asked === 'guest' || $asked === $booked;
            });

        return $candidates->count() === 1 ? $candidates->first() : null;
    }

    /** States an Airbnb inquiry is kept in. */
    private const ENQUIRIES = ['inquiry', 'pre_approved'];

    /**
     * The stay as another connection already brought it in, if it did.
     *
     * A property moved from one channel manager to another sends its bookings
     * again: under the new connection's own id, but with the same code from
     * the site the guest booked on. That code names one stay, so on the same
     * property it is the same booking, not a second one. A stay cancelled
     * before the move is left alone: what arrives now is not a reason to
     * bring it back.
     */
    private function sameStayFromAnotherConnection(
        ChannelAccount $account,
        ChannelListing $mapping,
        ChannelReservationPayload $payload,
    ): ?Reservation {
        $code = trim((string) $payload->confirmationCode);

        if ($code === '') {
            return null;
        }

        return Reservation::query()
            ->where('property_id', $mapping->listing->property_id)
            ->where('external_confirmation_code', $code)
            ->where(fn ($query) => $query->whereNull('channel_account_id')->orWhere('channel_account_id', '!=', $account->getKey()))
            ->whereNotIn('status', [ReservationStatus::Cancelled->value])
            ->oldest()
            ->first();
    }

    /**
     * Hand a booking to the connection it now comes through.
     *
     * Its guest, history and money stay where they are; only where it is
     * kept up to date from changes. Where it came from is written down, so
     * the move can be traced.
     */
    private function moveTo(
        Reservation $reservation,
        ChannelAccount $account,
        ChannelListing $mapping,
        ChannelReservationPayload $payload,
    ): Reservation {
        $reservation->forceFill([
            'source' => $account->channel,
            'channel_account_id' => $account->getKey(),
            'external_reservation_id' => $payload->externalReservationId,
            'listing_id' => $mapping->listing_id,
            'metadata' => array_merge($reservation->metadata ?? [], [
                'moved_from' => [
                    'source' => $reservation->source,
                    'channel_account_id' => $reservation->channel_account_id,
                    'external_reservation_id' => $reservation->external_reservation_id,
                    'listing_id' => $reservation->listing_id,
                    'at' => now()->toIso8601String(),
                ],
            ]),
        ])->save();

        return $reservation;
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * @return array{result: string, reservation: Reservation|null, conflicted: bool}
     */
    private function create(
        ChannelAccount $account,
        ChannelListing $mapping,
        ChannelReservationPayload $payload,
        ?Reservation $inquiry = null,
    ): array {
        $listing = $mapping->listing;
        $property = $listing->property;

        $checkIn = CarbonImmutable::parse($payload->checkIn);
        $checkOut = CarbonImmutable::parse($payload->checkOut);

        // Asked, but not obeyed. The answer decides whether this booking is
        // flagged, never whether it is created.
        $conflict = $this->wouldConflict($property->getKey(), $checkIn, $checkOut);

        $guest = $this->guests->findOrCreate(array_filter([
            'first_name' => $payload->guestFirstName ?: 'Guest',
            'last_name' => $payload->guestLastName,
            'email' => $payload->guestEmail,
            'phone' => $payload->guestPhone,
            'country_code' => $payload->guestCountry,
            'language' => $payload->guestLanguage,
        ], static fn (mixed $v): bool => $v !== null && $v !== ''));

        $askedAs = $inquiry?->status->value;

        $reservation = DB::transaction(function () use (
            $account, $listing, $property, $payload, $checkIn, $checkOut, $guest, $conflict, $inquiry, $askedAs
        ): Reservation {
            $organizationId = $account->organization_id;

            $reservation = $inquiry ?? new Reservation;

            $reservation->forceFill([
                'organization_id' => $organizationId,
                'confirmation_code' => $inquiry?->confirmation_code ?? $this->sequences->next(
                    $organizationId,
                    SequenceGenerator::RESERVATION,
                    (string) config('pms.reservations.confirmation_code_prefix', 'HB'),
                    6,
                ),
                'property_id' => $property->getKey(),
                'listing_id' => $listing->getKey(),
                'guest_id' => $guest->getKey(),
                'status' => $this->statusFrom($payload)->value,
                'source' => $account->channel,
                'channel_account_id' => $account->getKey(),
                'external_reservation_id' => $payload->externalReservationId,
                'external_confirmation_code' => $payload->confirmationCode,
                'check_in_date' => $checkIn->toDateString(),
                'check_out_date' => $checkOut->toDateString(),
                'nights' => $payload->nights(),
                'adults' => max(1, $payload->adults),
                'children' => $payload->children,
                'infants' => $payload->infants,
                'pets' => $payload->pets,
                'currency' => $payload->currency,
                'base_currency' => $property->organization?->base_currency ?? $payload->currency,
                'guest_notes' => $payload->notes,
                'booked_at' => $payload->bookedAt ?? now(),
                // The channel's own numbers, kept verbatim. Ours are derived;
                // theirs are what the guest actually agreed to pay, and where
                // the two differ the difference is the interesting fact.
                'source_metadata' => array_filter([
                    'total_amount' => $payload->totalAmount,
                    'payout_amount' => $payload->payoutAmount,
                    'commission_amount' => $payload->commissionAmount,
                    'tax_amount' => $payload->taxAmount,
                    // Where the guest booked, as the channel manager names it.
                    'booking_channel' => self::bookingChannelOf($payload),
                    // Channex's booking id, which its revisions and change
                    // requests are filed under.
                    'channex_booking_id' => self::channexBookingIdOf($payload),
                    // The cancellation policy the channel named, if it named
                    // one; the inbox reads it
                    // ({@see \App\Domain\Reservations\Services\CancellationStanding}).
                    'cancellation_policy' => ChannelCancellationPolicy::fromRevision($payload->raw),
                    // The chat the booking was made in, so a later inquiry
                    // event or message for it is known to be this booking's.
                    'message_thread_id' => self::threadOf($payload) ?? ($inquiry?->source_metadata['message_thread_id'] ?? null),
                ], static fn (mixed $value): bool => $value !== null),
                'metadata' => array_filter([
                    'import_conflict' => $conflict,
                    // The inquiry this booking answered, which it took over.
                    'inquiry' => $inquiry?->external_reservation_id,
                ]) ?: null,
            ])->save();

            if ($askedAs !== null && $askedAs !== $reservation->status->value) {
                $reservation->statusChanges()->create([
                    'organization_id' => $organizationId,
                    'from_status' => $askedAs,
                    'to_status' => $reservation->status->value,
                    'actor_type' => 'system',
                    'reason' => 'The guest booked on the channel; the inquiry became this booking.',
                ]);
            }

            $this->writeNights($reservation, $payload);

            $reservation->forceFill([
                'channel_commission' => $payload->commissionAmount,
            ]);

            $reservation->recalculateTotals();

            return $reservation;
        });

        // A channel that collects from the guest has already been paid. The
        // payment is recorded so revenue is recognised, marked as not
        // collected by us so the bank balance is not inflated by money the
        // OTA is holding.
        if ($account->collects_payment && $payload->totalAmount > 0) {
            $this->recordChannelPayment($reservation, $payload, $account);
        }

        return [
            'result' => 'imported',
            'reservation' => $reservation,
            'conflicted' => $conflict !== null,
        ];
    }

    /**
     * @return array{result: string, reservation: Reservation|null, conflicted: bool}
     */
    private function update(Reservation $reservation, ChannelReservationPayload $payload, ?ChannelAccount $account = null): array
    {
        // A booking brought in before its site was kept learns it now, even
        // from a redelivery that changes nothing else.
        $named = self::bookingChannelOf($payload);

        if ($named !== null && ($reservation->source_metadata['booking_channel'] ?? null) !== $named) {
            $reservation->forceFill(['source_metadata' => array_merge($reservation->source_metadata ?? [], ['booking_channel' => $named])])->save();
        }

        $bookingId = self::channexBookingIdOf($payload);

        if ($bookingId !== null && ($reservation->source_metadata['channex_booking_id'] ?? null) !== $bookingId) {
            $reservation->forceFill(['source_metadata' => array_merge($reservation->source_metadata ?? [], ['channex_booking_id' => $bookingId])])->save();
        }

        // A policy named on a later revision is kept too; one never named
        // leaves whatever was kept alone.
        $policy = ChannelCancellationPolicy::fromRevision($payload->raw);

        if ($policy !== null && ($reservation->source_metadata['cancellation_policy'] ?? null) !== $policy) {
            $reservation->forceFill(['source_metadata' => array_merge($reservation->source_metadata ?? [], ['cancellation_policy' => $policy])])->save();
        }

        // The booking as it was, written down before anything below changes
        // it. A failure here costs the history one row, never the import.
        if ($account !== null) {
            try {
                app(ReservationRevisions::class)->recordFromImport($reservation, $account, $payload);
            } catch (\Throwable $e) {
                Log::warning('Could not record a booking revision.', [
                    'reservation_id' => $reservation->getKey(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $status = $this->statusFrom($payload);

        if ($status === ReservationStatus::Cancelled) {
            if (! $reservation->status->isCancelled()) {
                $this->reservations->cancel(
                    $reservation,
                    $payload->cancellationReason ?? 'Cancelled on the channel',
                );
            }

            return ['result' => 'cancelled', 'reservation' => $reservation->fresh(), 'conflicted' => false];
        }

        $thread = self::threadOf($payload);

        if ($thread !== null && ($reservation->source_metadata['message_thread_id'] ?? null) !== $thread) {
            $reservation->forceFill(['source_metadata' => array_merge($reservation->source_metadata ?? [], ['message_thread_id' => $thread])])->save();
        }

        $checkIn = CarbonImmutable::parse($payload->checkIn);
        $checkOut = CarbonImmutable::parse($payload->checkOut);

        // The channel's word on the booking's state, followed wherever it
        // moves forward: an inquiry, a pre-approval or a request to book that
        // the channel now calls confirmed is confirmed here too. Before, only
        // a cancellation was ever carried over, so a request accepted on
        // Airbnb stayed "Inquiry" or "Request" here for good. What happens at
        // the door (checked in, checked out) is this platform's own, and a
        // channel's "confirmed" never undoes it.
        $promoted = $this->promote($reservation, $status);

        $datesChanged = ! $reservation->check_in_date->isSameDay($checkIn)
            || ! $reservation->check_out_date->isSameDay($checkOut)
            // An enquiry holds no nights; a booking it became needs them.
            || ($promoted && $reservation->stayNights()->doesntExist());

        if (! $datesChanged) {
            // A redelivery of something we already have. Every OTA does this,
            // and treating it as a change would rewrite the booking for no
            // reason.
            return ['result' => 'updated', 'reservation' => $reservation, 'conflicted' => false];
        }

        $conflict = $this->wouldConflict(
            $reservation->property_id,
            $checkIn,
            $checkOut,
            $reservation->getKey(),
        );

        DB::transaction(function () use ($reservation, $payload, $checkIn, $checkOut, $conflict): void {
            $reservation->forceFill([
                'check_in_date' => $checkIn->toDateString(),
                'check_out_date' => $checkOut->toDateString(),
                'nights' => $payload->nights(),
                'adults' => max(1, $payload->adults),
                'children' => $payload->children,
                'metadata' => array_merge($reservation->metadata ?? [], array_filter([
                    'import_conflict' => $conflict,
                ])),
            ])->save();

            // The nights are rewritten rather than patched: a moved booking
            // has different dates, and a night row for a date the guest is no
            // longer staying would keep earning revenue.
            $reservation->stayNights()->delete();
            $this->writeNights($reservation, $payload);

            $reservation->recalculateTotals();
        });

        // A change request a person accepted, now carried out: the cleaning
        // follows the new dates. A failure here never fails the import.
        try {
            app(ChangeRequests::class)->afterChannelUpdate($reservation->fresh() ?? $reservation);
        } catch (\Throwable $e) {
            Log::warning('Could not follow a change request\'s cleaning after an import.', [
                'reservation_id' => $reservation->getKey(),
                'error' => $e->getMessage(),
            ]);
        }

        return [
            'result' => 'updated',
            'reservation' => $reservation->fresh(),
            'conflicted' => $conflict !== null,
        ];
    }

    /**
     * Move a reservation's status forward to what the channel now says, and
     * write down that it moved. Only an open state (inquiry, pre-approved,
     * request) is ever moved, and only to a booked one; true when it moved.
     */
    private function promote(Reservation $reservation, ReservationStatus $to): bool
    {
        $from = $reservation->status;

        if (! in_array($from->value, ReservationStatusSync::OPEN, true) || $to !== ReservationStatus::Confirmed) {
            return false;
        }

        $reservation->forceFill(['status' => $to->value])->save();
        $reservation->statusChanges()->create([
            'organization_id' => $reservation->organization_id,
            'from_status' => $from->value,
            'to_status' => $to->value,
            'actor_type' => 'system',
            'reason' => 'Source status synchronized from the channel: the booking is confirmed there.',
        ]);

        return true;
    }

    /**
     * The channel's message thread a payload names, if it names one.
     */
    private static function threadOf(ChannelReservationPayload $payload): ?string
    {
        $thread = $payload->raw['message_thread_id'] ?? null;

        return is_string($thread) && $thread !== '' ? $thread : null;
    }

    /**
     * Channex's id for the booking a revision belongs to.
     */
    private static function channexBookingIdOf(ChannelReservationPayload $payload): ?string
    {
        if (($payload->raw['type'] ?? null) !== 'booking_revision') {
            return null;
        }

        $id = $payload->raw['booking_id'] ?? null;

        return is_string($id) && trim($id) !== '' ? trim($id) : null;
    }

    /**
     * The OTA a channel manager says the guest booked on: Channex's
     * `ota_name`, such as "Airbnb" or "BookingCom".
     */
    private static function bookingChannelOf(ChannelReservationPayload $payload): ?string
    {
        $name = $payload->raw['ota_name'] ?? null;

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    /**
     * Write one row per night from the channel's total.
     *
     * The channel gives a total, not a breakdown, so it is spread evenly with
     * the remainder distributed rather than lost. Every occupancy, ADR and
     * revenue figure in the product reads these rows, so a booking without
     * them is invisible to reporting.
     */
    private function writeNights(Reservation $reservation, ChannelReservationPayload $payload): void
    {
        $nights = max(1, $payload->nights());

        // Accommodation is the total less the tax the channel reported: tax
        // is collected on somebody else's behalf and was never revenue.
        $accommodation = Money::of(
            max(0, $payload->totalAmount - $payload->taxAmount),
            $payload->currency,
        );

        // Allocated rather than divided: three nights of 100.00 must come to
        // exactly 100.00, not 99.99 with a cent unaccounted for.
        $perNight = $accommodation->allocateEvenly($nights);

        $date = CarbonImmutable::parse($payload->checkIn);

        foreach ($perNight as $amount) {
            ReservationNight::query()->create([
                'organization_id' => $reservation->organization_id,
                'reservation_id' => $reservation->getKey(),
                'stay_date' => $date->toDateString(),
                'rate_amount' => $amount->minorUnits,
                'currency' => $amount->currency,
                'pricing_trace' => [
                    [
                        'source' => 'channel_import',
                        'label' => 'Imported from the channel; the nightly split is derived from the total.',
                    ],
                ],
            ]);

            $date = $date->addDay();
        }
    }

    /**
     * Record that the channel already took the guest's money.
     */
    private function recordChannelPayment(
        Reservation $reservation,
        ChannelReservationPayload $payload,
        ChannelAccount $account,
    ): void {
        try {
            // Recorded, not processed. The money has already moved and there
            // is no processor to ask — a channel is a distribution partner,
            // not a payment provider.
            $this->payments->recordExternalPayment(
                Money::of($payload->totalAmount, $payload->currency),
                $reservation,
                [
                    'kind' => PaymentKind::Booking,
                    'method' => 'channel_collected',
                    // The guest has paid, but the money is with the OTA. Any
                    // other treatment inflates the bank balance by every
                    // channel booking.
                    'is_collected_by_us' => false,
                    'description' => sprintf('Collected by %s', $account->name),
                    'fee_amount' => $payload->commissionAmount,
                ],
            );
        } catch (\Throwable $exception) {
            // A payment that could not be recorded must not lose the booking.
            // The guest is still arriving.
            Log::error('Could not record a channel-collected payment.', [
                'reservation' => $reservation->confirmation_code,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Whether these dates are already taken.
     *
     * Asked so the booking can be *flagged*, never so it can be refused. The
     * guest has paid and the OTA has confirmed; an overbooking somebody can
     * see is a problem they can solve by moving a guest, and one nobody
     * imported is a guest standing outside a locked door.
     *
     * @return array<string, mixed>|null
     */
    private function wouldConflict(
        string $propertyId,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
        ?string $excluding = null,
    ): ?array {
        $clashes = Reservation::query()
            ->where('property_id', $propertyId)
            ->when($excluding !== null, fn ($q) => $q->whereKeyNot($excluding))
            ->blocking()
            ->overlapping($checkIn->toDateString(), $checkOut->toDateString())
            ->get(['id', 'confirmation_code', 'check_in_date', 'check_out_date']);

        if ($clashes->isEmpty()) {
            return null;
        }

        return [
            'detected_at' => now()->toIso8601String(),
            'overlaps' => $clashes->map(fn (Reservation $clash): array => [
                'reservation_id' => $clash->getKey(),
                'confirmation_code' => $clash->confirmation_code,
                'check_in' => $clash->check_in_date->toDateString(),
                'check_out' => $clash->check_out_date->toDateString(),
            ])->all(),
        ];
    }

    private function statusFrom(ChannelReservationPayload $payload): ReservationStatus
    {
        return match (strtolower($payload->status)) {
            'inquiry' => ReservationStatus::Inquiry,
            'pre_approved' => ReservationStatus::PreApproved,
            'cancelled', 'canceled' => ReservationStatus::Cancelled,
            'pending', 'request' => ReservationStatus::Tentative,
            default => ReservationStatus::Confirmed,
        };
    }
}
