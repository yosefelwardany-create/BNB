<?php

declare(strict_types=1);

namespace App\Domain\Channels\Services;

use App\Domain\Channels\Jobs\PullChannelBookings;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Integrations\Providers\Channels\ChannexChannelAdapter;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Keeps a reservation's status where the channel has it: an inquiry the guest
 * has since booked is the booking's, not a question left open.
 *
 * The cause it repairs. A booking Channex sends is matched to the Airbnb
 * inquiry it answers, and takes that inquiry over, so the guest, the chat and
 * the history are one reservation. The match used to read only the room, the
 * dates and the first name; a guest who booked other dates than they asked
 * about, or under a fuller name, got a booking of their own, and the inquiry
 * stayed "Inquiry" with the whole conversation on it, because a conversation
 * stays where its thread first landed. And a booking already here only ever
 * learned a cancellation from the channel: a request to book that was
 * accepted stayed a request.
 *
 * Now the thread is matched first ({@see ReservationImporter}), a booking
 * learns any step forward, and this closes what was left behind:
 *  - {@see reconcile()} — local, no channel calls: an open inquiry whose
 *    booking is here is closed and its conversations move to the booking. Run
 *    after every import and webhook, and on deploy.
 *  - {@see onMessage()} — a message naming a booking, on a thread still filed
 *    under an inquiry, moves it; a booking not here yet is read now.
 *  - {@see resync()} — the channel asked again about each open inquiry still
 *    ahead: its thread's booking, else its own live-feed event. Hourly.
 */
final class ReservationStatusSync
{
    /** States a reservation waits in until the channel says more. */
    public const OPEN = ['inquiry', 'pre_approved', 'tentative'];

    /** States an Airbnb inquiry is kept in. */
    public const ENQUIRIES = ['inquiry', 'pre_approved'];

    /** At most this many open inquiries are asked about per connection per run. */
    public const RESYNC_LIMIT = 150;

    public function __construct(
        private readonly ChannelAdapterRegistry $adapters,
    ) {}

    /**
     * The one open inquiry whose chat is this thread, by what the inquiry
     * kept of it or a conversation on it. Null when none, or more than one.
     */
    public static function openEnquiryOfThread(ChannelAccount $account, ?string $thread): ?Reservation
    {
        if ($thread === null || $thread === '') {
            return null;
        }

        $found = Reservation::query()
            ->with('guest')
            ->where('channel_account_id', $account->getKey())
            ->whereIn('status', self::ENQUIRIES)
            ->where(fn ($q) => $q->where('source_metadata->message_thread_id', $thread)
                ->orWhereIn('id', Conversation::query()
                    ->select('reservation_id')
                    ->where('channel_account_id', $account->getKey())
                    ->where('external_thread_id', $thread)
                    ->whereNotNull('reservation_id')))
            ->limit(2)
            ->get();

        return $found->count() === 1 ? $found->first() : null;
    }

    /**
     * Close every open inquiry on a connection whose booking is here, moving
     * its conversations onto the booking. No channel is called.
     *
     * @return array{checked: int, closed: int}
     */
    public function reconcile(ChannelAccount $account): array
    {
        $checked = 0;
        $closed = 0;

        Reservation::query()
            ->with('guest')
            ->where('channel_account_id', $account->getKey())
            ->whereIn('status', self::ENQUIRIES)
            ->orderBy('id')
            ->chunkById(200, function (Collection $inquiries) use ($account, &$checked, &$closed): void {
                foreach ($inquiries as $inquiry) {
                    $checked++;
                    $booking = $this->bookingFor($account, $inquiry);

                    if ($booking !== null) {
                        $this->supersede($inquiry, $booking);
                        $closed++;
                    }
                }
            });

        return ['checked' => $checked, 'closed' => $closed];
    }

    /**
     * A message on a thread already here: when it names a booking and the
     * thread is still filed under an open inquiry, the booking takes it. A
     * booking the channel names that is not here yet is read now.
     */
    public function onMessage(ChannelAccount $account, Conversation $conversation, ?string $externalReservationId): void
    {
        if ($externalReservationId === null || $externalReservationId === ''
            || str_starts_with($externalReservationId, ChannexChannelAdapter::INQUIRY)) {
            return;
        }

        $current = $conversation->reservation_id === null ? null : Reservation::query()->find($conversation->reservation_id);

        if ($current === null || ! in_array($current->status->value, self::OPEN, true)) {
            return;
        }

        if ($current->external_reservation_id === $externalReservationId
            || $current->hostex_reservation_code === $externalReservationId) {
            // The thread names its own reservation, still open: the hourly
            // re-read asks the channel about it ({@see resync()}).
            return;
        }

        $booking = Reservation::query()
            ->where('channel_account_id', $account->getKey())
            ->where(fn ($q) => $q->where('external_reservation_id', $externalReservationId)
                ->orWhere('hostex_reservation_code', $externalReservationId))
            ->whereNotIn('status', self::OPEN)
            ->limit(2)
            ->get();

        if ($booking->count() === 1 && in_array($current->status->value, self::ENQUIRIES, true)) {
            $this->supersede($current, $booking->first());

            return;
        }

        if ($booking->isEmpty()) {
            $this->pullSoon($account);
        }
    }

