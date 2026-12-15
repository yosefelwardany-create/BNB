<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Jobs\ProcessChannelWebhookEvent;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Channels\Models\ChannelWebhookEvent;
use App\Domain\Channels\Services\ChannelMessageImporter;
use App\Domain\Channels\Services\ReservationImporter;
use App\Domain\Integrations\DataObjects\ChannelMessagePayload;
use App\Domain\Integrations\DataObjects\ChannelReservationPayload;
use App\Domain\Integrations\Providers\Channels\ChannexChannelAdapter;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Bookings confirmed on Airbnb that still showed as "Inquiry" here.
 *
 * The booking was matched to its inquiry on room, dates and first name only,
 * so a guest who booked other dates than they asked about got a second
 * reservation and the inquiry kept the chat; and a reservation already here
 * only ever learned a cancellation from the channel. Every name, thread and
 * id is made up; Channex is faked.
 */
class BookingStatusSyncTest extends TestCase
{
    use RefreshDatabase;

    private const ROOM = 'c0ffee00-0000-4000-8000-0000000000a1';

    private const THREAD = 'c0ffee00-0000-4000-8000-0000000000f1';

    private const EVENT = 'c0ffee00-0000-4000-8000-0000000000e1';

    private const BOOKING = 'c0ffee00-0000-4000-8000-0000000000b9';

    private Organization $organization;

    private ChannelAccount $account;

