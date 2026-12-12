<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Services;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Integrations\DataObjects\ChannelReservationPayload;
use App\Domain\Integrations\Exceptions\ChannexRequestException;
use App\Domain\Integrations\Providers\Channels\ChannexChannelAdapter;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAdjustment;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Reservations\Models\ReservationRevision;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A booking's history: what it was each time its channel changed it.
 *
 * The importer updates a booking in place, so this is where the before and
 * after are kept. Two ways in:
 *
 * - {@see recordFromImport()}, called by the importer before it applies a
 *   change, with the booking as Habitat last knew it and the channel's new
 *   version. Idempotent on the channel's revision id (Channex's booking
 *   revision), or on a fingerprint of the values where there is none.
 * - {@see backfill()}, when the booking's adjustment screen opens: Channex's
 *   `booking_revisions?filter[booking_id]=…` for that booking, at most once
 *   every {@see BACKFILL_MINUTES} minutes, storing what is missing.
 *
 * Neither changes the booking itself.
 */
class ReservationRevisions
{
    /** How often a booking's revisions may be read from Channex. */
    public const BACKFILL_MINUTES = 10;

    public function __construct(
        private readonly ChannelAdapterRegistry $adapters,
        private readonly BookedRate $rates,
    ) {}

    /**
     * Write down a change the channel is about to make to a booking.
     *
     * Called with the booking still as it was. Nothing is written for a
     * redelivery that changes nothing, or for a cancellation already applied.
     */
    public function recordFromImport(Reservation $reservation, ChannelAccount $account, ChannelReservationPayload $payload): ?ReservationRevision
    {
        $isChannex = ($payload->raw['type'] ?? null) === 'booking_revision';
        $stay = $isChannex ? ChannexChannelAdapter::stayOf($payload->raw) : null;
        $cancelled = in_array(strtolower($payload->status), ['cancelled', 'canceled'], true);

        if ($cancelled && $reservation->status->isCancelled()) {
            return null;
        }

        $nights = $payload->nights();
        $new = [
            'check_in' => CarbonImmutable::instance($payload->checkIn)->toDateString(),
            'check_out' => CarbonImmutable::instance($payload->checkOut)->toDateString(),
            'guests' => max(1, $payload->adults) + max(0, $payload->children),
            'total' => $payload->totalAmount,
        ];

        $old = $this->lastKnown($reservation);
        $differs = $old['check_in'] !== $new['check_in']
            || $old['check_out'] !== $new['check_out']
            || ($old['guests'] !== null && $old['guests'] !== $new['guests'])
            || ($old['total'] !== null && $new['total'] > 0 && $old['total'] !== $new['total']);

        if (! $differs && ! $cancelled) {
            return null;
        }

        $revisionId = $isChannex ? ($stay['revision_id'] ?? null) : null;
        $key = $revisionId ?? 'hash:'.sha1((string) json_encode([$payload->status, $new]));

        if ($this->exists($reservation, $account->channel, $key)) {
            return null;
        }

        $currency = BookedRate::currencyOf($reservation);
        $newRate = $stay['nightly_rate'] ?? ($nights > 0 && $new['total'] > 0 ? BookedRate::divide($new['total'], $nights) : null);
        $oldRate = $old['nightly_rate'] ?? $this->rates->for($reservation)['nightly_rate'];

        $kind = $cancelled ? ReservationRevision::CANCELLED : ReservationRevision::MODIFIED;
        [$adjustment, $alteration] = $kind === ReservationRevision::MODIFIED
            ? $this->explainedBy($reservation, $new)
            : [null, null];

        $revision = ReservationRevision::query()->create([
            'organization_id' => $reservation->organization_id,
            'reservation_id' => $reservation->getKey(),
            'source' => $account->channel,
            'external_revision_id' => $key,
            'external_booking_id' => $stay['booking_id'] ?? null,
            'kind' => $kind,
            'changed_at' => $this->when($stay['inserted_at'] ?? null),
            'currency' => $currency,
            'old_check_in' => $old['check_in'],
            'old_check_out' => $old['check_out'],
            'old_guests' => $old['guests'],
            'old_total' => $old['total'],
            'old_nightly_rate' => $oldRate,
            'new_check_in' => $new['check_in'],
            'new_check_out' => $new['check_out'],
            'new_guests' => $new['guests'],
            'new_total' => $new['total'] > 0 ? $new['total'] : null,
            'new_nightly_rate' => $newRate,
            'payout' => $stay['payout'] ?? null,
            'changed_by' => $this->changedBy($account, $stay['ota_name'] ?? ($payload->raw['ota_name'] ?? null), $kind, $adjustment, $alteration),
            'adjustment_id' => $adjustment?->getKey(),
            'alteration_request_id' => $alteration?->getKey(),
            'metadata' => array_filter([
                'nightly_basis' => $stay['nightly_basis'] ?? ($newRate === null ? null : 'total'),
                'recorded_by' => 'import',
            ]),
        ]);

        if ($alteration !== null) {
            // The change a person accepted has arrived: the request is applied
            // now, not when it was accepted. Nothing is sent to anybody.
            app(ChangeRequests::class)->channelApplied($alteration, $revision);
        }

        if ($adjustment !== null) {
            // What staff proposed is what the booking became: the record says
            // so. Nothing is sent to anybody.
            $adjustment->forceFill([
                'status' => ReservationAdjustment::ACCEPTED,
                'resolved_at' => now(),
                'metadata' => array_merge($adjustment->metadata ?? [], ['applied_by_revision' => $revision->getKey()]),
            ])->save();
        }

        return $revision;
    }

