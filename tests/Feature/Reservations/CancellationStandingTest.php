<?php

declare(strict_types=1);

namespace Tests\Feature\Reservations;

use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\CancellationPolicy;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationCharge;
use App\Domain\Reservations\Services\CancellationStanding;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Where a booking stands against its cancellation policy, on the property's
 * clock: the tier that applies now, the refund, and when it next changes.
 * Every amount, name and code here is made up.
 */
class CancellationStandingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private CancellationStanding $standing;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization();
        $this->standing = app(CancellationStanding::class);
    }

    // ------------------------------------------------------------------
    // A Habitat policy on a direct booking
    // ------------------------------------------------------------------

    public function test_a_direct_booking_inside_the_free_window_gets_everything_back(): void
    {
        $reservation = $this->direct($this->policy());

        $standing = $this->standing->evaluate($reservation, $this->at('2027-03-01 10:00'));

        $this->assertSame('known', $standing['status']);
        $this->assertFalse($standing['estimate']);
        $this->assertSame('Flexible fortnight', $standing['policy']['name']);
        $this->assertSame('full', $standing['stage']);
        $this->assertTrue($standing['applies_now']);
        $this->assertSame(105000, $standing['refund']['amount']);
        $this->assertSame(100.0, $standing['refund_percent']);
        $this->assertSame('Free cancellation up to 14 day(s) before arrival', $standing['tier']['label']);
        // The free window closes at the start of the 13th day before arrival.
        $this->assertSame('2027-03-07T00:00:00+00:00', $standing['next_change']['at']);
        $this->assertSame(55000, $standing['next_change']['refund']['amount']);
        $this->assertSame('Europe/Lisbon', $standing['timezone']);
    }

    public function test_exactly_at_the_threshold_the_free_window_still_applies_and_a_moment_later_the_next_tier_does(): void
    {
        $reservation = $this->direct($this->policy());

        $last = $this->standing->evaluate($reservation, $this->at('2027-03-06 23:59:59'));
        $this->assertSame('full', $last['stage']);
        $this->assertSame(14, $last['days_before_arrival']);

        $after = $this->standing->evaluate($reservation, $this->at('2027-03-07 00:00:00'));
        $this->assertSame('partial', $after['stage']);
        $this->assertTrue($after['applies_now']);
        // Half the nights, and the cleaning fee this policy always returns.
        $this->assertSame(55000, $after['refund']['amount']);
        $this->assertSame(50.0, $after['tier']['refund_percent']);
        $this->assertSame(7, $after['tier']['days_before']);
        $this->assertSame('2027-03-14T00:00:00+00:00', $after['next_change']['at']);
    }

    public function test_past_every_threshold_only_what_the_policy_always_returns_comes_back(): void
    {
        $reservation = $this->direct($this->policy());

        $standing = $this->standing->evaluate($reservation, $this->at('2027-03-15 09:00'));

        $this->assertSame('none', $standing['stage']);
        $this->assertFalse($standing['applies_now']);
        $this->assertSame(5000, $standing['refund']['amount']);
        $this->assertSame('No refund: past every refund threshold', $standing['tier']['label']);
        $this->assertNull($standing['next_change']);
    }

    public function test_after_check_in_no_tier_refunds_the_nights(): void
    {
        $reservation = $this->direct($this->policy());

        $standing = $this->standing->evaluate($reservation, $this->at('2027-03-21 12:00'));

        $this->assertSame('none', $standing['stage']);
        $this->assertSame(-1, $standing['days_before_arrival']);
    }

    public function test_a_refund_larger_than_what_was_paid_says_so(): void
    {
        $reservation = $this->direct($this->policy(), paid: 20000);

        $standing = $this->standing->evaluate($reservation, $this->at('2027-03-01 10:00'));

        $this->assertSame(105000, $standing['refund']['amount']);
        $this->assertSame(20000, $standing['paid']['amount']);
        $this->assertStringContainsString('cannot be more than was paid', (string) $standing['paid_note']);
    }

    public function test_the_copy_kept_at_booking_is_used_when_the_policy_is_gone(): void
    {
        $reservation = $this->direct(null);
        $reservation->forceFill(['cancellation_policy_snapshot' => [
            'name' => 'Thirty days', 'free_cancellation_days' => 30, 'tiers' => [], 'refund_cleaning_fee' => true, 'refund_taxes' => true,
        ]])->save();

        $standing = $this->standing->evaluate($reservation->fresh(), $this->at('2027-02-01 10:00'));

        $this->assertSame('known', $standing['status']);
        $this->assertSame('Thirty days', $standing['policy']['name']);
        $this->assertSame('full', $standing['stage']);
    }

    public function test_a_direct_booking_with_no_policy_says_so(): void
    {
        $standing = $this->standing->evaluate($this->direct(null), $this->at('2027-03-01 10:00'));

        $this->assertSame('unknown', $standing['status']);
        $this->assertNull($standing['refund']);
    }

    public function test_days_are_counted_on_the_propertys_own_calendar_west_of_greenwich(): void
    {
        // 20:00 in New York on 13 January is 01:00 on the 14th in UTC: seven
        // local days before a 20 January arrival, still inside a 7-day window.
        $policy = CancellationPolicy::query()->create([
            'organization_id' => $this->organization->getKey(), 'name' => 'Week', 'free_cancellation_days' => 7, 'tiers' => [],
        ]);
        $reservation = $this->direct($policy, timezone: 'America/New_York', checkIn: '2027-01-20', checkOut: '2027-01-23');

        $standing = $this->standing->evaluate($reservation, CarbonImmutable::parse('2027-01-13 20:00', 'America/New_York'));

        $this->assertSame('full', $standing['stage']);
        $this->assertSame(7, $standing['days_before_arrival']);
        $this->assertSame('America/New_York', $standing['timezone']);
        $this->assertSame('2027-01-20T15:00:00-05:00', $standing['check_in_at']);
    }

    // ------------------------------------------------------------------
    // An Airbnb policy known by name
    // ------------------------------------------------------------------

    public function test_an_airbnb_firm_policy_is_an_estimate_with_its_tiers_and_exact_deadlines(): void
    {
        $reservation = $this->airbnb(['cancellation_policy' => ['name' => 'Firm']]);

        $early = $this->standing->evaluate($reservation, $this->at('2027-05-01 12:00'));
        $this->assertSame('known', $early['status']);
        $this->assertTrue($early['estimate']);
        $this->assertSame(CancellationStanding::ESTIMATE, $early['estimate_note']);
        $this->assertSame('Firm', $early['policy']['name']);
        $this->assertSame('Sent by Airbnb with this booking', $early['policy']['source_label']);
        $this->assertSame('full', $early['stage']);
        $this->assertSame(86000, $early['refund']['amount']);
        // 30 days before the 15:00 check-in, in Lisbon's summer time.
        $this->assertSame('2027-05-11T15:00:00+01:00', $early['next_change']['at']);

        $atDeadline = $this->standing->evaluate($reservation, CarbonImmutable::parse('2027-05-11 15:00:00', 'Europe/Lisbon'));
        $this->assertSame('full', $atDeadline['stage']);

        $justAfter = $this->standing->evaluate($reservation, CarbonImmutable::parse('2027-05-11 15:00:01', 'Europe/Lisbon'));
        $this->assertSame('partial', $justAfter['stage']);
        $this->assertSame(46000, $justAfter['refund']['amount']);
        $this->assertSame(50.0, $justAfter['tier']['refund_percent']);

        $late = $this->standing->evaluate($reservation, $this->at('2027-06-05 12:00'));
        $this->assertSame('none', $late['stage']);
        $this->assertFalse($late['applies_now']);
        $this->assertSame(6000, $late['refund']['amount']);
    }

    public function test_after_check_in_a_flexible_policy_refunds_the_nights_not_yet_started_after_the_next(): void
    {
        $reservation = $this->airbnb(['cancellation_policy' => 'flexible']);

        // 10:00 on the second day: that night has not started (check-in is
        // 15:00), so it and the one after it are kept and the rest refunded.
        $standing = $this->standing->evaluate($reservation, $this->at('2027-06-11 10:00'));

        $this->assertSame('partial', $standing['stage']);
        $this->assertSame(40000, $standing['refund']['amount']);
        $this->assertSame('100% of the nights from 2027-06-12', $standing['tier']['label']);
    }

    public function test_a_strict_policy_refunds_in_full_within_48_hours_of_booking(): void
    {
        $reservation = $this->airbnb(['cancellation_policy' => 'strict_14_with_grace_period']);

        $standing = $this->standing->evaluate($reservation, $this->at('2027-04-02 09:00'));

        $this->assertSame('full', $standing['stage']);
        $this->assertSame('Full refund: cancelled within 48 hours of booking', $standing['tier']['label']);
    }

    public function test_a_long_stay_on_airbnb_follows_the_long_term_policy(): void
    {
        $reservation = $this->airbnb(['cancellation_policy' => 'strict'], nights: 35);

        $standing = $this->standing->evaluate($reservation, $this->at('2027-04-10 12:00'));

        $this->assertTrue($standing['long_term']);
        $this->assertSame('long_term', $standing['policy']['key']);
        $this->assertStringContainsString('long-term', (string) $standing['message']);
        // The first 30 nights are kept; the last five, and the fees, return.
        $this->assertSame(5 * 20000 + 6000, $standing['refund']['amount']);
        $this->assertSame('partial', $standing['stage']);
    }

    public function test_a_policy_known_only_by_name_is_named_and_not_worked_out(): void
    {
        $standing = $this->standing->evaluate($this->airbnb(['cancellation_policy' => 'Ultra relaxed 2099']), $this->at('2027-05-01 12:00'));

        $this->assertSame('name_only', $standing['status']);
        $this->assertSame('Ultra relaxed 2099', $standing['policy']['name']);
        $this->assertNull($standing['refund']);
        $this->assertStringContainsString('only by name', (string) $standing['message']);
    }

    public function test_a_channel_booking_without_a_policy_says_the_channel_did_not_provide_one(): void
    {
        $policy = $this->policy();
        $reservation = $this->airbnb([]);
        // A Habitat policy attached to a channel booking is not the guest's.
        $reservation->forceFill(['cancellation_policy_id' => $policy->getKey()])->save();

        $standing = $this->standing->evaluate($reservation->fresh(), $this->at('2027-05-01 12:00'));

        $this->assertSame('unknown', $standing['status']);
        $this->assertSame(CancellationStanding::NOT_PROVIDED, $standing['message']);
        $this->assertNull($standing['policy']);
    }

    public function test_an_airbnb_listing_connected_through_hostex_uses_its_current_policy(): void
    {
        $reservation = $this->airbnb([], source: 'hostex');
        $reservation->property->forceFill(['settings' => ['hostex' => [
            'channel_type' => 'airbnb',
            'price_rules' => ['cancellation_policy' => 'moderate'],
        ]]])->save();

        $standing = $this->standing->evaluate($reservation->fresh(), $this->at('2027-05-01 12:00'));

        $this->assertSame('known', $standing['status']);
        $this->assertSame('moderate', $standing['policy']['key']);
        $this->assertSame('listing', $standing['policy']['source']);
    }

    public function test_cancelled_enquiries_and_finished_stays_have_nothing_to_cancel(): void
    {
        $cancelled = $this->direct($this->policy());
        $cancelled->forceFill(['status' => 'cancelled'])->save();
        $this->assertSame('not_applicable', $this->standing->evaluate($cancelled->fresh(), $this->at('2027-03-01 10:00'))['status']);

        $inquiry = $this->direct($this->policy());
        $inquiry->forceFill(['status' => 'inquiry'])->save();
        $this->assertStringContainsString('No booking yet', (string) $this->standing->evaluate($inquiry->fresh(), $this->at('2027-03-01 10:00'))['message']);

        $over = $this->standing->evaluate($this->direct($this->policy()), $this->at('2027-03-25 11:00'));
        $this->assertSame('not_applicable', $over['status']);
    }

    // ------------------------------------------------------------------

    private function at(string $local): CarbonImmutable
    {
        return CarbonImmutable::parse($local, 'Europe/Lisbon');
    }

    private function policy(): CancellationPolicy
    {
        return CancellationPolicy::query()->where('name', 'Flexible fortnight')->first() ?? CancellationPolicy::query()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Flexible fortnight',
            'free_cancellation_days' => 14,
            'tiers' => [['days_before' => 7, 'refund_percent' => 50]],
            'refund_cleaning_fee' => true,
            'refund_taxes' => true,
        ]);
    }

    private function direct(
        ?CancellationPolicy $policy,
        int $paid = 105000,
        string $timezone = 'Europe/Lisbon',
        string $checkIn = '2027-03-20',
        string $checkOut = '2027-03-25',
    ): Reservation {
        $reservation = $this->reservation($timezone, $checkIn, $checkOut, [
            'source' => 'direct',
            'cancellation_policy_id' => $policy?->getKey(),
        ], accommodation: 100000);
        $reservation->forceFill(['paid_total' => $paid])->save();

        return $reservation->fresh();
    }

    /**
     * Four nights of 200.00 from 10 June, 60.00 of fees, booked on 1 April.
     *
     * @param  array<string, mixed>  $policy
     */
    private function airbnb(array $policy, int $nights = 4, string $source = 'channex'): Reservation
    {
        $checkIn = CarbonImmutable::parse('2027-06-10');
        $metadata = $source === 'hostex'
            ? ['hostex' => ['channel_type' => 'airbnb']] + $policy
            : ['booking_channel' => 'Airbnb'] + $policy;

        $reservation = $this->reservation('Europe/Lisbon', $checkIn->toDateString(), $checkIn->addDays($nights)->toDateString(), [
            'source' => $source,
            'external_confirmation_code' => 'HMTEST'.Str::upper(Str::random(4)),
            'source_metadata' => $metadata,
            'booked_at' => CarbonImmutable::parse('2027-04-01 10:00', 'Europe/Lisbon'),
        ], accommodation: $nights * 20000);

        return $reservation->fresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function reservation(string $timezone, string $checkIn, string $checkOut, array $attributes, int $accommodation): Reservation
    {
        $property = Property::factory()->active()->inTimezone($timezone)->create([
            'organization_id' => $this->organization->getKey(),
            'check_in_time' => '15:00',
            'check_out_time' => '11:00',
        ]);
        $listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
        ]);

        $reservation = Reservation::query()->create($attributes + [
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'listing_id' => $listing->getKey(),
            'confirmation_code' => 'T-'.Str::upper(Str::random(8)),
            'status' => 'confirmed',
            'check_in_date' => $checkIn,
            'check_out_date' => $checkOut,
            'nights' => CarbonImmutable::parse($checkIn)->diffInDays(CarbonImmutable::parse($checkOut)),
            'adults' => 2,
            'currency' => 'EUR',
        ]);
        $reservation->forceFill(['accommodation_total' => $accommodation, 'taxes_total' => 0])->save();

        $fee = $attributes['source'] === 'direct' ? 5000 : 6000;
        ReservationCharge::query()->create([
            'organization_id' => $this->organization->getKey(),
            'reservation_id' => $reservation->getKey(),
            'kind' => ReservationCharge::KIND_FEE,
            'code' => 'cleaning',
            'label' => 'Cleaning',
            'quantity' => 1,
            'unit_amount' => $fee,
            'amount' => $fee,
            'currency' => 'EUR',
            'is_refundable' => true,
        ]);

        return $reservation;
    }
}
