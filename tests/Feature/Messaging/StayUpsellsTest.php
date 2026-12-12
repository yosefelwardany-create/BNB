<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Availability\Models\CalendarBlock;
use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Guests\Models\Guest;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Upsells\Models\UpsellProduct;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Offers for a guest's own stay: an extra night in a one- or two-night gap
 * next to it, a late checkout when nobody arrives that day, an early
 * check-in when nobody leaves. Priced by the pricing engine, the minimum
 * nightly price held. Text for the composer only: nothing is sent.
 *
 * Every name and code here is made up.
 */
class StayUpsellsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private Listing $listing;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // 09:00 on Saturday 12 December in Lisbon.
        $this->travelTo(CarbonImmutable::parse('2026-12-12 09:00:00', 'UTC'));

        $this->organization = $this->createOrganization();
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->actingAsUser($this->admin, $this->organization);
        $this->property = Property::factory()->active()->inTimezone('Europe/Lisbon')->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Harbour House',
            'max_occupancy' => 4,
            'base_rate' => 12000,
            'cleaning_fee' => 4000,
            'minimum_nights' => 1,
            'check_in_time' => '16:00',
            'check_out_time' => '10:00',
        ]);
        $this->listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'name' => 'Harbour House',
            'is_primary' => true,
        ]);
        DB::table('platform_settings')->updateOrInsert(
            ['key' => 'channels.act_on_messages_from'],
            ['value' => json_encode(['value' => now()->subDays(2)->toIso8601String()]), 'updated_at' => now(), 'created_at' => now()],
        );
    }

    public function test_a_one_night_gap_after_the_stay_is_offered_at_the_discounted_rate(): void
    {
        $conversation = $this->thread($this->reservation(5, 8));
        $this->reservation(9, 12);

        $offers = $this->offers($conversation);
        $night = $this->offer($offers, 'extra_night', 'after');

        $this->assertSame([$this->day(8)], $night['dates']);
        $this->assertSame($this->day(9), $night['new_check_out']);
        $this->assertSame(['amount' => 12000, 'currency' => 'EUR', 'formatted' => '120.00'], $night['usual']);
        $this->assertSame(10800, $night['price']['amount']);
        $this->assertSame('EUR', $night['price']['currency']);
        $this->assertSame(10, $night['discount_applied_percent']);
        $this->assertStringContainsString('Hi Robin, good news: the place is still free for the night of Sunday 20 December, right after your stay', $night['text']);
        $this->assertStringContainsString('EUR 108', $night['text']);
        $this->assertStringContainsString('10% off', $night['text']);

        // Three or more free nights before arrival is an open calendar, not a gap.
        $this->assertNull($this->offer($offers, 'extra_night', 'before'));
    }

    public function test_a_two_night_gap_before_arrival_is_offered_whole(): void
    {
        $this->reservation(1, 3);
        $conversation = $this->thread($this->reservation(5, 8));

        $night = $this->offer($this->offers($conversation), 'extra_night', 'before');

        $this->assertSame([$this->day(3), $this->day(4)], $night['dates']);
        $this->assertSame($this->day(3), $night['new_check_in']);
        $this->assertSame(2 * 10800, $night['price']['amount']);
        $this->assertStringContainsString('the nights of Tuesday 15 December and Wednesday 16 December', $night['text']);
    }

    public function test_blocks_and_blocked_days_are_not_free(): void
    {
        $conversation = $this->thread($this->reservation(5, 8));
        // A cleaning block on the departure night and a blocked day before arrival.
        CalendarBlock::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'kind' => CalendarBlock::KIND_MAINTENANCE,
            'start_date' => $this->day(8),
            'end_date' => $this->day(9),
            'title' => 'Boiler service',
        ]);
        CalendarDay::query()->create([
            'organization_id' => $this->organization->getKey(),
            'listing_id' => $this->listing->getKey(),
            'calendar_date' => $this->day(4),
            'is_blocked' => true,
        ]);
        // A booking after the block: the gap would otherwise be one night.
        $this->reservation(9, 11);

        $this->assertSame([], $this->offers($conversation));
    }

    public function test_only_one_or_two_free_nights_make_a_gap(): void
    {
        $conversation = $this->thread($this->reservation(5, 8));
        $this->reservation(11, 14);

        // Three free nights after departure: no extra-night offer, but the
        // departure day is free for a late checkout.
        $offers = $this->offers($conversation);
        $this->assertNull($this->offer($offers, 'extra_night', 'after'));
        $this->assertNotNull($this->offer($offers, 'late_checkout'));
    }

    public function test_a_late_checkout_needs_nobody_arriving_that_day_and_an_early_check_in_nobody_leaving(): void
    {
        $conversation = $this->thread($this->reservation(5, 8));
        $this->reservation(8, 10);
        $this->reservation(2, 5);

        $offers = $this->offers($conversation);

        $this->assertNull($this->offer($offers, 'late_checkout'));
        $this->assertNull($this->offer($offers, 'early_check_in'));
        $this->assertNull($this->offer($offers, 'extra_night', 'after'));
        $this->assertNull($this->offer($offers, 'extra_night', 'before'));
    }

    public function test_a_late_checkout_takes_the_price_of_the_propertys_extra_or_leaves_it_to_fill_in(): void
    {
        $conversation = $this->thread($this->reservation(5, 8));

        $late = $this->offer($this->offers($conversation), 'late_checkout');
        $this->assertTrue($late['needs_price']);
        $this->assertNull($late['price']);
        $this->assertStringContainsString('[price]', $late['text']);
        $this->assertStringContainsString('checkout is usually at 10:00', $late['text']);
        $this->assertStringContainsString('fill in', $late['price_note']);

        UpsellProduct::query()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Late checkout (until 14:00)',
            'code' => 'late-check-out',
            'kind' => 'other',
            'price' => 2500,
            'currency' => 'EUR',
        ]);

        $late = $this->offer($this->offers($conversation), 'late_checkout');
        $this->assertFalse($late['needs_price']);
        $this->assertSame(2500, $late['price']['amount']);
        $this->assertStringContainsString('for EUR 25.', $late['text']);
        $this->assertStringNotContainsString('[price]', $late['text']);
    }

    public function test_the_minimum_nightly_price_holds_whatever_the_discount(): void
    {
        $conversation = $this->thread($this->reservation(5, 8));
        $this->reservation(9, 12);
        PropertyPricing::for($this->property)->forceFill([
            'mode' => PropertyPricing::MODE_OFF,
            'currency' => 'EUR',
            'minimum_nightly_rate' => 11500,
        ])->save();

        $night = $this->offer($this->offers($conversation), 'extra_night', 'after');

        $this->assertSame(11500, $night['price']['amount']);
        $this->assertTrue($night['floor_held']);
        $this->assertSame(4, $night['discount_applied_percent']);

        // A floor above the rate: the engine lifts the night to it, and the
        // discount takes nothing off.
        PropertyPricing::for($this->property)->forceFill(['minimum_nightly_rate' => 15000])->save();
        $night = $this->offer($this->offers($conversation), 'extra_night', 'after');
        $this->assertSame(15000, $night['usual']['amount']);
        $this->assertSame(15000, $night['price']['amount']);
        $this->assertStringNotContainsString('% off', $night['text']);
    }

    public function test_the_discount_is_the_propertys_own_setting(): void
    {
        $conversation = $this->thread($this->reservation(5, 8));
        $this->reservation(9, 12);

        $this->patchJson($this->discountUrl(), ['gap_night_discount_percent' => 25])->assertOk()
            ->assertJsonPath('data.gap_night_discount_percent', 25);
        $this->assertSame(9000, $this->offer($this->offers($conversation), 'extra_night', 'after')['price']['amount']);

        $this->patchJson($this->discountUrl(), ['gap_night_discount_percent' => 0])->assertOk();
        $night = $this->offer($this->offers($conversation), 'extra_night', 'after');
        $this->assertSame(12000, $night['price']['amount']);
        $this->assertStringNotContainsString('% off', $night['text']);

        $this->patchJson($this->discountUrl(), ['gap_night_discount_percent' => 80])->assertUnprocessable();

        // Changing it takes properties.update.
        $this->actingAsUser($this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]), $this->organization);
        $this->patchJson($this->discountUrl(), ['gap_night_discount_percent' => 15])->assertForbidden();
        $this->getJson($this->url($conversation))->assertOk()->assertJsonPath('data.can_change_discount', false);
    }

    public function test_a_longer_stay_must_keep_the_listings_stay_rules(): void
    {
        $this->reservation(1, 3);
        $conversation = $this->thread($this->reservation(5, 8));
        // Arrivals on the 15th need seven nights: arriving two days early
        // would make five, so only the night next to the stay is offered.
        CalendarDay::query()->create([
            'organization_id' => $this->organization->getKey(),
            'listing_id' => $this->listing->getKey(),
            'calendar_date' => $this->day(3),
            'minimum_nights' => 7,
        ]);

        $night = $this->offer($this->offers($conversation), 'extra_night', 'before');

        $this->assertSame([$this->day(4)], $night['dates']);
    }

    public function test_the_offer_is_written_in_the_language_asked_for_when_there_are_sentences_for_it(): void
    {
        $conversation = $this->thread($this->reservation(5, 8));
        $this->reservation(9, 12);

        $french = $this->getJson($this->url($conversation).'?language=fr')->assertOk();
        $french->assertJsonPath('data.language', 'fr');
        $this->assertStringStartsWith('Bonjour Robin, bonne nouvelle', $this->offer($french->json('data.offers'), 'extra_night', 'after')['text']);

        $this->getJson($this->url($conversation).'?language=ja')->assertOk()->assertJsonPath('data.language', 'en');
    }

    public function test_nothing_is_offered_for_a_cancelled_past_or_history_stay(): void
    {
        $this->reservation(9, 12);

        $cancelled = $this->thread($this->reservation(5, 8, ['status' => 'cancelled']));
        $this->getJson($this->url($cancelled))->assertOk()
            ->assertJsonPath('data.offers', [])->assertJsonPath('data.none_because', 'not_confirmed');

        $inquiry = $this->thread($this->reservation(5, 8, ['status' => 'inquiry']));
        $this->getJson($this->url($inquiry))->assertOk()->assertJsonPath('data.offers', []);

        $past = $this->thread($this->reservation(-6, -2));
        $this->getJson($this->url($past))->assertOk()
            ->assertJsonPath('data.offers', [])->assertJsonPath('data.none_because', 'ended');

        $history = $this->thread($this->reservation(5, 8), now()->subDays(5));
        $history->forceFill(['created_at' => now()->subDays(6)])->save();
        $this->getJson($this->url($history))->assertOk()
            ->assertJsonPath('data.offers', [])->assertJsonPath('data.none_because', 'history');
    }

    public function test_it_never_sends_anything_and_is_for_whoever_reads_the_thread(): void
    {
        $conversation = $this->thread($this->reservation(5, 8));
        $this->reservation(9, 12);

        $this->getJson($this->url($conversation))->assertOk()->assertJsonPath('was_sent', false)
            ->assertJsonPath('data.can_change_discount', true);
        $this->assertSame(0, Message::query()->count());

        $other = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        $limited = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($other->getKey());
        $this->actingAsUser($limited, $this->organization);
        $this->getJson($this->url($conversation))->assertForbidden();

        $this->actingAsUser($this->createUser($this->organization, [RoleRegistry::ACCOUNTANT]), $this->organization);
        $this->getJson($this->url($conversation))->assertForbidden();
    }

    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    private function offers(Conversation $conversation): array
    {
        return $this->getJson($this->url($conversation))->assertOk()->json('data.offers');
    }

    /**
     * @param  list<array<string, mixed>>  $offers
     * @return array<string, mixed>|null
     */
    private function offer(array $offers, string $kind, ?string $side = null): ?array
    {
        foreach ($offers as $offer) {
            if ($offer['kind'] === $kind && ($side === null || ($offer['side'] ?? null) === $side)) {
                return $offer;
            }
        }

        return null;
    }

    private function url(Conversation $conversation): string
    {
        return '/api/v1/conversations/'.$conversation->getKey().'/upsells';
    }

    private function discountUrl(): string
    {
        return '/api/v1/properties/'.$this->property->getKey().'/gap-night-discount';
    }

    private function day(int $offset): string
    {
        return CarbonImmutable::now('Europe/Lisbon')->startOfDay()->addDays($offset)->toDateString();
    }

    private function thread(Reservation $reservation, ?\DateTimeInterface $lastMessageAt = null): Conversation
    {
        $conversation = Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'reservation_id' => $reservation->getKey(),
            'guest_id' => $reservation->guest_id,
            'participant_type' => 'guest',
            'channel' => 'channex',
            'status' => 'open',
            'subject' => 'Stay at Harbour House',
        ]);
        $conversation->forceFill(['last_message_at' => CarbonImmutable::instance($lastMessageAt ?? now()->subMinutes(10))])->save();

        return $conversation;
    }

    /**
     * A stay in days from today on the property's clock.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function reservation(int $from, int $to, array $attributes = []): Reservation
    {
        $guest = Guest::query()->create([
            'organization_id' => $this->organization->getKey(),
            'first_name' => 'Robin',
            'last_name' => 'Example',
            'display_name' => 'Robin Example',
        ]);

        return Reservation::query()->create($attributes + [
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'guest_id' => $guest->getKey(),
            'confirmation_code' => 'T-'.Str::upper(Str::random(8)),
            'status' => 'confirmed',
            'check_in_date' => $this->day($from),
            'check_out_date' => $this->day($to),
            'nights' => $to - $from,
            'adults' => 2,
            'currency' => 'EUR',
        ]);
    }
}
