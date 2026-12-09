<?php

declare(strict_types=1);

namespace App\Domain\Channels\Services;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Integrations\Contracts\ChannelAdapterInterface;
use App\Domain\Integrations\Exceptions\ChannexRequestException;
use App\Domain\Integrations\Providers\Channels\ChannexChannelAdapter;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Exceptions\AdjustmentRefusedException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;

/**
 * Answering an Airbnb inquiry from Habitat: a pre-approval, or a special
 * offer for the whole stay, through Channex's `live_feed/{id}/resolve`.
 *
 * Only ever a person's decision, confirmed in a dialog. Channex offers no
 * decline (an inquiry left unanswered lapses), and an offer cannot be
 * withdrawn or changed once sent, so nothing here runs on its own. What was
 * sent, by whom and when is kept on the inquiry (`source_metadata`), and
 * only after Channex took it.
 */
final class InquiryAnswers
{
    public const META = 'inquiry_answer';

    public const PREAPPROVAL = 'preapproval';

    public const SPECIAL_OFFER = 'special_offer';

    public function __construct(
        private readonly ChannelAdapterRegistry $adapters,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The live-feed event the inquiry came in as, when it is known: an
     * inquiry read only from its thread's system line has none.
     */
    public static function eventIdOf(Reservation $reservation): ?string
    {
        $id = (string) $reservation->external_reservation_id;

        if (! str_starts_with($id, ChannexChannelAdapter::INQUIRY)) {
            return null;
        }

        $event = substr($id, strlen(ChannexChannelAdapter::INQUIRY));

        return $event === '' || str_starts_with($event, 'thread:') ? null : $event;
    }

    /**
     * Why this inquiry cannot be answered from Habitat, or null when it can.
     */
    public function cannotAnswer(Reservation $reservation, ?string $type = null): ?string
    {
        if (! in_array($reservation->status, [ReservationStatus::Inquiry, ReservationStatus::PreApproved], true)) {
            return 'Only an inquiry can be pre-approved or sent an offer.';
        }

        if ($reservation->source !== 'channex' || ! $this->adapters->make('channex')->supports(ChannelAdapterInterface::CAPABILITY_ANSWER_INQUIRIES)) {
            return 'This inquiry did not come through Channex. Answer it on Airbnb.';
        }

        if (self::eventIdOf($reservation) === null) {
            return 'Channex did not say which live-feed event this inquiry is, so it can only be answered on Airbnb.';
        }

        $checkIn = $reservation->check_in_date;
        if ($checkIn !== null && CarbonImmutable::parse($checkIn->toDateString())->lt(CarbonImmutable::today())) {
            return 'The dates asked about have passed.';
        }

        $answered = $reservation->source_metadata[self::META]['type'] ?? null;
        if ($type === self::PREAPPROVAL && $answered !== null) {
            return $answered === self::PREAPPROVAL ? 'This guest is already pre-approved.' : 'A special offer has already been sent.';
        }

        return null;
    }

    /**
     * @throws AdjustmentRefusedException
     */
    public function preapprove(Reservation $reservation, User $user): Reservation
    {
        return $this->send($reservation, self::PREAPPROVAL, null, $user);
    }

    /**
     * @param  int  $total  the whole stay, nights and cleaning, not taxes, as a
     *                      whole number in the listing's currency
     *
     * @throws AdjustmentRefusedException
     */
    public function specialOffer(Reservation $reservation, int $total, User $user): Reservation
    {
        if ($total < 1) {
            throw new AdjustmentRefusedException('An offer needs a price for the whole stay.');
        }

        return $this->send($reservation, self::SPECIAL_OFFER, $total, $user);
    }

    private function send(Reservation $reservation, string $type, ?int $total, User $user): Reservation
    {
        $reason = $this->cannotAnswer($reservation, $type);

        if ($reason !== null) {
            throw new AdjustmentRefusedException($reason);
        }

        $adapter = $this->adapters->make('channex');
        $account = $reservation->channelAccount;

        if (! $adapter instanceof ChannexChannelAdapter || $account === null) {
            throw new AdjustmentRefusedException('This inquiry did not come through Channex. Answer it on Airbnb.');
        }

        try {
            $adapter->answerInquiry($account, (string) self::eventIdOf($reservation), $total);
        } catch (ChannexRequestException $e) {
            throw new AdjustmentRefusedException('Channex did not take the answer, so nothing was sent: '.$e->getMessage());
        }

        $before = $reservation->status;
        $metadata = $reservation->source_metadata ?? [];
        $metadata[self::META] = array_filter([
            'type' => $type,
            'total_price' => $total,
            'currency' => $total === null ? null : $reservation->currency,
            'answered_at' => now()->toIso8601String(),
            'answered_by_id' => $user->getKey(),
            'answered_by' => $user->name ?? null,
        ], static fn (mixed $value): bool => $value !== null);

        $reservation->forceFill([
            'source_metadata' => $metadata,
            'status' => $type === self::PREAPPROVAL ? ReservationStatus::PreApproved : $reservation->status,
        ])->save();

        $this->audit->record(
            action: 'reservation.inquiry.'.$type,
            subject: $reservation,
            oldValues: ['status' => $before->value],
            newValues: array_filter(['status' => $reservation->status->value, 'total_price' => $total], static fn (mixed $value): bool => $value !== null),
        );

        return $reservation;
    }
}
