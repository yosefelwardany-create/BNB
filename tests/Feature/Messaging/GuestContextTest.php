<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Guests\Models\Guest;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageTemplate;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The guest sidebar beside a thread: one read with the guest, the stay on
 * the property's clock, the money in the booking's currency, change requests
 * waiting, where the arrival details stand (never the code) and why the
 * thread needs attention.
 *
 * Every name, code and note here is made up.
 */
class GuestContextTest extends TestCase
{
    use RefreshDatabase;

    private const DOOR_CODE = '4821';

    private Organization $organization;

    private Property $property;

    private Listing $listing;

    protected function setUp(): void
    {
        parent::setUp();

        // 10:00 on Sunday 13 December in Auckland.
        $this->travelTo(CarbonImmutable::parse('2026-12-12 21:00:00', 'UTC'));

        $this->organization = $this->createOrganization();
        $this->actingAsUser($this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]), $this->organization);
        $this->property = Property::factory()->active()->inTimezone('Pacific/Auckland', 'NZD')->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Harbour House',
        ]);
        $this->property->forceFill(['door_code' => self::DOOR_CODE, 'check_in_time' => '15:00', 'check_out_time' => '10:00'])->save();
        $this->listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'name' => 'Harbour House Loft',
            'is_primary' => true,
        ]);
        DB::table('platform_settings')->updateOrInsert(
            ['key' => 'channels.act_on_messages_from'],
            ['value' => json_encode(['value' => now()->subDays(2)->toIso8601String()]), 'updated_at' => now(), 'created_at' => now()],
        );
    }

    public function test_the_sidebar_shows_the_guest_the_stay_the_money_and_where_things_stand(): void
    {
        $reservation = $this->reservation(0, 3, ['grand_total' => 84000, 'source_metadata' => ['payout_amount' => 71400]]);
        $conversation = $this->thread($reservation, ['needs_human_at' => now()->subMinutes(5), 'last_inbound_at' => now()->subMinutes(5)]);
        $this->changeRequest($reservation, ['requested_check_out' => $reservation->check_out_date->addDay()->toDateString()]);
        $this->changeRequest($reservation, ['received_at' => now()->subDays(1)]);
        $this->changeRequest($reservation, ['status' => ReservationAlterationRequest::ACCEPTED]);

        $response = $this->getJson($this->url($conversation))->assertOk();

        $response
            ->assertJsonPath('data.guest.name', 'Mira Testwell')
            ->assertJsonPath('data.guest.initials', 'MT')
            ->assertJsonPath('data.guest.notes', 'Prefers a late arrival; allergic to feathers.')
            ->assertJsonPath('data.stay.property.name', $this->property->displayName())
            ->assertJsonPath('data.stay.listing.name', $this->listing->displayTitle())
            ->assertJsonPath('data.stay.timezone', 'Pacific/Auckland')
            ->assertJsonPath('data.stay.check_in.date', '2026-12-13')
            ->assertJsonPath('data.stay.check_in.time', '15:00')
            ->assertJsonPath('data.stay.check_out.date', '2026-12-16')
            ->assertJsonPath('data.stay.check_out.time', '10:00')
            ->assertJsonPath('data.stay.nights', 3)
            ->assertJsonPath('data.stay.channel_label', 'Airbnb')
            ->assertJsonPath('data.stay.confirmation_code', 'HMTEST42')
            ->assertJsonPath('data.money.currency', 'NZD')
            ->assertJsonPath('data.money.total.amount', 84000)
            ->assertJsonPath('data.money.payout.amount', 71400)
            ->assertJsonPath('data.money.payout.currency', 'NZD')
            ->assertJsonPath('data.change_requests.pending', 2)
            ->assertJsonPath('data.change_requests.latest.requested.check_out', '2026-12-17')
            ->assertJsonPath('data.arrival.state', 'not_sent')
            ->assertJsonPath('data.arrival.arrives_in_days', 0)
            ->assertJsonPath('data.attention.0.key', 'needs_help')
            ->assertJsonPath('data.can.edit_notes', true);

        // Whether the code went, never what it is.
        $this->assertStringNotContainsString(self::DOOR_CODE, $response->getContent());
    }

    public function test_the_arrival_details_say_sent_and_when(): void
    {
        $reservation = $this->reservation(0, 2);
        $conversation = $this->thread($reservation);
        $template = $this->template('Arrival', 'Hi {{ guest.first_name }}, the code is {{ property.door_code }}.');
        $this->outbound($conversation, ['template_id' => $template->getKey(), 'sent_at' => now()->subHours(2)]);

        $this->getJson($this->url($conversation))->assertOk()
            ->assertJsonPath('data.arrival.state', 'sent')
            ->assertJsonPath('data.arrival.at', now()->subHours(2)->toIso8601String());
    }

    public function test_a_scheduled_arrival_message_says_when_it_goes(): void
    {
        $reservation = $this->reservation(1, 3);
        $conversation = $this->thread($reservation);
        ScheduledMessage::query()->create([
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $conversation->getKey(),
            'reservation_id' => $reservation->getKey(),
            'message_template_id' => $this->template('Arrival', 'Your way in: {{ property.check_in_instructions }}')->getKey(),
            'body' => 'Your way in: rendered later',
            'send_at' => now()->addHours(20),
        ]);

        $this->getJson($this->url($conversation))->assertOk()
            ->assertJsonPath('data.arrival.state', 'scheduled')
            ->assertJsonPath('data.arrival.at', now()->addHours(20)->toIso8601String())
            ->assertJsonPath('data.arrival.arrives_in_days', 1);
    }

    public function test_the_arrival_details_held_back_for_an_unpaid_balance_say_so(): void
    {
        $reservation = $this->reservation(0, 2, ['source' => 'direct', 'balance_due' => 12000]);
        $conversation = $this->thread($reservation);

        $this->getJson($this->url($conversation))->assertOk()
            ->assertJsonPath('data.arrival.state', 'withheld')
            ->assertJsonPath('data.arrival.withheld', 'balance_unpaid')
            ->assertJsonPath('data.money.balance_due.amount', 12000);
    }

    public function test_nothing_on_file_to_send_says_so(): void
    {
        $this->property->forceFill(['door_code' => null, 'check_in_instructions' => null])->save();
        $conversation = $this->thread($this->reservation(0, 2));

        $this->getJson($this->url($conversation))->assertOk()->assertJsonPath('data.arrival.state', 'no_code');
    }

    public function test_a_thread_without_a_booking_shows_the_guest_alone(): void
    {
        $conversation = $this->thread(null);

        $this->getJson($this->url($conversation))->assertOk()
            ->assertJsonPath('data.guest.name', 'Mira Testwell')
            ->assertJsonPath('data.stay', null)
            ->assertJsonPath('data.money', null)
            ->assertJsonPath('data.arrival.state', 'no_booking')
            ->assertJsonPath('data.attention', []);
    }

    public function test_the_sidebar_is_for_whoever_may_read_the_thread(): void
    {
        $conversation = $this->thread($this->reservation(0, 2));

        // No messages.view: an accountant does not read threads.
        $this->actingAsUser($this->createUser($this->organization, [RoleRegistry::ACCOUNTANT]), $this->organization);
        $this->getJson($this->url($conversation))->assertForbidden();

        // A member kept to another property does not reach this one.
        $other = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        $this->actingAsUser($this->restricted([RoleRegistry::RESERVATIONS_AGENT], $other), $this->organization);
        $this->getJson($this->url($conversation))->assertForbidden();

        // Kept to this property: yes.
        $this->actingAsUser($this->restricted([RoleRegistry::RESERVATIONS_AGENT], $this->property), $this->organization);
        $this->getJson($this->url($conversation))->assertOk()->assertJsonPath('data.can.edit_notes', true);

        // Staff read the notes but do not change them.
        $this->actingAsUser($this->createUser($this->organization, [RoleRegistry::STAFF]), $this->organization);
        $this->getJson($this->url($conversation))->assertOk()
            ->assertJsonPath('data.guest.notes', 'Prefers a late arrival; allergic to feathers.')
            ->assertJsonPath('data.can.edit_notes', false);

        // Another organization's thread is not found here.
        $stranger = $this->createOrganization();
        $this->actingAsUser($this->createUser($stranger, [RoleRegistry::ORGANIZATION_ADMIN]), $stranger);
        $this->assertContains($this->getJson($this->url($conversation))->status(), [403, 404]);
    }

    public function test_it_reads_a_fixed_number_of_queries_however_much_the_booking_holds(): void
    {
        $template = $this->template('Arrival', 'Code: {{ property.door_code }}');
        $quiet = $this->thread($this->reservation(0, 2));
        $this->outbound($quiet, ['template_id' => $template->getKey()]);
        $busy = $this->thread($this->reservation(5, 9));
        foreach (range(1, 6) as $i) {
            $this->changeRequest($busy->reservation, ['received_at' => now()->subHours($i)]);
        }
        foreach (range(1, 4) as $i) {
            $this->outbound($busy, ['template_id' => $template->getKey(), 'sent_at' => now()->subHours($i)]);
        }

        // Who is asking is read once and remembered; measured after that.
        $this->queries($this->url($quiet));

        $this->assertSame($this->queries($this->url($quiet)), $this->queries($this->url($busy)));
    }

    // ------------------------------------------------------------------

    private function url(Conversation $conversation): string
    {
        return '/api/v1/conversations/'.$conversation->getKey().'/context';
    }

    private function queries(string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function thread(?Reservation $reservation, array $attributes = []): Conversation
    {
        $guest = $reservation?->guest ?? $this->guest();
        $conversation = Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'reservation_id' => $reservation?->getKey(),
            'guest_id' => $guest->getKey(),
            'participant_type' => 'guest',
            'channel' => 'channex',
            'status' => 'open',
            'subject' => 'Stay at Harbour House',
        ]);
        $attributes['last_message_at'] ??= now()->subHour();
        $conversation->forceFill($attributes)->save();

        return $conversation;
    }

    private function guest(): Guest
    {
        return Guest::query()->create([
            'organization_id' => $this->organization->getKey(),
            'first_name' => 'Mira',
            'last_name' => 'Testwell',
            'display_name' => 'Mira Testwell',
            'language' => 'en',
            'notes' => 'Prefers a late arrival; allergic to feathers.',
        ]);
    }

    /**
     * A stay in days from today on the property's clock.
     *
     * @param  array<string, mixed>  $extra
     */
    private function reservation(int $from, int $to, array $extra = []): Reservation
    {
        $today = CarbonImmutable::now('Pacific/Auckland')->startOfDay();
        $reservation = Reservation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'guest_id' => $this->guest()->getKey(),
            'confirmation_code' => 'T-'.Str::upper(Str::random(8)),
            'external_confirmation_code' => 'HMTEST42',
            'source' => $extra['source'] ?? 'airbnb',
            'status' => 'confirmed',
            'check_in_date' => $today->addDays($from)->toDateString(),
            'check_out_date' => $today->addDays($to)->toDateString(),
            'nights' => $to - $from,
            'adults' => 2,
            'currency' => 'NZD',
            'source_metadata' => $extra['source_metadata'] ?? null,
        ]);
        unset($extra['source'], $extra['source_metadata']);

        if ($extra !== []) {
            $reservation->forceFill($extra)->save();
        }

        return $reservation->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function changeRequest(Reservation $reservation, array $attributes = []): ReservationAlterationRequest
    {
        return ReservationAlterationRequest::query()->create($attributes + [
            'organization_id' => $this->organization->getKey(),
            'reservation_id' => $reservation->getKey(),
            'status' => ReservationAlterationRequest::PENDING,
            'received_at' => now()->subHour(),
            'is_history' => false,
            'current_check_in' => $reservation->check_in_date->toDateString(),
            'current_check_out' => $reservation->check_out_date->toDateString(),
            'requested_check_in' => $reservation->check_in_date->toDateString(),
            'requested_check_out' => $reservation->check_out_date->toDateString(),
            'currency' => 'NZD',
        ]);
    }

    private function template(string $name, string $body): MessageTemplate
    {
        return MessageTemplate::query()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => $name,
            'body' => $body,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function outbound(Conversation $conversation, array $attributes): Message
    {
        return Message::query()->create($attributes + [
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $conversation->getKey(),
            'direction' => Message::OUTBOUND,
            'author_type' => 'system',
            'body' => 'Sent from a template.',
            'channel' => 'channex',
            'transport' => 'channel',
            'status' => 'sent',
            'sent_at' => now()->subHours(3),
        ]);
    }

    /**
     * @param  list<string>  $roles
     */
    private function restricted(array $roles, Property $property): User
    {
        $user = $this->createUser($this->organization, $roles);
        $membership = $user->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($property->getKey());

        return $user;
    }
}