    private Listing $listing;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'CAD']);
        app(TenantContext::class)->set($this->organization);
        $property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'currency' => 'CAD']);
        $this->listing = Listing::factory()->published()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $property->getKey(), 'currency' => 'CAD']);

        $this->account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'channex',
            'name' => 'Channex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'test-key'],
            'import_reservations' => true,
            'sync_messages' => true,
        ]);

        ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $this->account->getKey(),
            'listing_id' => $this->listing->getKey(),
            'property_id' => $property->getKey(),
            'external_listing_id' => self::ROOM,
            'is_active' => true,
        ]);

        Http::preventStrayRequests();
    }

    public function test_a_booking_in_the_inquirys_thread_takes_it_over_even_on_other_dates_and_a_fuller_name(): void
    {
        $inquiry = $this->inquiry();

        // Asked for three nights as "Rowan"; booked four as "Rowan-Lee".
        $outcome = $this->importer()->importOne($this->account, $this->booking('HMBOOKED1', nights: 4, name: 'Rowan-Lee', thread: self::THREAD));

        $this->assertSame($inquiry->getKey(), $outcome['reservation']->getKey());
        $this->assertSame(1, Reservation::query()->count());
        $booked = $inquiry->fresh();
        $this->assertSame(ReservationStatus::Confirmed, $booked->status);
        $this->assertSame('HMBOOKED1', $booked->external_reservation_id);
        $this->assertSame(4, $booked->stayNights()->count());
        $this->assertSame($booked->getKey(), Conversation::query()->where('external_thread_id', self::THREAD)->value('reservation_id'));
        $this->assertSame('confirmed', $booked->statusChanges()->value('to_status'));
    }

    public function test_a_request_to_book_already_here_is_confirmed_when_the_channel_confirms_it(): void
    {
        $this->importer()->importOne($this->account, $this->booking('REQ-1', status: 'request'));
        $request = Reservation::query()->where('external_reservation_id', 'REQ-1')->sole();
        $this->assertSame(ReservationStatus::Tentative, $request->status);

        // Accepted on the channel: the same booking, now confirmed, dates unchanged.
        $this->importer()->importOne($this->account, $this->booking('REQ-1'));

        $request->refresh();
        $this->assertSame(ReservationStatus::Confirmed, $request->status);
        $this->assertSame('tentative', $request->statusChanges()->value('from_status'));
    }

    public function test_a_checked_in_stay_is_never_moved_back_by_a_confirmed_redelivery(): void
    {
        $this->importer()->importOne($this->account, $this->booking('HMSTAY'));
        $stay = Reservation::query()->where('external_reservation_id', 'HMSTAY')->sole();
        $stay->forceFill(['status' => ReservationStatus::CheckedIn->value])->save();

        $this->importer()->importOne($this->account, $this->booking('HMSTAY'));

        $this->assertSame(ReservationStatus::CheckedIn, $stay->fresh()->status);
    }

    public function test_the_deploy_repair_closes_an_inquiry_left_open_next_to_its_booking(): void
    {
        // As the old import left it: the booking a row of its own with no
        // chat, the inquiry still open with the whole conversation on it.
        $inquiry = $this->inquiry();
        $booking = $this->importer()->importOne($this->account, $this->booking('HMOLD', name: 'Rowan-Lee'))['reservation'];
        $this->assertNotSame($inquiry->getKey(), $booking->getKey());
        $inquiry->forceFill(['status' => ReservationStatus::Inquiry->value, 'cancelled_at' => null])->save();
        Conversation::query()->update(['reservation_id' => $inquiry->getKey()]);

        $this->artisan('reservations:sync-statuses', ['--local' => true])->assertSuccessful();

        $inquiry->refresh();
        $this->assertSame(ReservationStatus::Cancelled, $inquiry->status);
        $this->assertSame($booking->getKey(), $inquiry->metadata['superseded_by']['reservation_id']);
        $this->assertSame($booking->getKey(), Conversation::query()->where('external_thread_id', self::THREAD)->value('reservation_id'));
        $this->assertSame(ReservationStatus::Confirmed, $booking->fresh()->status);

        // Idempotent: a second run changes nothing.
        $this->artisan('reservations:sync-statuses', ['--local' => true])->assertSuccessful();
        $this->assertSame(1, $inquiry->statusChanges()->count());
    }

    public function test_another_guests_open_inquiry_for_the_same_dates_is_left_alone(): void
    {
        $inquiry = $this->inquiry(name: 'Sasha', thread: 'thread-sasha', event: 'event-sasha');
        $this->importer()->importOne($this->account, $this->booking('HMROWAN', name: 'Rowan'));

        $this->artisan('reservations:sync-statuses', ['--local' => true])->assertSuccessful();

        $this->assertSame(ReservationStatus::Inquiry, $inquiry->fresh()->status);
    }

    public function test_a_message_naming_the_booking_moves_the_thread_off_its_inquiry(): void
    {
        $inquiry = $this->inquiry();
        // Booked on other dates, under a code the inquiry never knew.
        $booking = $this->importer()->importOne($this->account, $this->booking('HMMSG', nights: 5, name: 'R.'))['reservation'];
        $this->assertNotSame($inquiry->getKey(), $booking->getKey());

        app(ChannelMessageImporter::class)->record($this->account, new ChannelMessagePayload(
            body: 'Booked! See you soon.',
            externalThreadId: self::THREAD,
            externalMessageId: 'm-2',
            externalReservationId: 'HMMSG',
            senderName: 'Rowan',
            sentAt: new DateTimeImmutable,
        ), dispatchEvent: false, allowAutomaticReply: false);

        $this->assertSame($booking->getKey(), Conversation::query()->where('external_thread_id', self::THREAD)->value('reservation_id'));
        $this->assertSame(ReservationStatus::Cancelled, $inquiry->fresh()->status);
    }

    public function test_every_webhook_event_rechecks_open_inquiries(): void
    {
        $inquiry = $this->inquiry();
        $booking = $this->importer()->importOne($this->account, $this->booking('HMHOOK', name: 'Rowan-Lee'))['reservation'];
        $inquiry->forceFill(['status' => ReservationStatus::Inquiry->value, 'cancelled_at' => null])->save();
        Conversation::query()->update(['reservation_id' => $inquiry->getKey()]);

        $event = ChannelWebhookEvent::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $this->account->getKey(),
            'type' => 'review',
            'provider_event_id' => 'evt-1',
            'status' => ChannelWebhookEvent::PENDING,
            'received_at' => now(),
            'payload' => ['event' => 'review', 'payload' => []],
        ]);

        Bus::fake();
        (new ProcessChannelWebhookEvent((string) $event->getKey()))->handle(...$this->webhookDependencies());

        $this->assertSame(ReservationStatus::Cancelled, $inquiry->fresh()->status);
        $this->assertSame($booking->getKey(), Conversation::query()->value('reservation_id'));
    }

    public function test_the_hourly_resync_asks_channex_about_an_open_inquiry_and_brings_its_booking_in(): void
    {
        $inquiry = $this->inquiry();
        $from = CarbonImmutable::today()->addDays(20);

        Http::fake([
            '*/message_threads/'.self::THREAD => Http::response(['data' => [
                'id' => self::THREAD, 'type' => 'message_thread',
                'attributes' => ['title' => 'Rowan'],
                'relationships' => ['booking' => ['data' => ['id' => self::BOOKING, 'type' => 'booking']]],
            ]]),
            '*/booking_revisions?*' => Http::response(['meta' => ['total' => 1, 'page' => 1, 'limit' => 100], 'data' => [[
                'type' => 'booking_revision',
                'id' => 'rev-1',
                'attributes' => [
                    'id' => 'rev-1',
                    'booking_id' => self::BOOKING,
                    'ota_reservation_code' => 'HMSYNC1',
                    'ota_name' => 'AirBNB',
                    'status' => 'new',
                    'message_thread_id' => self::THREAD,
                    'arrival_date' => $from->toDateString(),
                    'departure_date' => $from->addDays(6)->toDateString(),
                    'amount' => '900.00',
                    'currency' => 'CAD',
                    'occupancy' => ['adults' => 2],
                    'customer' => ['name' => 'Rowan-Lee', 'surname' => 'Example'],
                    'rooms' => [['room_type_id' => self::ROOM, 'checkin_date' => $from->toDateString(), 'checkout_date' => $from->addDays(6)->toDateString()]],
                ],
            ]]]),
        ]);

        $this->artisan('reservations:sync-statuses')->assertSuccessful();

        $booked = $inquiry->fresh();
        $this->assertSame(ReservationStatus::Confirmed, $booked->status);
        $this->assertSame('HMSYNC1', $booked->external_reservation_id);
        $this->assertSame(1, Reservation::query()->count());
    }

    public function test_the_resync_is_scheduled_and_runs_on_deploy(): void
    {
        $scheduled = collect(app(Schedule::class)->events())
            ->contains(fn ($event): bool => str_contains((string) $event->command, 'reservations:sync-statuses'));

        $this->assertTrue($scheduled);
        $this->assertStringContainsString('reservations:sync-statuses', (string) file_get_contents(base_path('docker/entrypoint.sh')));
    }

    private function importer(): ReservationImporter
    {
        return app(ReservationImporter::class);
    }

    /**
     * An open Airbnb inquiry with its chat, as the live feed brings one in.
     */
    private function inquiry(string $name = 'Rowan', string $thread = self::THREAD, string $event = self::EVENT): Reservation
    {
        $from = CarbonImmutable::today()->addDays(20);
        $outcome = $this->importer()->importOne($this->account, new ChannelReservationPayload(
            externalReservationId: ChannexChannelAdapter::INQUIRY.$event,
            externalListingId: self::ROOM,
            status: 'inquiry',
            checkIn: $from->toDateTimeImmutable(),
            checkOut: $from->addDays(3)->toDateTimeImmutable(),
            currency: 'CAD',
            totalAmount: 0,
            guestFirstName: $name,
            raw: ['type' => 'inquiry', 'ota_name' => 'AirBNB', 'message_thread_id' => $thread],
        ));
        $inquiry = $outcome['reservation'];

        Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $inquiry->property_id,
            'listing_id' => $inquiry->listing_id,
            'reservation_id' => $inquiry->getKey(),
            'guest_id' => $inquiry->guest_id,
            'participant_type' => 'guest',
            'channel' => 'channex',
            'channel_account_id' => $this->account->getKey(),
            'external_thread_id' => $thread,
            'subject' => $name,
        ]);

        return $inquiry->fresh();
    }

    private function booking(string $code, int $nights = 3, string $name = 'Rowan', string $status = 'confirmed', ?string $thread = null): ChannelReservationPayload
    {
        $from = CarbonImmutable::today()->addDays(20);

        return new ChannelReservationPayload(
            externalReservationId: $code,
            externalListingId: self::ROOM,
            status: $status,
            checkIn: $from->toDateTimeImmutable(),
            checkOut: $from->addDays($nights)->toDateTimeImmutable(),
            currency: 'CAD',
            totalAmount: 60000,
            adults: 2,
            guestFirstName: $name,
            confirmationCode: $code,
            raw: array_filter(['type' => 'booking_revision', 'ota_name' => 'AirBNB', 'message_thread_id' => $thread]),
        );
    }

    /**
     * @return list<mixed>
     */
    private function webhookDependencies(): array
    {
        $method = new \ReflectionMethod(ProcessChannelWebhookEvent::class, 'handle');

        return array_map(fn (\ReflectionParameter $p) => app((string) $p->getType()), $method->getParameters());
    }
}
