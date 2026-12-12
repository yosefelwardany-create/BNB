<?php

declare(strict_types=1);

namespace Tests\Feature\Reservations;

use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Availability\Support\CalendarBounds;
use App\Domain\Guests\Models\Guest;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\Models\PricingRule;
use App\Domain\Pricing\Models\Promotion;
use App\Domain\Properties\Models\CancellationPolicy;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\PropertyPhoto;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * How far the calendar reaches, and what it says about nights that are over.
 *
 * Twelve months back, so a person can see who stayed and what a night went
 * for; twelve months ahead, as far as anybody sells. A window beyond either
 * is refused with a 422 naming the dates allowed, never cut short, because a
 * night silently missing from a grid reads as free.
 *
 * A past night shows the booking that held it and the price that was in
 * effect where Habitat kept one — what the guest paid, else the manual price
 * set on it — and nothing where it kept none: today's rules say nothing about
 * what a night went for last spring.
 */
class CalendarReachTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private Property $property;

    private Listing $listing;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'UTC']);
        $this->admin = $this->createUser($this->organization);
        $this->property = Property::factory()->active()->inTimezone('UTC')->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Harbour Loft',
            'base_rate' => 12000,
            'minimum_nights' => 1,
        ]);
        $this->listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'currency' => 'EUR',
            'name' => 'Harbour Loft',
        ]);
    }

    public function test_a_past_window_shows_the_stays_that_held_it_and_what_they_were_sold_at(): void
    {
        $today = CarbonImmutable::today();
        $stay = $this->stay($today->subDays(40), $today->subDays(37), 'checked_out', [15500, 15500, 16000]);
        $this->manualPrice($today->subDays(30), 20000);

        $response = $this->asAdmin()
            ->getJson($this->url($today->subDays(45), $today->subDays(25)))
            ->assertOk();

        // The stay is there with its guest, though it ended weeks ago.
        $response->assertJsonPath('reservations.0.id', $stay->getKey())
            ->assertJsonPath('reservations.0.guest_name', 'Marta Quill')
            ->assertJsonPath('reservations.0.status', 'checked_out');

        $days = collect($response->json('listings.0.days'))->keyBy('date');

        // Sold nights: what the guest paid for each.
        $first = $days[$today->subDays(40)->toDateString()];
        $this->assertTrue($first['past']);
        $this->assertSame(1, $first['sold_units']);
        $this->assertSame(15500, $first['rate']);
        $this->assertSame('booked', $first['rate_source']);
        $this->assertSame(16000, $days[$today->subDays(38)->toDateString()]['rate']);

        // A night priced by hand and not sold: the manual price.
        $manual = $days[$today->subDays(30)->toDateString()];
        $this->assertSame(20000, $manual['rate']);
        $this->assertSame('manual', $manual['rate_source']);

        // A night nobody kept a price for: none, rather than today's rules.
        $plain = $days[$today->subDays(33)->toDateString()];
        $this->assertTrue($plain['past']);
        $this->assertNull($plain['rate']);
        $this->assertNull($plain['rate_source']);
    }

    public function test_a_window_across_today_marks_only_the_nights_that_are_over(): void
    {
        $today = CarbonImmutable::today();

        $days = collect($this->asAdmin()
            ->getJson($this->url($today->subDays(3), $today->addDays(3)))
            ->assertOk()
            ->json('listings.0.days'))
            ->keyBy('date');

        $this->assertTrue($days[$today->subDay()->toDateString()]['past']);

        // Tonight and after are unchanged: no past flag, priced by the rules
        // exactly as a channel is sent them.
        foreach ([$today, $today->addDay(), $today->addDays(2)] as $night) {
            $day = $days[$night->toDateString()];
            $this->assertArrayNotHasKey('past', $day);
            $this->assertArrayNotHasKey('rate_source', $day);
            $this->assertSame(12000, $day['rate']);
        }
    }

    public function test_a_night_that_is_over_cannot_be_changed_and_tonight_still_can(): void
    {
        $today = CarbonImmutable::today();
        $this->manualPrice($today->subDays(3), 20000);
        $url = "/api/v1/calendar/listings/{$this->listing->getKey()}/days";

        $this->asAdmin()
            ->patchJson($url, ['from' => $today->subDays(3)->toDateString(), 'to' => $today->addDay()->toDateString(), 'rate_override' => 9000])
            ->assertUnprocessable()
            ->assertJsonPath('errors.from.0', sprintf(
                'Nights before %s are over and stay as they were: past nights are read-only. Start the change on %s or later.',
                $today->toDateString(),
                $today->toDateString(),
            ));

        // Nothing changed, the past night included.
        $this->assertSame(20000, (int) CalendarDay::query()->where('listing_id', $this->listing->getKey())->whereDate('calendar_date', $today->subDays(3))->value('rate_override'));
        $this->assertFalse(CalendarDay::query()->where('listing_id', $this->listing->getKey())->whereDate('calendar_date', $today)->exists());

        $this->asAdmin()
            ->patchJson($url, ['from' => $today->toDateString(), 'to' => $today->addDay()->toDateString(), 'rate_override' => 9000])
            ->assertOk();
    }

    public function test_it_reaches_twelve_months_back_and_ahead_and_no_further(): void
    {
        $today = CarbonImmutable::today();
        $earliest = $today->subMonthsNoOverflow(12);
        $latest = $today->addMonthsNoOverflow(12);

        // The two edges themselves, each asked for as a month-wide window.
        $this->asAdmin()->getJson($this->url($earliest, $earliest->addMonth()))
            ->assertOk()
            ->assertJsonPath('bounds.earliest', $earliest->toDateString())
            ->assertJsonPath('bounds.latest', $latest->toDateString())
            ->assertJsonPath('bounds.today', $today->toDateString());

        // `to` is exclusive: the night before it is the last one shown.
        $this->asAdmin()->getJson($this->url($latest->subMonth(), $latest->addDay()))->assertOk();

        // Further back: refused, with the dates that may be asked for.
        $this->asAdmin()->getJson($this->url($earliest->subDays(5), $earliest->addDays(10)))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['from'])
            ->assertJsonPath('errors.from.0', sprintf(
                'The calendar reaches 12 months back and 12 months ahead: from %s to %s.',
                $earliest->format('j M Y'),
                $latest->format('j M Y'),
            ));

        // Further ahead: the same.
        $this->asAdmin()->getJson($this->url($latest->subDays(10), $latest->addDays(5)))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['to']);
    }

    public function test_one_request_is_still_capped_however_much_of_the_reach_it_asks_for(): void
    {
        $today = CarbonImmutable::today();
        $from = $today->subMonthsNoOverflow(12);

        // Both years in one request is within the reach and still not served
        // in one go: the window stops at the server's cap.
        $this->asAdmin()->getJson($this->url($from, $today->addMonthsNoOverflow(12)))
            ->assertOk()
            ->assertJsonPath('from', $from->toDateString())
            ->assertJsonPath('to', $from->addDays(400)->toDateString());
    }

    public function test_the_reach_is_measured_from_the_organizations_today(): void
    {
        // 23:30 in London is already tomorrow in Tokyo.
        $now = CarbonImmutable::parse('2026-12-12 23:30:00', 'UTC');

        $tokyo = CalendarBounds::for('Asia/Tokyo', $now);
        $this->assertSame('2026-12-13', $tokyo->today()->toDateString());
        $this->assertSame('2025-12-13', $tokyo->earliest()->toDateString());
        $this->assertSame('2027-12-13', $tokyo->latest()->toDateString());

        $this->assertSame('2026-12-12', CalendarBounds::for(null, $now)->today()->toDateString());

        // A leap day does not spill into March.
        $leap = CalendarBounds::for('UTC', CarbonImmutable::parse('2028-02-29 12:00:00', 'UTC'));
        $this->assertSame('2027-02-28', $leap->earliest()->toDateString());
        $this->assertSame('2029-02-28', $leap->latest()->toDateString());
    }

    public function test_the_month_view_lists_each_listing_with_a_photo_to_know_it_by(): void
    {
        PropertyPhoto::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'disk' => 'public',
            'path' => 'photos/harbour-loft.jpg',
            'position' => 0,
        ]);
        $bare = Property::factory()->active()->inTimezone('UTC')->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Attic Room',
        ]);
        Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $bare->getKey(),
            'currency' => 'EUR',
            'name' => 'Attic Room',
        ]);

        $rail = collect($this->asAdmin()->getJson('/api/v1/calendar/listings')
            ->assertOk()
            ->assertJsonPath('meta.bounds.today', CarbonImmutable::today()->toDateString())
            ->json('data'))
            ->keyBy('listing_name');

        $this->assertCount(2, $rail);
        $this->assertStringContainsString('photos/harbour-loft.jpg', (string) $rail['Harbour Loft']['photo_url']);
        $this->assertSame($this->listing->getKey(), $rail['Harbour Loft']['listing_id']);
        $this->assertSame('EUR', $rail['Harbour Loft']['currency']);
        // No photo: the screen draws initials instead.
        $this->assertNull($rail['Attic Room']['photo_url']);
    }

    public function test_the_sidebar_reports_only_what_habitat_holds(): void
    {
        $policy = CancellationPolicy::query()->firstOrFail();
        $this->listing->forceFill([
            'minimum_nights' => 3,
            'maximum_nights' => 28,
            'advance_notice_hours' => 24,
            'booking_window_days' => 180,
            'cancellation_policy_id' => $policy->getKey(),
        ])->save();

        $rule = fn (array $attributes) => PricingRule::query()->create($attributes + [
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'name' => 'Rule '.Str::random(4),
            'kind' => PricingRule::KIND_LENGTH_OF_STAY,
            'adjustment_type' => PricingRule::ADJUST_DECREASE_PERCENT,
            'adjustment_value' => 1000,
            'conditions' => ['nights_min' => 7],
        ]);
        $rule(['name' => 'Weekly']);
        $rule(['name' => 'Switched off', 'is_active' => false]);
        // A surcharge is not a discount.
        $rule(['name' => 'Short stay', 'kind' => PricingRule::KIND_CUSTOM, 'adjustment_type' => PricingRule::ADJUST_INCREASE_PERCENT, 'conditions' => ['nights_max' => 2]]);
        // Neither is a discount that has nothing to do with the length of stay.
        $rule(['name' => 'Tuesdays', 'kind' => PricingRule::KIND_DAY_OF_WEEK, 'conditions' => ['day_of_week' => [2]]]);

        $promotion = fn (array $attributes) => Promotion::query()->create($attributes + [
            'organization_id' => $this->organization->getKey(),
            'name' => 'Promotion '.Str::random(4),
            'discount_type' => Promotion::PERCENT,
            'discount_value' => 15,
        ]);
        $promotion(['name' => 'Five nights or more', 'minimum_nights' => 5, 'property_ids' => [$this->property->getKey()]]);
        $promotion(['name' => 'Typed at checkout', 'code' => 'SPRING']);
        $promotion(['name' => 'Somewhere else', 'property_ids' => [(string) Str::ulid()]]);

        $this->property->forceFill(['settings' => ['hostex' => [
            'channel_type' => 'airbnb',
            'price_rules' => [
                'minimum_stay' => 28,
                'maximum_stay' => 365,
                'advance_notice' => 0,
                'availability_window' => 365,
                'cancellation_policy' => 'firm',
                'long_term_cancellation_policy' => 'strict_long_term',
                'long_term_discount' => [['nights' => 28, 'discount' => 20], ['nonsense' => true]],
            ],
        ]]])->save();

        $data = $this->asAdmin()
            ->getJson("/api/v1/calendar/listings/{$this->listing->getKey()}/summary")
            ->assertOk()
            ->json('data');

        $this->assertSame([
            'minimum_nights' => 3,
            'maximum_nights' => 28,
            'advance_notice_hours' => 24,
            'booking_window_days' => 180,
        ], $data['availability']);

        $this->assertSame(['Weekly', 'Five nights or more'], array_column($data['discounts'], 'name'));
        $this->assertSame(7, $data['discounts'][0]['minimum_nights']);
        $this->assertEquals(10, $data['discounts'][0]['percent']);
        $this->assertSame('promotion', $data['discounts'][1]['source']);
        $this->assertEquals(15, $data['discounts'][1]['percent']);

        $this->assertSame($policy->name, $data['cancellation']['name']);

        // The channel's own rules, named as the channel's.
        $this->assertSame('Airbnb', $data['channel']['name']);
        $this->assertSame(28, $data['channel']['minimum_nights']);
        $this->assertSame(0, $data['channel']['advance_notice_hours']);
        $this->assertSame('Firm', $data['channel']['cancellation_policy']);
        $this->assertSame('Strict long term', $data['channel']['long_term_cancellation_policy']);
        $this->assertSame([['kind' => 'length_of_stay', 'percent' => 20, 'threshold' => 28]], $data['channel']['discounts']);
    }

    public function test_the_sidebar_says_nothing_it_does_not_have(): void
    {
        $this->listing->forceFill(['maximum_nights' => null])->save();
        $this->property->forceFill(['maximum_nights' => null, 'cancellation_policy_id' => null])->save();

        $data = $this->asAdmin()
            ->getJson("/api/v1/calendar/listings/{$this->listing->getKey()}/summary")
            ->assertOk()
            ->json('data');

        $this->assertSame([], $data['discounts']);
        $this->assertNull($data['cancellation']);
        $this->assertNull($data['channel']);
        $this->assertNull($data['availability']['maximum_nights']);
        $this->assertNull($data['availability']['advance_notice_hours']);
        $this->assertNull($data['availability']['booking_window_days']);
    }

    public function test_a_member_kept_to_other_properties_sees_neither_this_listing_nor_its_sidebar(): void
    {
        $elsewhere = Property::factory()->active()->inTimezone('UTC')->create(['organization_id' => $this->organization->getKey()]);
        $theirs = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $elsewhere->getKey(),
            'currency' => 'EUR',
            'name' => 'Their flat',
        ]);

        $manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $manager->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($elsewhere->getKey());

        $this->actingAsUser($manager, $this->organization)
            ->getJson("/api/v1/calendar/listings/{$this->listing->getKey()}/summary")
            ->assertForbidden();

        $this->actingAsUser($manager, $this->organization)
            ->getJson('/api/v1/calendar/listings')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.listing_id', $theirs->getKey());

        $this->actingAsUser($manager, $this->organization)
            ->getJson("/api/v1/calendar/listings/{$theirs->getKey()}/summary")
            ->assertOk();
    }

    // ------------------------------------------------------------------

    private function asAdmin(): static
    {
        return $this->actingAsUser($this->admin, $this->organization);
    }

    private function url(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return sprintf('/api/v1/calendar?from=%s&to=%s', $from->toDateString(), $to->toDateString());
    }

    /**
     * @param  list<int>  $rates  what each night was sold at
     */
    private function stay(CarbonImmutable $in, CarbonImmutable $out, string $status, array $rates): Reservation
    {
        $guest = Guest::query()->create([
            'organization_id' => $this->organization->getKey(),
            'first_name' => 'Marta',
            'last_name' => 'Quill',
        ]);

        $reservation = Reservation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'guest_id' => $guest->getKey(),
            'source' => 'direct',
            'confirmation_code' => 'T-'.Str::upper(Str::random(8)),
            'status' => $status,
            'check_in_date' => $in->toDateString(),
            'check_out_date' => $out->toDateString(),
            'nights' => (int) $in->diffInDays($out),
            'adults' => 2,
            'currency' => 'EUR',
        ]);

        foreach ($rates as $offset => $rate) {
            ReservationNight::query()->create([
                'organization_id' => $this->organization->getKey(),
                'reservation_id' => $reservation->getKey(),
                'stay_date' => $in->addDays($offset)->toDateString(),
                'rate_amount' => $rate,
                'currency' => 'EUR',
            ]);
        }

        return $reservation;
    }

    private function manualPrice(CarbonImmutable $night, int $rate): void
    {
        CalendarDay::query()->create([
            'organization_id' => $this->organization->getKey(),
            'listing_id' => $this->listing->getKey(),
            'calendar_date' => $night->toDateString(),
            'rate_override' => $rate,
        ]);
    }
}