    /**
     * Ask the channel again about every open inquiry on a connection whose
     * stay is still ahead, then close what that answered.
     *
     * @return array{asked: int, booked: int, updated: int, failed: int, checked: int, closed: int}
     */
    public function resync(ChannelAccount $account): array
    {
        $counts = ['asked' => 0, 'booked' => 0, 'updated' => 0, 'failed' => 0];
        $adapter = $this->adapters->make($account->channel);

        if (! $adapter instanceof ChannexChannelAdapter || ! $adapter->isLive()) {
            // Other channels (Hostex) send each reservation's state on every
            // pull; one is read now.
            if ($account->channel !== 'channex') {
                $this->pullSoon($account);
            }

            return $counts + $this->reconcile($account);
        }

        $importer = app(ReservationImporter::class);
        $open = Reservation::query()
            ->where('channel_account_id', $account->getKey())
            ->whereIn('status', self::OPEN)
            ->whereDate('check_out_date', '>=', CarbonImmutable::today()->toDateString())
            ->orderBy('check_in_date')
            ->limit(self::RESYNC_LIMIT)
            ->get();

        foreach ($open as $reservation) {
            $counts['asked']++;

            try {
                $outcome = $this->askAbout($adapter, $importer, $account, $reservation);
                if ($outcome !== null) {
                    $counts[$outcome]++;
                }
            } catch (\Throwable $e) {
                $counts['failed']++;
                Log::warning('Could not re-read an open inquiry from the channel.', [
                    'reservation_id' => $reservation->getKey(),
                    'exception_type' => $e::class,
                ]);
            }
        }

        return $counts + $this->reconcile($account);
    }

    /**
     * @return 'booked'|'updated'|null
     */
    private function askAbout(ChannexChannelAdapter $adapter, ReservationImporter $importer, ChannelAccount $account, Reservation $reservation): ?string
    {
        foreach ($this->threadsOf($account, $reservation) as $thread) {
            $bookingId = $adapter->bookingIdOfThread($account, $thread);

            if ($bookingId === null) {
                continue;
            }

            $revisions = $adapter->bookingRevisions($account, $bookingId);
            $newest = $revisions === [] ? null : $revisions[array_key_last($revisions)];
            $payload = $newest === null ? null : $adapter->bookingFromRevision($newest);

            if ($payload !== null) {
                $importer->importOne($account, $payload);

                return 'booked';
            }
        }

        $id = (string) $reservation->external_reservation_id;

        if (str_starts_with($id, ChannexChannelAdapter::INQUIRY)) {
            $event = $adapter->liveFeedEvent($account, substr($id, strlen(ChannexChannelAdapter::INQUIRY)));
            $payload = $event === null ? null : $adapter->inquiryFromEvent($event);

            if ($payload !== null) {
                $importer->importOne($account, $payload);

                return 'updated';
            }
        }

        return null;
    }

    /**
     * The booking an open inquiry became, when it is here: one that names the
     * inquiry's thread, one whose conversation is that thread, or the one
     * booking of the same room, dates and guest with no chat of its own.
     */
    private function bookingFor(ChannelAccount $account, Reservation $inquiry): ?Reservation
    {
        $threads = $this->threadsOf($account, $inquiry);
        $bookings = fn () => Reservation::query()
            ->where('channel_account_id', $account->getKey())
            ->whereKeyNot($inquiry->getKey())
            ->whereNotIn('status', self::OPEN)
            ->where(fn ($q) => $q->whereNull('external_reservation_id')
                ->orWhere('external_reservation_id', 'not like', ChannexChannelAdapter::INQUIRY.'%'));

        if ($threads !== []) {
            $named = $bookings()
                ->where(fn ($q) => $q->whereIn('source_metadata->message_thread_id', $threads)
                    ->orWhereIn('id', Conversation::query()
                        ->select('reservation_id')
                        ->where('channel_account_id', $account->getKey())
                        ->whereIn('external_thread_id', $threads)
                        ->whereNotNull('reservation_id')))
                ->limit(2)
                ->get();

            if ($named->count() === 1) {
                return $named->first();
            }

            if ($named->count() > 1) {
                return null;
            }
        }

        // No thread links them: the same stay, the same guest, and a booking
        // with no conversation of its own, so it cannot be somebody else's.
        $asked = (string) $inquiry->guest?->first_name;
        $same = $bookings()
            ->with('guest')
            ->where('listing_id', $inquiry->listing_id)
            ->where('status', '!=', ReservationStatus::Cancelled->value)
            ->whereDate('check_in_date', $inquiry->check_in_date->toDateString())
            ->whereDate('check_out_date', $inquiry->check_out_date->toDateString())
            ->whereNotIn('id', Conversation::query()->select('reservation_id')->whereNotNull('reservation_id'))
            ->get()
            ->filter(fn (Reservation $booking): bool => self::sameGuest($asked, (string) $booking->guest?->first_name));

        return $same->count() === 1 ? $same->first() : null;
    }