    /**
     * Read a booking's earlier revisions from Channex and store the missing
     * ones, at most once every {@see BACKFILL_MINUTES} minutes per booking.
     *
     * @return array{status: string, message: ?string, added: int}
     */
    public function backfill(Reservation $reservation): array
    {
        $account = $reservation->channel_account_id === null ? null : ChannelAccount::query()->find($reservation->channel_account_id);

        if ($reservation->source !== 'channex' || $account === null || $account->channel !== 'channex') {
            return [
                'status' => 'unsupported',
                'message' => 'This booking did not come through Channex, so there is no revision history to read: only what Habitat recorded is shown.',
                'added' => 0,
            ];
        }

        $key = 'reservation-revisions:'.$reservation->getKey();

        if (! Cache::add($key, now()->toIso8601String(), now()->addMinutes(self::BACKFILL_MINUTES))) {
            return [
                'status' => 'recent',
                'message' => sprintf('Read from Channex in the last %d minutes.', self::BACKFILL_MINUTES),
                'added' => 0,
            ];
        }

        $adapter = $this->adapters->make('channex');
        $bookingId = $adapter instanceof ChannexChannelAdapter ? $this->bookingId($reservation, $account, $adapter) : null;

        if (! $adapter instanceof ChannexChannelAdapter || $bookingId === null) {
            return [
                'status' => 'no_booking_id',
                'message' => 'Channex\'s id for this booking is not known yet, so its earlier changes cannot be read. Changes from now on are recorded as they arrive.',
                'added' => 0,
            ];
        }

        try {
            $rows = $adapter->bookingRevisions($account, $bookingId);
        } catch (ChannexRequestException $e) {
            // Tried again the next time the screen opens.
            Cache::forget($key);
            Log::warning('Could not read a booking\'s Channex revisions.', ['reservation_id' => $reservation->getKey(), 'error' => $e->getMessage()]);

            return [
                'status' => 'failed',
                'message' => 'Channex could not be read just now. What Habitat has recorded is shown.',
                'added' => 0,
            ];
        }

        $currency = BookedRate::currencyOf($reservation);
        $previous = null;
        $added = 0;

        foreach ($rows as $row) {
            $stay = ChannexChannelAdapter::stayOf($row);

            if ($stay['revision_id'] === null) {
                continue;
            }

            if (! $this->exists($reservation, 'channex', $stay['revision_id'])) {
                $kind = match (true) {
                    $stay['status'] === 'cancelled' => ReservationRevision::CANCELLED,
                    $previous === null => ReservationRevision::BOOKED,
                    default => ReservationRevision::MODIFIED,
                };

                ReservationRevision::query()->create([
                    'organization_id' => $reservation->organization_id,
                    'reservation_id' => $reservation->getKey(),
                    'source' => 'channex',
                    'external_revision_id' => $stay['revision_id'],
                    'external_booking_id' => $stay['booking_id'] ?? $bookingId,
                    'kind' => $kind,
                    'changed_at' => $this->when($stay['inserted_at']),
                    'currency' => $stay['currency'] ?? $currency,
                    'old_check_in' => $previous['check_in'] ?? null,
                    'old_check_out' => $previous['check_out'] ?? null,
                    'old_guests' => $previous['guests'] ?? null,
                    'old_total' => $previous['total'] ?? null,
                    'old_nightly_rate' => $previous['nightly_rate'] ?? null,
                    'new_check_in' => $stay['check_in'],
                    'new_check_out' => $stay['check_out'],
                    'new_guests' => $stay['guests'],
                    'new_total' => $stay['total'],
                    'new_nightly_rate' => $stay['nightly_rate'],
                    'payout' => $stay['payout'],
                    'changed_by' => $this->changedBy($account, $stay['ota_name'], $kind, null, null),
                    'metadata' => array_filter([
                        'nightly_basis' => $stay['nightly_basis'],
                        'recorded_by' => 'backfill',
                    ]),
                ]);
                $added++;
            }

            $previous = $stay;
        }

        return ['status' => 'read', 'message' => null, 'added' => $added];
    }

