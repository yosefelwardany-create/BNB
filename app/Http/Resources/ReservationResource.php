<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Channels\Services\HostexReservationView;
use App\Domain\Channels\Services\InquiryAnswers;
use App\Domain\Channels\Services\InquiryAutoApproval;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationCharge;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Reservations\Models\ReservationStatusChange;
use App\Domain\Websites\Models\WebsiteCheckout;
use App\Domain\Websites\Support\ShopifyRefundDue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Reservation $resource
 */
class ReservationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $reservation = $this->resource;
        $hostex = $reservation->source === 'hostex' ? HostexReservationView::for($reservation) : null;
        if ($hostex !== null && ($request->user()?->can('reservations.update') ?? false)) {
            $hostex['host_notes'] = $reservation->source_metadata['hostex']['remarks'] ?? null;
        }
        $sourceMoney = static fn (?array $money): ?array => isset($money['currency'], $money['amount']) ? $money : null;

        return [
            'id' => $reservation->getKey(),
            'confirmation_code' => $reservation->confirmation_code,
            'display_reference' => $reservation->external_confirmation_code ?? $reservation->external_reservation_id ?? $reservation->confirmation_code,
            'reference_label' => $reservation->external_confirmation_code !== null ? (($hostex['channel_type'] ?? $reservation->source) === 'airbnb' ? 'Airbnb confirmation' : 'Channel reference') : ($reservation->external_reservation_id !== null ? ($hostex !== null ? 'Hostex stay reference' : 'Channel reference') : 'Internal reference'),
            'hostex' => $hostex,
            'status' => $reservation->status->value,
            'status_label' => $reservation->status->label(),
            'status_colour' => $reservation->status->colour(),
            'blocks_inventory' => $reservation->blocksInventory(),

            'source' => $reservation->source,
            // Where the guest booked: the website, Airbnb, by hand.
            'booking_channel' => $reservation->bookingChannel(),
            'external_reservation_id' => $reservation->external_reservation_id,
            // An Airbnb inquiry: what was sent to it from Habitat (a
            // pre-approval or a special offer), and whether it can be answered
            // from here, or why not.
            'inquiry_answer' => $this->inquiryAnswer($reservation),
            'external_confirmation_code' => $reservation->external_confirmation_code,

            'property_id' => $reservation->property_id,
            'listing_id' => $reservation->listing_id,
            'unit_id' => $reservation->unit_id,
            'unit_type_id' => $reservation->unit_type_id,
            'guest_id' => $reservation->guest_id,

            'stay' => [
                'check_in_date' => $reservation->check_in_date->toDateString(),
                'check_out_date' => $reservation->check_out_date->toDateString(),
                'nights' => (int) $reservation->nights,
                'check_in_time' => $this->timeString($reservation->check_in_time),
                'check_out_time' => $this->timeString($reservation->check_out_time),
                'days_until_arrival' => $reservation->daysUntilArrival(),
            ],

            'guests' => $reservation->guestCounts(),

            'currency' => $reservation->currency === 'XXX' ? null : $reservation->currency,
            'financials' => $hostex !== null ? [
                'accommodation' => $sourceMoney($hostex['financials']['accommodation']),
                'fees' => null, 'taxes' => $sourceMoney($hostex['financials']['tax']), 'discounts' => null,
                'grand_total' => $sourceMoney($hostex['financials']['reservation_rate']),
                'paid' => null, 'refunded' => null, 'balance_due' => null,
                'channel_commission' => $reservation->channel_commission,
                'expected_payout' => null,
                'average_daily_rate' => $sourceMoney($hostex['financials']['average_nightly_accommodation']),
            ] : [
                'accommodation' => $reservation->accommodationTotal()->jsonSerialize(),
                'fees' => $reservation->feesTotal()->jsonSerialize(),
                'taxes' => $reservation->taxesTotal()->jsonSerialize(),
                'discounts' => $reservation->discountsTotal()->jsonSerialize(),
                'grand_total' => $reservation->grandTotal()->jsonSerialize(),
                'paid' => $reservation->paidTotal()->jsonSerialize(),
                'refunded' => $reservation->refundedTotal()->jsonSerialize(),
                'balance_due' => $reservation->balanceDue()->jsonSerialize(),
                'channel_commission' => (int) $reservation->channel_commission,
                'expected_payout' => (int) $reservation->expected_payout,
                'average_daily_rate' => $reservation->averageDailyRate()->jsonSerialize(),
            ],

            'cancellation' => [
                'policy_id' => $reservation->cancellation_policy_id,
                'policy' => $reservation->cancellation_policy_snapshot,
                'cancelled_at' => $reservation->cancelled_at?->toIso8601String(),
                'cancelled_by' => $reservation->cancelled_by,
                'reason' => $reservation->cancellation_reason,
                'refund' => $hostex !== null ? null : (int) $reservation->cancellation_refund,
            ],

            'guest_notes' => $reservation->guest_notes,
            'internal_notes' => $this->when(
                $request->user()?->can('reservations.update') ?? false,
                $reservation->internal_notes,
            ),

            'booked_at' => $reservation->booked_at?->toIso8601String(),
            'confirmed_at' => $reservation->confirmed_at?->toIso8601String(),
            'checked_in_at' => $reservation->checked_in_at?->toIso8601String(),
            'checked_out_at' => $reservation->checked_out_at?->toIso8601String(),
            'hold_expires_at' => $reservation->hold_expires_at?->toIso8601String(),
            // Made on a booking website: whether it is a request waiting for
            // the host's answer, and the moment it is declined unanswered.
            'website_request' => $this->whenLoaded('websiteCheckout', fn (): ?array => $reservation->websiteCheckout === null ? null : [
                'status' => $reservation->websiteCheckout->status,
                'mode' => $reservation->websiteCheckout->mode,
                'answer_by' => $reservation->websiteCheckout->status === WebsiteCheckout::STATUS_REQUESTED
                    ? $reservation->websiteCheckout->hold_expires_at->toIso8601String()
                    : null,
                // Paid on the client's Shopify store and since cancelled: the
                // refund is made there, by staff.
                'refund_on_store' => $this->refundOnStore($reservation),
            ]),
            'booking_lead_time_days' => $reservation->bookingLeadTimeDays(),

            'property' => new PropertyResource($this->whenLoaded('property')),
            /*
             * The picture on the booking's card: the property's cover, as a URL
             * and nothing else. Only where the list asked for it, which costs
             * one query for the page; null for a property with no photos, so
             * the card draws its own placeholder rather than a broken image.
             */
            'cover_photo_url' => $this->when(
                $reservation->relationLoaded('property') && $reservation->property?->relationLoaded('coverPhoto') === true,
                fn (): ?string => $reservation->property->coverPhoto?->url(),
            ),
            'guest' => new GuestResource($this->whenLoaded('guest')),
            'unit' => new UnitResource($this->whenLoaded('unit')),

            'nights_breakdown' => $this->whenLoaded('stayNights', fn () => $reservation->stayNights
                ->map(fn (ReservationNight $night): array => [
                    'date' => $night->stay_date->toDateString(),
                    'rate' => $night->rate()->jsonSerialize(),
                    'unit_id' => $night->unit_id,
                    'recognised' => $night->recognised_at !== null,
                    // The full trace is available on request; the list view
                    // only needs a one-line explanation.
                    'pricing_trace' => $night->pricing_trace,
                ])->all()),

            'charges' => $this->whenLoaded('charges', fn () => $reservation->charges
                ->map(fn (ReservationCharge $charge): array => [
                    'id' => $charge->getKey(),
                    'kind' => $charge->kind,
                    'code' => $charge->code,
                    'label' => $charge->label,
                    'description' => $charge->description,
                    'quantity' => (int) $charge->quantity,
                    'amount' => $charge->amount()->jsonSerialize(),
                    'is_taxable' => $charge->is_taxable,
                    'is_refundable' => $charge->is_refundable,
                    'origin' => $charge->origin,
                    'calculation' => $charge->calculation_trace,
                ])->all()),

            'status_history' => $this->whenLoaded('statusChanges', fn () => $reservation->statusChanges
                ->map(fn (ReservationStatusChange $change): array => [
                    'from' => $change->from_status,
                    'to' => $change->to_status,
                    'reason' => $change->reason,
                    'actor_type' => $change->actor_type,
                    'by' => $change->relationLoaded('user') ? $change->user?->fullName() : null,
                    'at' => $change->created_at?->toIso8601String(),
                ])->all()),

            'created_at' => $reservation->created_at?->toIso8601String(),
            'updated_at' => $reservation->updated_at?->toIso8601String(),
        ];
    }

    private function timeString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return $value instanceof \DateTimeInterface
            ? $value->format('H:i')
            : substr((string) $value, 0, 5);
    }

    /**
     * @return array{amount: array<string, mixed>, order_name: string, order_url: string|null}|null
     */
    private function refundOnStore(Reservation $reservation): ?array
    {
        $due = ShopifyRefundDue::for($reservation);

        return $due === null ? null : ['amount' => $due['amount']->jsonSerialize()] + $due;
    }

    /**
     * @return array{sent: ?array<string, mixed>, can_preapprove: bool, can_offer: bool, reason: ?string}|null
     */
    private function inquiryAnswer(Reservation $reservation): ?array
    {
        if (! in_array($reservation->status, [ReservationStatus::Inquiry, ReservationStatus::PreApproved], true)) {
            return null;
        }

        $answers = app(InquiryAnswers::class);
        $sent = $reservation->source_metadata[InquiryAnswers::META] ?? null;
        $reason = $answers->cannotAnswer($reservation);

        $auto = $reservation->source_metadata[InquiryAutoApproval::META] ?? null;

        return [
            'sent' => is_array($sent) ? array_intersect_key($sent, array_flip(['type', 'total_price', 'currency', 'answered_at', 'answered_by', 'by_agent'])) : null,
            'can_preapprove' => $answers->cannotAnswer($reservation, InquiryAnswers::PREAPPROVAL) === null,
            'can_offer' => $reason === null,
            'reason' => $reason,
            // What the agent made of it, where it was allowed to pre-approve:
            // left for a person, and why. Null when it never looked.
            'auto' => is_array($auto) && in_array($auto['status'] ?? null, ['skipped', 'failed'], true) ? [
                'status' => $auto['status'],
                'reasons' => array_values(array_filter((array) ($auto['reasons'] ?? []), 'is_string')),
                'at' => $auto['at'] ?? null,
            ] : null,
        ];
    }
}