    /**
     * Whether two first names can be the same guest: either unknown, the
     * same, or one the start of the other ("Rowan", "Rowan-Lee").
     */
    public static function sameGuest(string $asked, string $booked): bool
    {
        $asked = mb_strtolower(trim($asked));
        $booked = mb_strtolower(trim($booked));

        if ($asked === '' || $booked === '' || $asked === 'guest' || $booked === 'guest') {
            return true;
        }

        return $asked === $booked || str_starts_with($asked, $booked) || str_starts_with($booked, $asked);
    }

    /**
     * The channel threads an inquiry is known by.
     *
     * @return list<string>
     */
    private function threadsOf(ChannelAccount $account, Reservation $reservation): array
    {
        $threads = Conversation::query()
            ->where('channel_account_id', $account->getKey())
            ->where('reservation_id', $reservation->getKey())
            ->whereNotNull('external_thread_id')
            ->pluck('external_thread_id')
            ->all();

        $kept = $reservation->source_metadata['message_thread_id'] ?? null;

        if (is_string($kept) && $kept !== '') {
            $threads[] = $kept;
        }

        return array_values(array_unique(array_map('strval', $threads)));
    }

    /**
     * Close an inquiry the guest has booked: its conversations become the
     * booking's, and it is closed as answered. Quietly, as a declined inquiry
     * is closed: no cancellation is sent to anybody, and nothing is fired.
     */
    private function supersede(Reservation $inquiry, Reservation $booking): void
    {
        DB::transaction(function () use ($inquiry, $booking): void {
            Conversation::query()
                ->where('reservation_id', $inquiry->getKey())
                ->get()
                ->each(function (Conversation $conversation) use ($booking): void {
                    $conversation->forceFill(array_filter([
                        'reservation_id' => $booking->getKey(),
                        'guest_id' => $booking->guest_id ?? $conversation->guest_id,
                        'listing_id' => $conversation->listing_id ?? $booking->listing_id,
                        'property_id' => $conversation->property_id ?? $booking->property_id,
                    ], static fn (mixed $value): bool => $value !== null))->save();
                });

            $thread = $inquiry->source_metadata['message_thread_id'] ?? null;

            $booking->forceFill([
                'source_metadata' => array_merge(
                    is_string($thread) && ! isset($booking->source_metadata['message_thread_id']) ? ['message_thread_id' => $thread] : [],
                    $booking->source_metadata ?? [],
                ),
                'metadata' => array_merge($booking->metadata ?? [], ['inquiry' => $booking->metadata['inquiry'] ?? $inquiry->external_reservation_id]),
            ])->save();

            $from = $inquiry->status->value;

            $inquiry->forceFill([
                'status' => ReservationStatus::Cancelled->value,
                'cancelled_at' => $inquiry->cancelled_at ?? now(),
                'metadata' => array_merge($inquiry->metadata ?? [], [
                    'superseded_by' => [
                        'reservation_id' => $booking->getKey(),
                        'confirmation_code' => $booking->confirmation_code,
                        'at' => now()->toIso8601String(),
                    ],
                ]),
            ])->save();

            $inquiry->statusChanges()->create([
                'organization_id' => $inquiry->organization_id,
                'from_status' => $from,
                'to_status' => ReservationStatus::Cancelled->value,
                'actor_type' => 'system',
                'reason' => sprintf('The guest booked on the channel (%s); this inquiry was closed and its conversation moved to the booking.', $booking->confirmation_code),
            ]);
        });
    }

    /** The connection's bookings, read soon: once, however many ask. */
    private function pullSoon(ChannelAccount $account): void
    {
        PullChannelBookings::dispatch((string) $account->getKey())
            ->delay(now()->addSeconds(5))
            ->afterCommit();
    }
}