    /**
     * The booking's history, newest first: the channel's revisions and the
     * adjustments staff worked out here, each marked as which it is.
     *
     * @return list<array<string, mixed>>
     */
    public function history(Reservation $reservation): array
    {
        $revisions = ReservationRevision::query()
            ->where('reservation_id', $reservation->getKey())
            ->get()
            ->map(fn (ReservationRevision $revision): array => [
                'id' => $revision->getKey(),
                'type' => 'revision',
                'kind' => $revision->kind,
                'label' => match ($revision->kind) {
                    ReservationRevision::BOOKED => 'Booked',
                    ReservationRevision::CANCELLED => 'Cancelled',
                    default => 'Changed',
                },
                'source' => $revision->source,
                'changed_at' => $revision->changed_at?->toIso8601String() ?? $revision->created_at?->toIso8601String(),
                'changed_by' => $revision->changed_by,
                'old' => $revision->old_check_in === null && $revision->old_total === null ? null : self::stay(
                    $revision->old_check_in, $revision->old_check_out, $revision->old_guests, $revision->old_total, $revision->old_nightly_rate, $revision->currency,
                ),
                'new' => self::stay(
                    $revision->new_check_in, $revision->new_check_out, $revision->new_guests, $revision->new_total, $revision->new_nightly_rate, $revision->currency,
                ),
                'nightly_basis' => self::basisText($revision->metadata['nightly_basis'] ?? null),
                'payout' => $revision->payout === null ? null : self::money($revision->payout, $revision->currency),
                'adjustment_id' => $revision->adjustment_id,
                'alteration_request_id' => $revision->alteration_request_id,
            ]);

        $adjustments = ReservationAdjustment::query()
            ->with('createdBy')
            ->where('reservation_id', $reservation->getKey())
            ->get()
            ->map(fn (ReservationAdjustment $adjustment): array => [
                'id' => $adjustment->getKey(),
                'type' => 'adjustment',
                'kind' => $adjustment->status,
                'label' => 'Habitat adjustment: '.(ReservationAdjustment::LABELS[$adjustment->status] ?? $adjustment->status),
                'source' => 'habitat',
                'changed_at' => $adjustment->created_at?->toIso8601String(),
                'changed_by' => $adjustment->createdBy?->fullName() ?? 'Habitat',
                'old' => self::stay(
                    $adjustment->before_check_in, $adjustment->before_check_out, $adjustment->before_guests, $adjustment->before_total, $adjustment->before_nightly_rate, $adjustment->currency,
                ),
                'new' => self::stay(
                    $adjustment->proposed_check_in, $adjustment->proposed_check_out, $adjustment->proposed_guests, $adjustment->proposed_total, $adjustment->proposed_nightly_rate, $adjustment->currency,
                ),
                'nightly_basis' => match ($adjustment->price_basis) {
                    ReservationAdjustment::BASIS_TOTAL => 'Worked out from the new total.',
                    ReservationAdjustment::BASIS_NIGHTLY_RATE => 'A new nightly rate.',
                    default => 'The booked nightly rate, kept.',
                },
                'payout' => null,
                'adjustment_id' => $adjustment->getKey(),
                'alteration_request_id' => null,
            ]);

        /** @var Collection<int, array<string, mixed>> $all */
        $all = $revisions->concat($adjustments);

        return $all->sortByDesc(fn (array $entry): string => (string) $entry['changed_at'])->values()->all();
    }

