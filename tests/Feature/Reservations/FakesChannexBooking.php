<?php

declare(strict_types=1);

namespace Tests\Feature\Reservations;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Channels\Services\ReservationImporter;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\Permission;
use App\Domain\Users\Models\Role;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * One Airbnb booking brought in through a faked Channex: its revisions, its
 * conversation and the live feed its change requests wait in.
 *
 * Every id, name and amount is made up. Channex is faked and refuses anything
 * not listed here, so nothing reaches a real guest.
 */
trait FakesChannexBooking
{
    protected const PROPERTY = 'f00dcafe-0000-4000-8000-000000000001';

    protected const ROOM_TYPE = 'f00dcafe-0000-4000-8000-0000000000a1';

    protected const BOOKING = 'f00dcafe-0000-4000-8000-0000000000b1';

    protected const THREAD = 'f00dcafe-0000-4000-8000-0000000000c1';

    protected const CODE = 'HMFAKE7Q2X';

    protected const WEBHOOK_SECRET = 'a-made-up-secret-for-adjustment-tests-0123';

    protected Organization $organization;

    protected ChannelAccount $account;

    protected Property $property;

    protected Listing $listing;

    /** @var list<array<string, mixed>> what Channex's booking feed holds now */
    protected array $feed = [];

    /** @var list<array<string, mixed>> every revision of the booking, for the revisions list */
    protected array $history = [];

    /** @var list<array<string, mixed>> live-feed alteration_request events */
    protected array $alterationEvents = [];

    /** Set to make the revisions list fail with this status. */
    protected ?int $revisionsFailWith = null;

    /** How Channex answers a resolve: a status and a body. */
    protected array $resolveAnswer = [200, ['meta' => ['message' => 'Success']]];

    /** How Channex answers a message posted to the thread. */
    protected array $messageAnswer = [200, ['data' => ['type' => 'message', 'id' => 'fake-message-1', 'attributes' => ['message' => 'ok', 'sender' => 'property', 'attachments' => []]]]];