    /**
     * The booking as Habitat last knew it from its channel: the newest
     * revision recorded here, or the booking itself.
     *
     * @return array{check_in: string, check_out: string, guests: ?int, total: ?int, nightly_rate: ?int}
     */
    private function lastKnown(Reservation $reservation): array
    {
        $latest = ReservationRevision::query()
            ->where('reservation_id', $reservation->getKey())
            ->whereNotNull('new_check_in')
            ->orderByDesc('changed_at')
            ->orderByDesc('created_at')
            ->first();

        if ($latest !== null) {
            return [
                'check_in' => $latest->new_check_in->toDateString(),
                'check_out' => $latest->new_check_out?->toDateString() ?? $reservation->check_out_date->toDateString(),
                'guests' => $latest->new_guests,
                'total' => $latest->new_total,
                'nightly_rate' => $latest->new_nightly_rate,
            ];
        }

        $reported = $reservation->source_metadata['total_amount'] ?? null;

        return [
            'check_in' => $reservation->check_in_date->toDateString(),
            'check_out' => $reservation->check_out_date->toDateString(),
            'guests' => $reservation->totalGuests(),
            'total' => is_numeric($reported) ? (int) $reported : (int) $reservation->grand_total,
            'nightly_rate' => null,
        ];
    }

    /**
     * The Channex booking id of a reservation: stored on it, on a revision
     * recorded here, or read from its conversation's thread, and kept on the
     * booking once found.
     */
    private function bookingId(Reservation $reservation, ChannelAccount $account, ChannexChannelAdapter $adapter): ?string
    {
        $known = $reservation->source_metadata['channex_booking_id'] ?? null;

        if (is_string($known) && $known !== '') {
            return $known;
        }

        $found = ReservationRevision::query()
            ->where('reservation_id', $reservation->getKey())
            ->whereNotNull('external_booking_id')
            ->value('external_booking_id');

        if (! is_string($found) || $found === '') {
            $thread = Conversation::query()
                ->where('reservation_id', $reservation->getKey())
                ->where('channel_account_id', $account->getKey())
                ->whereNotNull('external_thread_id')
                ->value('external_thread_id');

            $found = is_string($thread) && $thread !== '' ? $adapter->bookingIdOfThread($account, $thread) : null;
        }

        if ($found === null || $found === '') {
            return null;
        }

        $reservation->forceFill(['source_metadata' => array_merge($reservation->source_metadata ?? [], [
            'channex_booking_id' => $found,
        ])])->save();

        return $found;
    }

    /**
     * An open adjustment staff proposed, or a change request the guest made
     * and Habitat accepted, that this change carries out.
     *
     * @param  array{check_in: string, check_out: string, guests: int, total: int}  $new
     * @return array{0: ?ReservationAdjustment, 1: ?ReservationAlterationRequest}
     */
    private function explainedBy(Reservation $reservation, array $new): array
    {
        $alteration = ReservationAlterationRequest::query()
            ->where('reservation_id', $reservation->getKey())
            ->where('status', ReservationAlterationRequest::ACCEPTED)
            ->whereDate('requested_check_in', $new['check_in'])
            ->whereDate('requested_check_out', $new['check_out'])
            ->latest('resolved_at')
            ->first();

        $adjustment = ReservationAdjustment::query()
            ->where('reservation_id', $reservation->getKey())
            ->whereIn('status', [ReservationAdjustment::PROPOSED, ReservationAdjustment::GUEST_NOTIFIED])
            ->whereDate('proposed_check_in', $new['check_in'])
            ->whereDate('proposed_check_out', $new['check_out'])
            ->where(fn ($query) => $query->whereNull('proposed_guests')->orWhere('proposed_guests', $new['guests']))
            ->latest()
            ->first();

        return [$alteration === null ? $adjustment : null, $alteration];
    }

    private function changedBy(
        ChannelAccount $account,
        ?string $otaName,
        string $kind,
        ?ReservationAdjustment $adjustment,
        ?ReservationAlterationRequest $alteration,
    ): string {
        $site = self::siteName($otaName);
        $via = $account->channel === 'channex' ? ($site === null ? 'Channex' : $site.', through Channex') : ($site ?? ucfirst($account->channel));

        $what = match ($kind) {
            ReservationRevision::BOOKED => 'Booked on '.$via,
            ReservationRevision::CANCELLED => 'Cancelled on '.$via,
            default => $via,
        };

        if ($alteration !== null) {
            return sprintf('%s: the guest\'s change request, accepted in Habitat%s', $what, $alteration->resolvedBy !== null ? ' by '.$alteration->resolvedBy->fullName() : '');
        }

        if ($adjustment !== null) {
            return sprintf('%s: the change proposed in Habitat%s', $what, $adjustment->createdBy !== null ? ' by '.$adjustment->createdBy->fullName() : '');
        }

        return $what;
    }

    private static function siteName(?string $otaName): ?string
    {
        if ($otaName === null || trim($otaName) === '') {
            return null;
        }

        return match (Reservation::channelKey($otaName)) {
            'airbnb' => 'Airbnb',
            'booking.com' => 'Booking.com',
            'expedia' => 'Expedia',
            'vrbo' => 'Vrbo',
            'agoda' => 'Agoda',
            default => trim($otaName),
        };
    }

    private function exists(Reservation $reservation, string $source, string $key): bool
    {
        return ReservationRevision::query()
            ->where('reservation_id', $reservation->getKey())
            ->where('source', $source)
            ->where('external_revision_id', $key)
            ->exists();
    }

    private function when(?string $value): CarbonImmutable
    {
        if ($value === null) {
            return CarbonImmutable::now();
        }

        try {
            // Channex writes UTC without a zone.
            return CarbonImmutable::parse($value, 'UTC');
        } catch (\Throwable) {
            return CarbonImmutable::now();
        }
    }

    /**
     * @return array{check_in: ?string, check_out: ?string, nights: ?int, guests: ?int, total: ?array<string, mixed>, nightly_rate: ?array<string, mixed>}
     */
    public static function stay(
        ?CarbonImmutable $checkIn,
        ?CarbonImmutable $checkOut,
        ?int $guests,
        ?int $total,
        ?int $nightlyRate,
        string $currency,
    ): array {
        return [
            'check_in' => $checkIn?->toDateString(),
            'check_out' => $checkOut?->toDateString(),
            'nights' => $checkIn !== null && $checkOut !== null ? (int) $checkIn->diffInDays($checkOut) : null,
            'guests' => $guests,
            'total' => $total === null ? null : self::money($total, $currency),
            'nightly_rate' => $nightlyRate === null ? null : self::money($nightlyRate, $currency),
        ];
    }

    /**
     * @return array{amount: int, currency: string, formatted: string}
     */
    public static function money(int $amount, string $currency): array
    {
        return [
            'amount' => $amount,
            'currency' => $currency,
            'formatted' => Money::of($amount, $currency)->toDecimal(),
        ];
    }

    private static function basisText(?string $basis): ?string
    {
        return match ($basis) {
            'nightly_prices' => 'The nightly prices Channex sent, added up and divided by the nights.',
            'total' => 'The total divided by the nights: Channex sent no nightly prices.',
            default => null,
        };
    }
}