    protected function setUpChannexBooking(): void
    {
        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'currency' => 'EUR']);
        $this->listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'currency' => 'EUR',
        ]);

        $this->account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'channex',
            'name' => 'Channex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'test-key'],
            'import_reservations' => true,
            'sync_messages' => true,
            'webhook_secret' => self::WEBHOOK_SECRET,
        ]);

        ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $this->account->getKey(),
            'listing_id' => $this->listing->getKey(),
            'property_id' => $this->property->getKey(),
            'external_listing_id' => self::ROOM_TYPE,
            'is_active' => true,
            'metadata' => ['channex' => ['property_id' => self::PROPERTY]],
        ]);

        $this->fakeChannex();
    }

    /**
     * The booking as Channex sends one revision of it: four nights at 150.00,
     * 600.00 in all, of which Airbnb keeps 90.00.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function revision(string $id, array $attributes = []): array
    {
        $in = CarbonImmutable::parse($attributes['arrival_date'] ?? now()->addDays(20)->toDateString());
        $out = CarbonImmutable::parse($attributes['departure_date'] ?? $in->addDays(4)->toDateString());
        $rate = $attributes['nightly'] ?? '150.00';
        unset($attributes['nightly']);

        $days = [];
        for ($day = $in; $day->lessThan($out); $day = $day->addDay()) {
            $days[$day->toDateString()] = $rate;
        }

        return [
            'type' => 'booking_revision',
            'id' => $id,
            'attributes' => $attributes + [
                'id' => $id,
                'booking_id' => self::BOOKING,
                'property_id' => self::PROPERTY,
                'ota_reservation_code' => self::CODE,
                'ota_name' => 'Airbnb',
                'status' => 'new',
                'arrival_date' => $in->toDateString(),
                'departure_date' => $out->toDateString(),
                'amount' => number_format((float) $rate * count($days), 2, '.', ''),
                'ota_commission' => '90.00',
                'currency' => 'EUR',
                'occupancy' => ['adults' => 2, 'children' => 0, 'infants' => 0],
                'customer' => ['name' => 'Rowan', 'surname' => 'Testperson'],
                'rooms' => [['room_type_id' => self::ROOM_TYPE, 'days' => $days]],
                'inserted_at' => now()->utc()->format('Y-m-d\TH:i:s.u'),
            ],
        ];
    }

    /**
     * Channex delivers one revision, and the import reads it.
     *
     * @param  array<string, mixed>  $revision
     */
    protected function deliver(array $revision): Reservation
    {
        $this->feed = [$revision];
        $this->history[] = $revision;

        $this->app->make(ReservationImporter::class)->importFor($this->account->fresh(), now()->subDay()->toImmutable());
        $this->feed = [];

        return Reservation::query()->where('channel_account_id', $this->account->getKey())->sole();
    }

    protected function conversationFor(Reservation $reservation): Conversation
    {
        return Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $reservation->property_id,
            'listing_id' => $reservation->listing_id,
            'reservation_id' => $reservation->getKey(),
            'guest_id' => $reservation->guest_id,
            'participant_type' => 'guest',
            'channel' => 'channex',
            'channel_account_id' => $this->account->getKey(),
            'external_thread_id' => self::THREAD,
            'subject' => 'Rowan',
            'status' => 'open',
        ]);
    }

    /**
     * A guest's change request as Channex's live feed holds it.
     *
     * @param  array<string, mixed>  $booking  the booking as the guest wants it
     * @return array<string, mixed>
     */
    protected function alterationEvent(string $id, array $booking, ?\DateTimeInterface $at = null, array $payload = []): array
    {
        return [
            'type' => 'live_feed_event',
            'id' => $id,
            'attributes' => [
                'event' => 'alteration_request',
                'inserted_at' => CarbonImmutable::instance($at ?? now()->subMinutes(5))->utc()->format('Y-m-d\TH:i:s.u'),
                'property_id' => self::PROPERTY,
                'payload' => $payload + [
                    'id' => 'alt-'.$id,
                    'resolved' => false,
                    'bms' => $this->revision('rev-alt-'.$id, $booking)['attributes'],
                ],
            ],
        ];
    }

    /**
     * @param  list<string>  $permissions
     */
    protected function userWith(array $permissions): User
    {
        $role = Role::query()->create([
            'organization_id' => $this->organization->getKey(),
            'slug' => 'test-role-'.Str::lower(Str::random(8)),
            'name' => 'Test role',
        ]);

        $role->permissions()->sync(Permission::query()->whereIn('name', $permissions)->pluck('id'));

        $user = $this->createUser($this->organization, [$role->slug], ['first_name' => 'Avery', 'last_name' => 'Staffperson']);
        $this->app->make(AccessControl::class)->flushMemo();

        return $user->fresh();
    }

    protected function fakeChannex(): void
    {
        $page = static fn (array $rows): array => ['data' => $rows, 'meta' => ['total' => count($rows), 'limit' => 100, 'page' => 1]];

        Http::preventStrayRequests();
        Http::fake([
            '*/booking_revisions/feed*' => fn () => Http::response($page($this->feed)),
            '*/booking_revisions/*/ack' => Http::response(['meta' => ['message' => 'Success']]),
            '*/api/v1/booking_revisions?*' => fn (Request $request) => match (true) {
                ! str_contains(urldecode($request->url()), 'filter[booking_id]=') => Http::response($page([])),
                $this->revisionsFailWith !== null => Http::response(['errors' => ['code' => 'unavailable', 'title' => 'Unavailable']], $this->revisionsFailWith),
                default => Http::response($page(str_contains(urldecode($request->url()), 'filter[booking_id]='.self::BOOKING) ? $this->history : [])),
            },
            '*/live_feed/*/resolve' => fn () => Http::response($this->resolveAnswer[1], $this->resolveAnswer[0]),
            '*/live_feed/*' => function (Request $request) {
                $id = basename((string) parse_url($request->url(), PHP_URL_PATH));

                foreach ($this->alterationEvents as $event) {
                    if ($event['id'] === $id) {
                        return Http::response(['data' => $event]);
                    }
                }

                return Http::response(['errors' => ['code' => 'not_found', 'title' => 'Not found']], 404);
            },
            '*/live_feed?*' => fn (Request $request) => Http::response($page(
                str_contains(urldecode($request->url()), 'filter[event]=alteration_request') ? $this->alterationEvents : [],
            )),
            '*/message_threads/'.self::THREAD.'/messages*' => fn (Request $request) => $request->method() === 'POST'
                ? Http::response($this->messageAnswer[1], $this->messageAnswer[0])
                : Http::response($page([])),
            '*/message_threads/'.self::THREAD => Http::response(['data' => [
                'type' => 'message_thread',
                'id' => self::THREAD,
                'attributes' => ['title' => 'Rowan', 'provider' => 'AirBNB'],
                'relationships' => ['booking' => ['data' => ['type' => 'booking', 'id' => self::BOOKING]]],
            ]]),
            '*/message_threads*' => Http::response($page([])),
            '*/properties*' => Http::response($page([])),
            '*/room_types*' => Http::response($page([])),
            '*/rate_plans*' => Http::response($page([])),
            '*/webhooks*' => Http::response($page([])),
        ]);
    }
}
