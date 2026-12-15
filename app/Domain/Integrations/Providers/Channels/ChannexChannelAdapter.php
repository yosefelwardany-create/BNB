<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Providers\Channels;

use App\Domain\Availability\Services\StayRestrictionChecker;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Channels\Services\ChannexCalendarSeeder;
use App\Domain\Channels\Services\ChannexWebhooks;
use App\Domain\Integrations\Contracts\AcknowledgesReservations;
use App\Domain\Integrations\Contracts\CarriesMessageFiles;
use App\Domain\Integrations\Contracts\ImportsConversations;
use App\Domain\Integrations\Contracts\KeepsStayRulesOnRates;
use App\Domain\Integrations\Contracts\PostsGuestReviews;
use App\Domain\Integrations\Contracts\PushesAriInBatches;
use App\Domain\Integrations\Contracts\PushesOnlyChanges;
use App\Domain\Integrations\DataObjects\ChannelAvailabilityUpdate;
use App\Domain\Integrations\DataObjects\ChannelGuestReview;
use App\Domain\Integrations\DataObjects\ChannelListingPayload;
use App\Domain\Integrations\DataObjects\ChannelMessagePayload;
use App\Domain\Integrations\DataObjects\ChannelRateUpdate;
use App\Domain\Integrations\DataObjects\ChannelReservationPayload;
use App\Domain\Integrations\DataObjects\ChannelReviewPayload;
use App\Domain\Integrations\DataObjects\ChannelSyncResult;
use App\Domain\Integrations\DataObjects\WebhookEnvelope;
use App\Domain\Integrations\Exceptions\ChannexRequestException;
use App\Domain\Integrations\Support\ChannexClient;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\AttachmentLines;
use App\Domain\Messaging\Support\AttachmentTypes;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Channex — a channel manager, reached over its own API.
 *
 * Live, like Hostex and unlike the simulated OTAs: Channex already holds the
 * partner agreements that Booking.com and the rest require, so a request from
 * here changes a real rate on a real OTA.
 *
 * ## How a mapping addresses Channex
 *
 * Channex models a property as a property, with room types beneath it and rate
 * plans beneath those. Availability belongs to a **room type**; price and
 * restrictions belong to a **rate plan**. One of our listings is therefore a
 * pair, and both halves are stored on the mapping:
 *
 * - `external_listing_id` — the room type UUID, the inventory this listing is
 * - `metadata.channex.property_id` — the property the room type sits in
 * - `metadata.channex.rate_plan_id` — the plan its price is published under
 *
 * Channex returns the first two parents as `relationships`, not attributes;
 * {@see ChannexClient::records()} lifts them out. The plan's currency is kept
 * beside it as `metadata.channex.currency`, because rates are sent in minor
 * units and Channex reads them in the plan's currency, not ours.
 *
 * A mapping missing any of the three is refused with a message naming which,
 * rather than sent and rejected: Channex answers 422 for an unknown UUID and
 * the operator would have to read a sync log to find out why.
 *
 * ## Two calls, never a loop
 *
 * Channex asks for availability and rates in separate messages and processes
 * them FIFO, pushing availability to the front of the queue. Both endpoints
 * take a `values` array where each entry may span a date range, so a season of
 * changes is one request. Their certification rejects "per-date or per-rate API
 * calls where the test specifies 1 API call", and their rate limit — 10
 * availability and 10 restriction requests per minute, per property — makes a
 * loop unworkable anyway.
 *
 * So this adapter collapses a date-keyed payload into runs of equal value and
 * sends one request. A 500-day calendar with four seasons becomes four entries,
 * not five hundred.
 *
 * And one request per *property*, not per room type: it implements
 * {@see PushesAriInBatches}, so the synchroniser hands it every changed room
 * type in a Channex property together and they travel as one message. A
 * rejection inside a 200 names the room type or rate plan it refused, and
 * only that mapping fails.
 *
 * ## Guest messages
 *
 * Channex relays Booking.com, Airbnb and Expedia conversations as message
 * threads, once its Messages app is installed on the property. Threads are
 * read into the inbox ({@see importConversations()}) and a reply goes back
 * into the same thread ({@see sendMessage()}), so the guest reads it where they
 * wrote.
 *
 * A message's photos and files come as links under Channex's API, which only
 * the connection's key opens. They are read through here
 * ({@see fetchAttachment()}) and served by the inbox, never linked to. A
 * reply's files go the way Channex documents: each uploaded to
 * `POST /attachments` (base64), then sent as its own message carrying the
 * `attachment_id`, because a message with words in it ignores an attachment.
 *
 * ## Reviews
 *
 * The same app — Channex calls it Messages & Reviews — relays reviews from
 * Airbnb, Booking.com and Expedia. They are read per Channex property
 * ({@see importReviews()}), so a property without the app is named rather
 * than taking every other property's reviews down with it, and a reply goes
 * to `POST /reviews/:id/reply` ({@see replyToReview()}). Airbnb keeps a
 * guest's review hidden until the host has reviewed the guest; Channex marks
 * those `is_hidden`, and nothing here replies to one.
 *
 * ## What it does not claim
 *
 * Publishing a listing and modifying or cancelling a booking are absent.
 * Channex has endpoints in some of those areas, but nothing here has been
 * written or tested against them, and an adapter that claims a capability it
 * has not implemented puts a button on a screen that cannot work.
 *
 * The host's review of an Airbnb guest goes to
 * `POST /reviews/:id/guest_review` ({@see postGuestReview()}), against the
 * review object Channex holds for the stay, and only after a person confirmed
 * it in the guest's chat.
 */
class ChannexChannelAdapter extends AbstractChannelAdapter implements AcknowledgesReservations, CarriesMessageFiles, ImportsConversations, KeepsStayRulesOnRates, PostsGuestReviews, PushesAriInBatches, PushesOnlyChanges
{
    /**
     * Channex's two servers, and the only places a connection may send its
     * key: live properties are on production, certification is on staging,
     * and a key from one is refused by the other.
     */
    public const SERVERS = [
        'production' => 'https://app.channex.io/api/v1',
        'staging' => 'https://staging.channex.io/api/v1',
    ];

    /** Where a mapping's Channex identifiers live. */
    private const META = 'channex';

    /** Marks a revision read from the revisions list rather than the feed. */
    private const FROM_LIST = 'habitat_read_from_list';

    /** What Channex's 403 on a message thread means, in an operator's words. */
    private const NO_MESSAGES_APP = 'Channex\'s Messages app is not installed on this property. Install it in Channex, under Applications, to bring guest messages in and send replies.';

    /** What Channex's 403 on the reviews endpoints means. */
    public const NO_REVIEWS_APP = 'Channex\'s Messages & Reviews app is not installed on this property. Install it in Channex, under Applications, to bring reviews in and post replies.';

    /**
     * How far behind the last pull reviews are read again. Airbnb holds a
     * review hidden for up to fourteen days and a reply can be written on the
     * channel at any time, so a review already here is re-read for a month
     * to catch both.
     */
    private const REVIEW_LOOKBACK_DAYS = 30;

    /**
     * What went wrong reading conversations, for the pull's report. Reset at
     * the start of each read.
     *
     * @var list<string>
     */
    public array $readIssues = [];

    /** Threads in the last read that no room type linked here could take. */
    public int $unmappedConversationCount = 0;

    /**
     * Why the last read found no conversations at all, when the reason is a
     * setting in Channex rather than a fault — reported as a skipped stage,
     * so a property without the Messages app does not fail every pull.
     */
    public ?string $conversationsUnavailable = null;

    /**
     * Why the last review read found nothing, when every property said the
     * Messages & Reviews app is missing: a skipped stage, not a failure.
     */
    public ?string $reviewsUnavailable = null;

    /**
     * Properties the last review read could not open, as operator sentences.
     *
     * @var list<string>
     */
    public array $reviewIssues = [];

    /**
     * What an Airbnb inquiry's reservation id starts with, before the
     * Channex live-feed event it came from.
     */
    public const INQUIRY = 'inquiry:';

    /** How many inquiries Channex is asked for at a time, and how many pages at most. */
    private const INQUIRY_PAGE_SIZE = 50;

    private const INQUIRY_PAGES = 10;

    /** New threads left out of the last read for being quiet two months or more. */
    public int $quietThreadCount = 0;

    /**
     * Airbnb inquiries the last read of conversations found described only
     * in a thread's system line, because the live feed did not give them.
     * The puller keeps them as inquiries before recording the messages.
     *
     * @var list<ChannelReservationPayload>
     */
    public array $threadInquiries = [];

    public function key(): string
    {
        return 'channex';
    }

    public function displayName(): string
    {
        return 'Channex';
    }

    /**
     * Live whenever an API key is stored.
     *
     * Not a setting somewhere: the only thing that makes this adapter able to
     * do anything is a key, so that is what decides.
     */
    public function isLive(): bool
    {
        return true;
    }

    public function simulationReason(): ?string
    {
        return null;
    }

    /**
     * @return list<string>
     */
    public function capabilities(): array
    {
        return [
            self::CAPABILITY_IMPORT_LISTINGS,
            self::CAPABILITY_AVAILABILITY,
            self::CAPABILITY_PRICING,
            self::CAPABILITY_RESTRICTIONS,
            // Channex carries a first-class stop_sell on the restrictions
            // endpoint, separately from the availability count, so a night
            // closed by hand travels as the decision it was.
            self::CAPABILITY_STOP_SELL,
            self::CAPABILITY_IMPORT_RESERVATIONS,
            // Through the Messages app's threads; a property without the app
            // is told so rather than shown an empty inbox.
            self::CAPABILITY_MESSAGING,
            // A reply's photos and PDFs, uploaded to Channex and sent into
            // the same thread ({@see sendMessage()}).
            self::CAPABILITY_MESSAGE_ATTACHMENTS,
            // Through the same app (Messages & Reviews): reviews are read
            // hourly and a reply is posted to the review on the OTA.
            self::CAPABILITY_REVIEWS,
            self::CAPABILITY_REVIEW_REPLIES,
            // The host's review of an Airbnb guest, through the same app, on
            // the review object Channex holds for the stay
            // ({@see postGuestReview()}). Only after a person confirms it.
            self::CAPABILITY_GUEST_REVIEWS,
            // A guest's Airbnb change request (`alteration_request` in the
            // live feed), accepted or declined through `live_feed/{id}/resolve`
            // — only ever after a person confirms it ({@see resolveAlteration()}).
            self::CAPABILITY_RESOLVE_ALTERATIONS,
            // An Airbnb inquiry answered through the same `resolve`: a
            // pre-approval or a special offer, only after a person confirms
            // ({@see answerInquiry()}). There is no decline.
            self::CAPABILITY_ANSWER_INQUIRIES,

            /*
             * Deliberately absent:
             *
             * PUBLISH_LISTINGS — a property, its room types and its rate plans
             * are created in Channex (or through its create endpoints, which
             * this adapter does not call). Mapping attaches to what exists.
             *
             * MODIFY/CANCEL_RESERVATIONS — a booking belongs to the OTA that
             * took it. Channex relays changes to us, not the other way round.
             * That includes a change the host wants: Channex documents no
             * host-initiated alteration (only resolving the guest's own, and
             * `cancel` for one the host started on Airbnb), so a change staff
             * work out in Habitat is placed on Airbnb by a person, and Airbnb
             * sends it to the guest.
             *
             * WEBHOOKS — Channex is asked to say when a booking or message
             * arrives ({@see ChannexWebhooks}), but the capability names a
             * generic inbound route this adapter does not serve. Inbound
             * bookings and messages are still read on the five-minute pull:
             * bookings from the revisions feed, which is what Channex
             * recommends over webhooks for a PMS.
             */
        ];
    }

    /**
     * Check the key works, by asking for one property.
     *
     * The cheapest authenticated read there is: a bad key answers 401 and
     * anything else proves the credential reaches an account.
     */
    public function testConnection(ChannelAccount $account): ChannelSyncResult
    {
        try {
            $body = $this->client($account)->get('properties', ['pagination' => ['limit' => 1]]);
        } catch (ChannexRequestException $e) {
            return $this->failure($e);
        }

        $properties = is_array($body['data'] ?? null) ? $body['data'] : [];

        return ChannelSyncResult::success(null, [
            'properties_visible' => count($properties),
        ]);
    }

    /**
     * The room types this key can see, as mappable listings.
     *
     * One payload per room type, because a room type is the thing that holds
     * inventory and therefore the thing one of our listings corresponds to.
     * The property and the rate plan it needs are carried in `extra` so the
     * mapping screen can store all three without a second round trip.
     *
     * @return list<ChannelListingPayload>
     */
    public function importListings(ChannelAccount $account): array
    {
        $client = $this->client($account);

        try {
            // Every page: Channex serves at most 100 records at a time, and an
            // account past that would otherwise lose whatever sorted last.
            $properties = $client->all('properties');
            $roomTypes = $client->all('room_types');
            $ratePlans = $client->all('rate_plans');
        } catch (ChannexRequestException $e) {
            Log::warning('Could not read the Channex catalogue.', ['error' => $e->getMessage()]);

            return [];
        }

        // Every plan each room type has, offered on the mapping. A room type
        // with exactly one has its plan chosen here; one with several is a
        // choice an operator makes on the mapping screen, because picking one
        // silently would publish prices under a plan nobody chose while the
        // other kept whatever it had.
        //
        // The currency comes from the plan too. A room type has none — a real
        // account returns no `currency` on it at all — because in Channex a
        // price is the rate plan's, and so is the currency it is quoted in.
        $plansFor = [];
        $defaultRateOf = [];

        foreach ($ratePlans as $plan) {
            $roomTypeId = $this->str($plan, 'room_type_id');
            $planId = $this->str($plan, 'id');

            if ($roomTypeId === null || $planId === null) {
                continue;
            }

            $plansFor[$roomTypeId][] = [
                'id' => $planId,
                'title' => $this->str($plan, 'title') ?? 'Untitled rate plan',
                'currency' => $this->str($plan, 'currency'),
            ];
            $defaultRateOf[$planId] = $this->defaultRate($plan);
        }

        /*
         * The property each room type belongs to, which is where Channex keeps
         * the address, the country and whether it is the sample every staging
         * account comes with. A room type says none of that itself, and a
         * property made from it here would otherwise have nowhere to be.
         */
        $propertyOf = [];

        foreach ($properties as $property) {
            $propertyId = $this->str($property, 'id');

            if ($propertyId !== null) {
                $propertyOf[$propertyId] = $property;
            }
        }

        $payloads = [];

        foreach ($roomTypes as $roomType) {
            $id = $this->str($roomType, 'id');

            if ($id === null) {
                continue;
            }

            $plans = $plansFor[$id] ?? [];
            $only = count($plans) === 1 ? $plans[0] : null;
            $property = $propertyOf[$this->str($roomType, 'property_id') ?? ''] ?? [];
            $currency = $only['currency'] ?? $this->str($property, 'currency');
            $defaultRate = $only === null ? null : ($defaultRateOf[$only['id']] ?? null);

            $payloads[] = new ChannelListingPayload(
                externalListingId: $id,
                title: $this->str($roomType, 'title') ?? 'Channex room type',
                maxGuests: $this->int($roomType, 'occ_adults'),
                addressLine1: $this->str($property, 'address'),
                city: $this->str($property, 'city'),
                countryCode: $this->str($property, 'country'),
                latitude: $this->float($property, 'latitude'),
                longitude: $this->float($property, 'longitude'),
                currency: $currency,
                // The plan's own default, so a property made from this room
                // type can be priced at once. Only where there is one plan to
                // take it from and the amount is real: staging's demo plans
                // say 0.00, and a zero price is no price.
                baseRate: $defaultRate === null || $currency === null ? null : (($this->minorUnits($defaultRate, $currency) ?: null)),
                extra: [
                    self::META => [
                        'property_id' => $this->str($roomType, 'property_id'),
                        'property_title' => $this->str($property, 'title'),
                        // The sample property every staging account comes
                        // with. Its room types are listed, never made into
                        // properties of ours.
                        'is_demo' => ($property['is_demo'] ?? false) === true,
                        // Null where there is a choice to make. The import
                        // drops nulls, so a plan somebody already chose is
                        // not cleared by reading the catalogue again.
                        'rate_plan_id' => $only['id'] ?? null,
                        'rate_plan_count' => count($plans),
                        'rate_plans' => $plans,
                        // Kept beside the plan it belongs to, so a push can
                        // refuse prices quoted in something else.
                        'currency' => $only['currency'] ?? null,
                    ],
                ],
            );
        }

        return $payloads;
    }

    /**
     * The Channex property a mapping belongs to, on this connection.
     *
     * One property is one message queue and one rate limit at Channex's end,
     * so that is what room types are grouped by. A mapping that does not know
     * its property travels alone and is refused by name.
     */
    public function ariBatchKey(ChannelListing $listing): ?string
    {
        $meta = is_array($listing->metadata[self::META] ?? null) ? $listing->metadata[self::META] : [];
        $propertyId = $this->str($meta, 'property_id');

        return $propertyId === null || $listing->channel_account_id === null
            ? null
            : $listing->channel_account_id.':'.$propertyId;
    }

    /**
     * Send the calendar for a room type.
     *
     * One request, whatever the length of the window: equal consecutive days
     * are collapsed into a single `date_from`/`date_to` entry.
     */
    public function pushAvailability(ChannelListing $listing, ChannelAvailabilityUpdate $update): ChannelSyncResult
    {
        return $this->pushAvailabilityBatch([[$listing, $update]])[0];
    }

    /**
     * Send several room types' calendars as one message.
     *
     * {@inheritDoc}
     */
    public function pushAvailabilityBatch(array $updates): array
    {
        return $this->sendBatch('availability', 'room_type_id', $updates, function (ChannelListing $listing, ChannelAvailabilityUpdate $update): array|ChannelSyncResult {
            $target = $this->target($listing, needsRatePlan: false);

            if ($target instanceof ChannelSyncResult) {
                return $target;
            }

            $values = [];

            foreach ($this->runs($update->days) as $run) {
                $values[] = $this->window($run) + [
                    'property_id' => $target['property_id'],
                    'room_type_id' => $target['room_type_id'],
                    'availability' => (int) $run['value'],
                ];
            }

            if ($values === []) {
                return ChannelSyncResult::permanentFailure('empty_update', 'No dates were supplied.');
            }

            return ['address' => $target['room_type_id'], 'values' => $values, 'nights' => count($update->days)];
        });
    }

    /**
     * Send prices and stay restrictions for a rate plan.
     *
     * Channex takes both on one endpoint, which is also how it wants them: the
     * price for a night and the rules about staying that night are one message
     * about one rate plan.
     *
     * Minimum stay is sent as `min_stay_arrival`, never as the virtual
     * `min_stay`. Channex only accepts `min_stay` when the property's
     * `min_stay_type` is not `both` — and `both` is exactly what the staging
     * demo property is set to, so every minimum stay would have been refused.
     * Nor is there anything to translate: the platform applies minimum stay
     * by arrival date ({@see StayRestrictionChecker}), so the arrival rule is
     * what it means on every property, whatever that property's setting.
     */
    public function pushRates(ChannelListing $listing, ChannelRateUpdate $update): ChannelSyncResult
    {
        return $this->pushRatesBatch([[$listing, $update]])[0];
    }

    /**
     * Send several rate plans' prices and restrictions as one message.
     *
     * {@inheritDoc}
     */
    public function pushRatesBatch(array $updates): array
    {
        return $this->sendBatch('restrictions', 'rate_plan_id', $updates, fn (ChannelListing $listing, ChannelRateUpdate $update): array|ChannelSyncResult => $this->rateValues($listing, $update));
    }

    /**
     * One rate plan's entries for the restrictions message, or why it cannot
     * be sent.
     *
     * @return array{address: string, values: list<array<string, mixed>>, nights: int}|ChannelSyncResult
     */
    private function rateValues(ChannelListing $listing, ChannelRateUpdate $update): array|ChannelSyncResult
    {
        $target = $this->target($listing, needsRatePlan: true);

        if ($target instanceof ChannelSyncResult) {
            return $target;
        }

        /*
         * Rates go as minor units, which Channex reads in the rate plan's own
         * currency. A plan in pounds sent dollar cents would publish the
         * number unchanged under the wrong currency, answer 200, and sell
         * every night at the wrong price. The plan's currency is known from
         * the import, so a mismatch is refused here rather than discovered on
         * an OTA.
         */
        if ($target['currency'] !== null && strtoupper($update->currency) !== $target['currency']) {
            return ChannelSyncResult::permanentFailure(
                'currency_mismatch',
                sprintf(
                    'The Channex rate plan is priced in %s and this listing in %s. Nothing was sent.',
                    $target['currency'],
                    strtoupper($update->currency),
                ),
            );
        }

        /*
         * One value per run of nights that are told the same thing, carrying
         * every field it is told and no other. The synchroniser decides what
         * that is: for an ordinary push, the rules the changes set on the
         * nights they touched; for a full sync, every rule on every night.
         * Channex checks each test against exactly that — a price set for one
         * night is one value with a rate — and asks for merged date ranges
         * rather than a value per night or per rule.
         */
        $fields = [
            'rate' => $update->nightlyRates,
            'min_stay_arrival' => $update->minimumStay,
            'max_stay' => $update->maximumStay,
            'closed_to_arrival' => $update->closedToArrival,
            'closed_to_departure' => $update->closedToDeparture,
            'stop_sell' => $update->stopSell,
        ];

        $nights = [];

        foreach ($fields as $field => $map) {
            foreach ($map as $date => $value) {
                if ($value === null) {
                    continue;
                }

                if ($field === 'rate' && (int) $value <= 0) {
                    // Channex requires a rate above zero, and a zero here
                    // means the pricing engine produced nothing for those
                    // nights rather than that they are free.
                    return ChannelSyncResult::permanentFailure(
                        'invalid_rate',
                        sprintf('The rate for %s is not a positive amount.', $date),
                    );
                }

                $nights[(string) $date][$field] = in_array($field, ['rate', 'min_stay_arrival', 'max_stay'], true) ? (int) $value : (bool) $value;
            }
        }

        ksort($nights);

        $values = [];

        foreach ($this->runs(array_map(fn (array $said): string => json_encode($said, JSON_THROW_ON_ERROR), $nights)) as $run) {
            $values[] = $this->window($run) + [
                'property_id' => $target['property_id'],
                'rate_plan_id' => $target['rate_plan_id'],
            ] + json_decode($run['value'], true, flags: JSON_THROW_ON_ERROR);
        }

        if ($values === []) {
            return ChannelSyncResult::permanentFailure('empty_update', 'No rates or restrictions were supplied.');
        }

        return ['address' => (string) $target['rate_plan_id'], 'values' => $values, 'nights' => count($nights)];
    }

    /**
     * Read the bookings Channex has not been told we have.
     *
     * The feed, not the bookings list: Channex's guidance is explicit that a
     * PMS should poll the revisions feed and acknowledge what it saves, and
     * their certification refuses `GET /bookings` for this.
     *
     * Nothing is acknowledged here. Reading a revision is not storing it, and
     * Channex never offers an acknowledged revision again — so a booking
     * acknowledged here and then refused by the importer, for a room type
     * nobody had linked yet, was gone for good. The importer acknowledges
     * each one after saving it ({@see acknowledgeReservation()}); anything
     * else stays in the feed, and Channex re-offers it for thirty minutes and
     * then emails a warning, which is the right outcome for a booking with
     * nowhere to go.
     *
     * The first time a connection is read — and on any full pull — the
     * revisions list is read as well, for stays that have not ended or ended
     * in the last ninety days. The feed only carries what Channex has not
     * delivered, so a booking made before the connection existed would
     * otherwise never arrive — every staging account's demo bookings among
     * them, which Channex makes the day the account is opened. It is never
     * read as the routine way in.
     *
     * @return list<ChannelReservationPayload>
     */
    public function importReservations(ChannelAccount $account, ?DateTimeImmutable $since = null): array
    {
        $client = $this->client($account);
        $feed = [];

        try {
            // Oldest first, so a booking and its later modification are
            // applied in the order they happened.
            $body = $client->get('booking_revisions/feed', ['order' => ['inserted_at' => 'asc']]);
        } catch (ChannexRequestException $e) {
            Log::warning('Could not read the Channex booking feed.', ['error' => $e->getMessage()]);

            $body = [];
        }

        foreach ($this->collection($body) as $revision) {
            $payload = $this->reservation($revision);

            if ($payload === null) {
                Log::warning('A Channex booking revision could not be read and was left unacknowledged.', [
                    'revision_id' => $this->str($revision, 'id'),
                ]);

                continue;
            }

            $feed[] = $payload;
        }

        // A booking with a revision waiting in the feed arrives through the
        // feed, which carries its newest state and is acknowledged.
        $waiting = array_values(array_filter(array_map(
            fn (ChannelReservationPayload $payload): ?string => $this->str($payload->raw, 'booking_id'),
            $feed,
        )));

        return [...$this->existingBookings($account, $client, $since === null, $waiting), ...$feed, ...$this->inquiries($client, $account)];
    }

    /**
     * Airbnb inquiries: a guest asking about dates, with no booking yet.
     *
     * They never come through the bookings feed. Channex's live feed holds an
     * "inquiry" event for each, naming the room type, the dates and the guest,
     * and its id is what the inquiry is kept under here — the thread the guest
     * wrote in names the same event, so its chat lands on it. Read every pull,
     * newest first, so a pre-approval or a decline is seen. One the stay of
     * which is already over is left out: nothing is left to answer.
     *
     * Never acknowledged: there is nothing in Channex's feed to acknowledge.
     *
     * A busy account can take more than one page of inquiries between two
     * pulls. A page is read past the first only while the one before was
     * full, none of it was known here already and its stays are not all
     * over: then there may be newer inquiries further down that nothing
     * else would bring in. At most {@see INQUIRY_PAGES} pages.
     *
     * @return list<ChannelReservationPayload>
     */
    private function inquiries(ChannexClient $client, ChannelAccount $account): array
    {
        $payloads = [];

        for ($page = 1; $page <= self::INQUIRY_PAGES; $page++) {
            try {
                $body = $client->get('live_feed', [
                    'filter' => ['event' => 'inquiry'],
                    'order' => ['inserted_at' => 'desc'],
                    'pagination' => ['page' => $page, 'limit' => self::INQUIRY_PAGE_SIZE],
                ]);
            } catch (ChannexRequestException $e) {
                // The bookings are what this pull is for; inquiries wait for
                // the next one.
                Log::warning('Could not read Channex inquiries.', ['error' => $e->getMessage(), 'page' => $page]);

                break;
            }

            $events = ChannexClient::records($body);
            $readable = [];

            foreach ($events as $event) {
                $payload = $this->inquiry($event);

                if ($payload !== null) {
                    $readable[] = $payload;
                }
            }

            $payloads = [...$payloads, ...$readable];

            if (count($events) < self::INQUIRY_PAGE_SIZE || $readable === []) {
                break;
            }

            $known = Reservation::query()
                ->where('channel_account_id', $account->getKey())
                ->whereIn('external_reservation_id', array_map(
                    static fn (ChannelReservationPayload $payload): string => $payload->externalReservationId,
                    $readable,
                ))
                ->exists();

            if ($known) {
                break;
            }
        }

        return $payloads;
    }

    /**
     * The inquiry a Channex `inquiry` webhook is about, read from the
     * webhook itself, so it is in the inbox within seconds rather than at the
     * next pull. Null when the body does not carry one this can read.
     *
     * @param  array<string, mixed>  $body  the webhook's whole body
     */
    public function inquiryFromWebhook(array $body): ?ChannelReservationPayload
    {
        $details = is_array($body['payload'] ?? null) ? $body['payload'] : [];
        $id = $this->str($details, 'live_feed_event_id');

        if ($id === null) {
            return null;
        }

        return $this->inquiry([
            'id' => $id,
            'inserted_at' => $this->str($body, 'timestamp'),
            'payload' => $details,
        ]);
    }

    /**
     * One live-feed inquiry event as a reservation in the "inquiry" or
     * "pre_approved" state, or null when it names no room and dates or its
     * stay is over.
     *
     * No money: an inquiry's payout is what Airbnb would pay if the guest
     * booked, kept for reference, never recorded as paid.
     *
     * @param  array<string, mixed>  $event
     */
    private function inquiry(array $event): ?ChannelReservationPayload
    {
        $id = $this->str($event, 'id');
        $body = is_array($event['payload'] ?? null) ? $event['payload'] : [];
        $details = is_array($body['booking_details'] ?? null) ? $body['booking_details'] : [];
        $roomType = $this->str($details, 'room_type_id');
        $arrival = $this->str($details, 'checkin_date');
        $departure = $this->str($details, 'checkout_date');

        if ($id === null || $roomType === null || $arrival === null || $departure === null
            || $departure <= $arrival || $departure < now()->toDateString()) {
            return null;
        }

        $currency = $this->str($details, 'currency') ?? 'XXX';

        return new ChannelReservationPayload(
            externalReservationId: self::INQUIRY.$id,
            externalListingId: $roomType,
            status: self::inquiryStatus($this->str($body, 'status')),
            checkIn: new DateTimeImmutable($arrival),
            checkOut: new DateTimeImmutable($departure),
            currency: $currency,
            totalAmount: 0,
            // Channex's live feed names it `payout_amount`; its system line
            // about the same inquiry says `expected_payout_amount_accurate`.
            payoutAmount: $this->minorUnits(
                $details['payout_amount'] ?? $details['expected_payout_amount_accurate'] ?? $details['expected_payout_amount'] ?? null,
                $currency,
            ),
            adults: max(1, $this->int($details, 'number_of_adults') ?? $this->int($details, 'number_of_guests') ?? 1),
            children: $this->int($details, 'number_of_children') ?? 0,
            infants: $this->int($details, 'number_of_infants') ?? 0,
            pets: $this->int($details, 'number_of_pets') ?? 0,
            guestFirstName: $this->str($details, 'guest_name'),
            bookedAt: $this->timestamp($event, 'inserted_at'),
            raw: array_merge($event, [
                'type' => 'inquiry',
                'ota_name' => 'AirBNB',
                'message_thread_id' => $this->str($body, 'message_thread_id'),
            ]),
        );
    }

    /**
     * An inquiry's state in this platform's words. Channex writes "active"
     * for one waiting on the host; Airbnb's pre-approval and special offer
     * invite the guest to book; a declined or expired one is over.
     */
    public static function inquiryStatus(?string $status): string
    {
        return match (str_replace(['-', ' '], '_', mb_strtolower((string) $status))) {
            'pre_approved', 'preapproved', 'special_offer' => 'pre_approved',
            'declined', 'denied', 'expired', 'withdrawn', 'cancelled', 'canceled', 'not_possible' => 'cancelled',
            default => 'inquiry',
        };
    }

    /**
     * What Channex holds for a property's nights: price and stay rules per
     * rate plan, keyed by plan and then by date.
     *
     * Read once per room type, to start a calendar made from Channex from
     * Channex's prices ({@see ChannexCalendarSeeder}).
     * After that Habitat owns the calendar and only ever sends it.
     *
     * @return array<string, array<string, array<string, mixed>>>
     *
     * @throws ChannexRequestException
     */
    public function calendarFor(ChannelAccount $account, string $propertyId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $body = $this->client($account)->get('restrictions', ['filter' => [
            'property_id' => $propertyId,
            'date' => ['gte' => $from->toDateString(), 'lte' => $to->toDateString()],
            'restrictions' => 'rate,min_stay_arrival,max_stay,closed_to_arrival,closed_to_departure,stop_sell',
        ]]);

        $plans = is_array($body['data'] ?? null) ? $body['data'] : [];

        return array_filter($plans, 'is_array');
    }

    /**
     * Tell Channex a booking revision is stored here.
     *
     * Only revisions from the feed are acknowledged. One read from the
     * revisions list is a booking's state as it already stood, not one Channex
     * is waiting to hear about, and acknowledging every booking on every full
     * pull would be a request per booking for nothing.
     */
    public function acknowledgeReservation(ChannelAccount $account, ChannelReservationPayload $payload): void
    {
        $fromFeed = ($payload->raw['type'] ?? null) === 'booking_revision' && ! isset($payload->raw[self::FROM_LIST]);
        $revisionId = $fromFeed ? $this->str($payload->raw, 'id') : null;

        if ($revisionId === null) {
            return;
        }

        try {
            $this->client($account)->post('booking_revisions/'.$revisionId.'/ack');
        } catch (ChannexRequestException $e) {
            // The booking is stored: a failed acknowledgement means Channex
            // offers it again, and the import is idempotent on the OTA's
            // reservation code, so it lands once either way.
            Log::warning('Could not acknowledge a Channex booking revision.', [
                'revision_id' => $revisionId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Bookings that exist already, read once per connection and on a full
     * pull: stays still to come, and recent history — ninety days of it, not
     * the whole life of a hotel.
     *
     * From the revisions list, not the bookings list, which Channex's
     * certification refuses. A booking's newest revision is its state as it
     * stands; one that ends cancelled is left behind, because a stay that is
     * not happening is not a booking to bring in, and one with a revision
     * waiting in the feed is left to the feed. The connection remembers it has
     * done this, so the list is not read again on the next five-minute pull.
     *
     * @param  list<string>  $waiting  bookings with a revision in the feed
     * @return list<ChannelReservationPayload>
     */
    private function existingBookings(ChannelAccount $account, ChannexClient $client, bool $firstOrFull, array $waiting): array
    {
        if (! $firstOrFull && isset($account->settings['channex_bookings_imported_at'])) {
            return [];
        }

        try {
            $revisions = $client->all('booking_revisions', [
                'filter' => ['departure_date' => ['gte' => CarbonImmutable::today()->subDays(90)->toDateString()]],
                // Oldest first, so the one kept for each booking is its newest.
                'order' => ['inserted_at' => 'asc'],
            ]);
        } catch (ChannexRequestException $e) {
            // Not remembered as done, so the next pull tries again.
            Log::warning('Could not read existing Channex bookings.', ['error' => $e->getMessage()]);

            return [];
        }

        $latest = [];

        foreach ($revisions as $revision) {
            $bookingId = $this->str($revision, 'booking_id');

            if ($bookingId !== null) {
                $latest[$bookingId] = $revision;
            }
        }

        $payloads = [];

        foreach ($latest as $bookingId => $revision) {
            if (in_array($bookingId, $waiting, true) || $this->str($revision, 'status') === 'cancelled') {
                continue;
            }

            $payload = $this->reservation([self::FROM_LIST => true] + $revision);

            if ($payload !== null) {
                $payloads[] = $payload;
            }
        }

        $account->forceFill(['settings' => array_replace($account->settings ?? [], [
            'channex_bookings_imported_at' => now()->toIso8601String(),
        ])])->save();

        return $payloads;
    }

    /**
     * Guest messages from Channex's message threads, oldest first.
     *
     * Every thread is listed — Channex documents no filter by last message — and
     * only those with a message since the last pull are opened. A thread seen
     * here for the first time is placed by its booking's newest revision, read
     * once: it names the OTA's reservation code, which the reservation here is
     * stored under, and the room type, which is what a mapping is.
     *
     * The property's side of a thread comes along, marked as the host's, so a
     * reply somebody typed into Booking.com is not taken for the guest's.
     * Channex's own system lines — an Airbnb inquiry's "inquiry" — are nobody's
     * words and are left out.
     *
     * @return list<ChannelMessagePayload>
     */
    public function importConversations(ChannelAccount $account, ?DateTimeImmutable $since = null): array
    {
        $this->readIssues = [];
        $this->unmappedConversationCount = 0;
        $this->quietThreadCount = 0;
        $this->threadInquiries = [];
        $this->conversationsUnavailable = null;

        $client = $this->client($account);

        try {
            $threads = $client->all('message_threads', ['order' => ['inserted_at' => 'desc']]);
        } catch (ChannexRequestException $e) {
            if ($e->errorCode === 403) {
                $this->conversationsUnavailable = self::NO_MESSAGES_APP;
            } else {
                $this->readIssues[] = $e->getMessage();
            }

            return [];
        }

        $known = Conversation::query()
            ->where('channel_account_id', $account->getKey())
            ->whereIn('external_thread_id', array_column($threads, 'id'))
            ->pluck('external_thread_id')
            ->all();

        $linked = $account->listings()->whereNotNull('listing_id')->get()
            ->groupBy(fn (ChannelListing $mapping): string => (string) ($mapping->metadata[self::META]['property_id'] ?? ''));

        $messages = [];
        $bookings = [];

        foreach ($threads as $thread) {
            $threadId = $this->str($thread, 'id');
            $lastMessageAt = $this->timestamp($thread, 'last_message_received_at');
            $isNew = $threadId !== null && ! in_array($threadId, $known, true);

            // A thread already here needs only what is new since the last
            // pull. One not here yet is read in full, whenever it last
            // moved — one that could not be placed before (an inquiry, until
            // inquiries could be) would otherwise never come in. Within
            // reason: one quiet for two months is history.
            $from = $isNew && $since !== null ? CarbonImmutable::now()->subDays(60) : $since;

            if ($threadId === null || ($from !== null && $lastMessageAt !== null && $lastMessageAt < $from)) {
                if ($isNew && $from !== null) {
                    $this->quietThreadCount++;
                }

                continue;
            }

            try {
                $rows = $client->all('message_threads/'.$threadId.'/messages', ['order' => ['inserted_at' => 'asc']]);
            } catch (ChannexRequestException) {
                $this->readIssues[] = 'A Channex conversation could not be read; the next pull tries it again.';

                continue;
            }

            // A conversation already here is found by its thread id; only a
            // new one needs to know where it belongs.
            $anchor = in_array($threadId, $known, true)
                ? ['reservation' => null, 'room_type' => null]
                : $this->anchor($client, $thread, $rows, $linked, $bookings);

            if ($anchor === null) {
                // Left for the next pull rather than opened without the
                // booking it belongs to, which nothing would attach later.
                $this->readIssues[] = 'A Channex conversation\'s booking could not be read; the next pull tries it again.';

                continue;
            }

            /*
             * New, and no room linked here can be named for it: an Airbnb
             * inquiry in a property with several rooms, whose live-feed event
             * could not be read and whose system line names no room. It used
             * to be counted and dropped, so a guest asking about a room never
             * appeared anywhere. It is brought in on its property instead,
             * marked as needing its room chosen, and handed to a person
             * ({@see ChannelMessageImporter}); a later pull that can place it
             * puts it on its room.
             */
            $placeOnProperty = ! in_array($threadId, $known, true) && $anchor['reservation'] === null && $anchor['room_type'] === null;

            if ($placeOnProperty) {
                $this->unmappedConversationCount++;
            }

            foreach ($rows as $row) {
                $sender = $this->str($row, 'sender');
                $sentAt = $this->timestamp($row, 'inserted_at');
                $body = $this->messageBody($account, $row);

                if (! in_array($sender, ['guest', 'property'], true)
                    || $body === null
                    || (! $isNew && $since !== null && $sentAt !== null && $sentAt < $since)) {
                    continue;
                }

                $messages[] = new ChannelMessagePayload(
                    body: $body,
                    externalThreadId: $threadId,
                    externalMessageId: $this->str($row, 'id'),
                    externalReservationId: $anchor['reservation'],
                    senderName: $sender === 'guest' ? $this->str($thread, 'title') : null,
                    sentAt: $sentAt,
                    // The same links the body's lines carry, as files the
                    // inbox records and reads through this connection.
                    files: $this->attachmentLinks($account, $row),
                    attachments: array_filter([
                        'listing_id' => $anchor['room_type'],
                        'channel_property_id' => $placeOnProperty ? $this->str($thread, 'property_id') : null,
                        'needs_mapping' => $placeOnProperty ? 'room' : null,
                        // In the inbox's words for the OTA, not Channex's
                        // ("BookingCom", "AirBNB").
                        'source_channel' => match (mb_strtolower((string) $this->str($thread, 'provider'))) {
                            'bookingcom' => 'booking.com',
                            'airbnb' => 'airbnb',
                            'expedia' => 'expedia',
                            default => $this->str($thread, 'provider'),
                        },
                        'guest_name' => $this->str($thread, 'title'),
                        'sender_role' => $sender === 'guest' ? 'guest' : 'host',
                        // Airbnb's own thread id, for "Open on Airbnb". Not
                        // in Channex's documented thread; read only if a
                        // thread's meta carries one.
                        'ota_thread_id' => $this->otaThreadId($thread),
                    ], static fn (mixed $value): bool => $value !== null),
                );
            }
        }

        usort($messages, fn ($a, $b) => ($a->sentAt?->getTimestamp() ?? 0) <=> ($b->sentAt?->getTimestamp() ?? 0));

        return $messages;
    }

    /**
     * The OTA's own id for a thread, when its meta names one. Channex's
     * documentation lists no such field, so this is read defensively and
     * only a plain number (Airbnb's thread ids are) is taken.
     *
     * @param  array<string, mixed>  $thread
     */
    private function otaThreadId(array $thread): ?string
    {
        $meta = is_array($thread['meta'] ?? null) ? $thread['meta'] : [];

        foreach (['ota_message_thread_id', 'ota_thread_id', 'thread_id'] as $key) {
            $value = $meta[$key] ?? null;

            if ((is_string($value) || is_int($value)) && preg_match('/^\d{4,20}$/', (string) $value) === 1) {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * Put a reply into the guest's Channex thread, which relays it to the OTA
     * the guest wrote through.
     *
     * With files, the way Channex documents it: each is uploaded first
     * (`POST /attachments`, base64), so one Channex will not take stops the
     * reply before the guest has anything; then the words go as one message
     * and each file as its own, carrying its `attachment_id` — a message
     * with words in it ignores an attachment. A file refused after the words
     * went is reported on that file, and the reply stands as sent.
     */
    public function sendMessage(ChannelListing $listing, ChannelMessagePayload $message): ChannelSyncResult
    {
        $thread = $message->externalThreadId;
        $account = $listing->account;

        if ($thread === null) {
            return ChannelSyncResult::permanentFailure(
                'no_thread',
                'There is no Channex conversation to reply into. Channex starts one with the guest\'s booking or first message.',
            );
        }

        if ($account === null) {
            return ChannelSyncResult::permanentFailure('account_missing', 'This mapping has no Channex connection behind it.');
        }

        $client = $this->client($account);
        $uploaded = [];

        foreach ($message->files as $index => $file) {
            $name = (string) ($file['name'] ?? 'attachment');
            $type = mb_strtolower((string) ($file['mime_type'] ?? ''));

            if (! in_array($type, $this->attachmentTypes(), true)) {
                return ChannelSyncResult::permanentFailure(
                    'attachment_type',
                    sprintf('Channex carries photos (JPEG or PNG) and PDFs; %s is neither, so nothing was sent.', $name),
                );
            }

            try {
                $answer = $client->post('attachments', ['attachment' => [
                    'file' => base64_encode((string) value($file['contents'] ?? '')),
                    'file_name' => $name,
                    'file_type' => $type,
                ]]);
            } catch (ChannexRequestException $e) {
                $failure = $this->messageFailure($e);

                return $failure->retryable
                    ? ChannelSyncResult::transientFailure((string) $failure->errorCode, sprintf('%s could not be uploaded to Channex, so nothing was sent. %s', $name, $failure->errorMessage))
                    : ChannelSyncResult::permanentFailure((string) $failure->errorCode, sprintf('%s could not be uploaded to Channex, so nothing was sent. %s', $name, $failure->errorMessage));
            }

            $id = $answer['data']['id'] ?? null;

            if (! is_string($id) || $id === '') {
                return ChannelSyncResult::permanentFailure('attachment_upload', sprintf('Channex took %s but gave no id for it, so nothing was sent.', $name));
            }

            $uploaded[] = ['key' => (string) ($file['id'] ?? $index), 'name' => $name, 'channex_id' => $id];
        }

        $first = null;

        if (trim($message->body) !== '' || $uploaded === []) {
            try {
                $answer = $client->post('message_threads/'.$thread.'/messages', [
                    'message' => ['message' => $message->body],
                ]);
            } catch (ChannexRequestException $e) {
                return $this->messageFailure($e);
            }

            $id = $answer['data']['id'] ?? null;
            $first = is_string($id) ? $id : null;
        }

        $sent = trim($message->body) !== '' || $uploaded === [];
        $files = [];

        foreach ($uploaded as $file) {
            try {
                $answer = $client->post('message_threads/'.$thread.'/messages', [
                    'message' => ['attachment_id' => $file['channex_id']],
                ]);
            } catch (ChannexRequestException $e) {
                // Nothing reached the guest yet: the reply failed as a whole.
                if (! $sent) {
                    return $this->messageFailure($e);
                }

                $files[$file['key']] = [
                    'external_id' => $file['channex_id'],
                    'failure_reason' => 'Channex did not send this file: '.$this->messageFailure($e)->errorMessage,
                ];

                continue;
            }

            $id = $answer['data']['id'] ?? null;
            $first ??= is_string($id) ? $id : null;
            $sent = true;

            $files[$file['key']] = [
                'external_id' => $file['channex_id'],
                // Each file is its own message in the thread, and comes back
                // on the next pull under this id: known as ours, not new.
                'external_message_id' => is_string($id) ? $id : null,
            ];
        }

        // The message's own id, so the copy that comes back on the next pull
        // is known as the one sent from here.
        return ChannelSyncResult::success($first, array_filter([
            'thread' => $thread,
            'files' => $files === [] ? null : $files,
        ]));
    }

    /**
     * Channex's refusal of a message, in an operator's words.
     */
    private function messageFailure(ChannexRequestException $e): ChannelSyncResult
    {
        return match (true) {
            $e->errorCode === 403 => ChannelSyncResult::permanentFailure('messages_app_missing', self::NO_MESSAGES_APP),
            $e->errorCode === 404 => ChannelSyncResult::permanentFailure(
                'thread_missing',
                'Channex no longer has this conversation, so the reply could not be sent.',
            ),
            ($e->body['errors']['code'] ?? null) === 'not_supported' => ChannelSyncResult::permanentFailure(
                'not_supported',
                'The channel this guest booked through does not take messages through Channex. Reply to them another way.',
            ),
            default => $this->failure($e),
        };
    }

    /**
     * Where a thread new to this platform belongs: the reservation code its
     * booking was imported under, and the room type it is for.
     *
     * Null when the thread has a booking whose revisions could not be read
     * just now.
     *
     * @param  array<string, mixed>  $thread
     * @param  list<array<string, mixed>>  $rows
     * @param  Collection<string, Collection<int, ChannelListing>>  $linked
     * @param  array<string, array<string, mixed>|false>  $bookings  read so far in this pull
     * @return array{reservation: ?string, room_type: ?string}|null
     */
    private function anchor(ChannexClient $client, array $thread, array $rows, Collection $linked, array &$bookings): ?array
    {
        $bookingId = $this->str($thread, 'booking_id');

        if ($bookingId !== null && ! array_key_exists($bookingId, $bookings)) {
            try {
                // Its newest revision, from the revisions list: Channex's
                // certification refuses the bookings endpoints.
                $read = $client->get('booking_revisions', [
                    'filter' => ['booking_id' => $bookingId],
                    'order' => ['inserted_at' => 'desc'],
                    'pagination' => ['page' => 1, 'limit' => 1],
                ]);
                $bookings[$bookingId] = ChannexClient::records($read)[0] ?? false;
            } catch (ChannexRequestException) {
                return null;
            }
        }

        $booking = $bookingId === null ? false : $bookings[$bookingId];

        if (is_array($booking)) {
            $rooms = is_array($booking['rooms'] ?? null) ? $booking['rooms'] : [];
            $first = is_array($rooms[0] ?? null) ? $rooms[0] : [];

            return [
                // As {@see reservation()} stores a revision's, so the two meet.
                'reservation' => $this->str($booking, 'ota_reservation_code')
                    ?? $this->str($booking, 'unique_id')
                    ?? $bookingId,
                'room_type' => $this->str($first, 'room_type_id') ?? $this->onlyRoomType($thread, $linked),
            ];
        }

        // An Airbnb inquiry has no booking yet. The thread names the live-feed
        // event it began with, which is what the inquiry is imported under
        // ({@see inquiry()}), so the chat lands on it.
        $meta = is_array($thread['meta'] ?? null) ? $thread['meta'] : [];
        $eventId = $this->str($meta, 'reservation_live_feed_event_id');
        $inquiry = null;

        if ($eventId !== null) {
            $key = 'live_feed:'.$eventId;

            if (! array_key_exists($key, $bookings)) {
                try {
                    $read = $client->get('live_feed/'.$eventId);
                    $data = is_array($read['data'] ?? null) ? $read['data'] : [];
                    $bookings[$key] = is_array($data['attributes'] ?? null) ? $data['attributes'] : false;
                } catch (ChannexRequestException) {
                    return null;
                }
            }

            $event = $bookings[$key];

            if (is_array($event) && ($event['event'] ?? null) === 'inquiry') {
                $details = is_array($event['payload']['booking_details'] ?? null) ? $event['payload']['booking_details'] : [];
                $inquiry = [
                    'reservation' => self::INQUIRY.$eventId,
                    'room_type' => $this->str($details, 'room_type_id'),
                ];
            }
        }

        // Channex's system line about an inquiry names the room type asked for.
        foreach ($rows as $row) {
            $details = is_array($row['meta'] ?? null) ? ($row['meta']['booking_details'] ?? null) : null;
            $roomType = is_array($details) ? $this->str($details, 'room_type_id') : null;

            if ($roomType !== null) {
                // The live feed did not give the inquiry; the system line
                // describes it, dates and payout included, so it is kept
                // from there ({@see $threadInquiries}).
                if ($inquiry === null) {
                    $found = $this->inquiry([
                        'id' => $eventId ?? 'thread:'.$this->str($thread, 'id'),
                        'inserted_at' => $this->str($row, 'inserted_at'),
                        'payload' => [
                            'status' => $this->str($details, 'status') ?? $this->str($row['meta'], 'status'),
                            'message_thread_id' => $this->str($thread, 'id'),
                            'booking_details' => $details,
                        ],
                    ]);

                    if ($found !== null) {
                        $this->threadInquiries[] = $found;
                    }
                }

                return ['reservation' => $inquiry['reservation'] ?? null, 'room_type' => $roomType];
            }
        }

        if ($inquiry !== null && $inquiry['room_type'] !== null) {
            return $inquiry;
        }

        return ['reservation' => null, 'room_type' => $this->onlyRoomType($thread, $linked)];
    }

    /**
     * The room type linked here for a thread's property, when it is the only
     * one. Never a guess between several.
     *
     * @param  array<string, mixed>  $thread
     * @param  Collection<string, Collection<int, ChannelListing>>  $linked
     */
    private function onlyRoomType(array $thread, Collection $linked): ?string
    {
        $mappings = $linked->get($this->str($thread, 'property_id') ?? '');

        return $mappings !== null && $mappings->count() === 1
            ? (string) $mappings->first()->external_listing_id
            : null;
    }

    /**
     * A message's words, with a link for each attachment, or null when it has
     * neither. Channex gives attachments as paths under its API.
     *
     * @param  array<string, mixed>  $row
     */
    private function messageBody(ChannelAccount $account, array $row): ?string
    {
        $text = is_string($row['message'] ?? null) ? trim($row['message']) : '';
        $lines = $text === '' ? [] : [$text];

        // Still written into the words, as they always were: search, the
        // classifier and the agent read them, and a message that is only a
        // photo needs words to be imported. The inbox shows them as the
        // files they stand for ({@see AttachmentLines}).
        foreach ($this->attachmentLinks($account, $row) as $file) {
            $lines[] = 'Attachment: '.$file['reference'];
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    /**
     * A message's attachments: each as an absolute link under the
     * connection's server (Channex gives a path relative to its API), with
     * the name and type when Channex says them.
     *
     * @param  array<string, mixed>  $row
     * @return list<array{reference: string, name: ?string, mime_type: ?string}>
     */
    private function attachmentLinks(ChannelAccount $account, array $row): array
    {
        $base = $this->baseUrl($account);
        $files = [];

        foreach (is_array($row['attachments'] ?? null) ? $row['attachments'] : [] as $attachment) {
            $link = is_array($attachment) ? ($attachment['url'] ?? $attachment['link'] ?? null) : $attachment;

            if (! is_string($link) || $link === '' || preg_match('/\s/', $link) === 1) {
                continue;
            }

            $details = is_array($attachment) ? $attachment : [];

            $files[] = [
                'reference' => preg_match('#^https?://#i', $link) === 1 ? $link : $base.'/'.ltrim($link, '/'),
                'name' => $this->str($details, 'file_name') ?? $this->str($details, 'name') ?? $this->str($details, 'filename'),
                'mime_type' => $this->str($details, 'file_type') ?? $this->str($details, 'content_type') ?? $this->str($details, 'mime_type'),
            ];
        }

        return $files;
    }

    /** The connection's server, as the client reaches it. */
    private function baseUrl(ChannelAccount $account): string
    {
        return rtrim((string) ($account->credential('base_url') ?? config('pms.channels.channex.base_url')), '/');
    }

    // ------------------------------------------------------------------
    // Photos and files on messages
    // ------------------------------------------------------------------

    /**
     * What a reply may carry: photos and PDFs.
     *
     * Kept to what the OTAs behind Channex are known to show a guest.
     * Channex documents the upload (`file`, `file_name`, `file_type`) but not
     * which types each OTA passes on, and Booking.com's own messaging takes
     * pictures and PDFs; an office document is refused here, by name, rather
     * than sent to a guest who may never see it.
     *
     * @return list<string>
     */
    public function attachmentTypes(): array
    {
        return ['image/jpeg', 'image/png', 'application/pdf'];
    }

    public function opensAttachment(ChannelAccount $account, string $reference): bool
    {
        return ChannexClient::isUnder($reference, $this->baseUrl($account).'/');
    }

    /**
     * A guest's file, read with the connection's key. The link must be under
     * the connection's own server; the key goes nowhere else.
     *
     * @return array{contents: string, mime_type: ?string, name: ?string}
     *
     * @throws ChannexRequestException
     */
    public function fetchAttachment(ChannelAccount $account, string $reference): array
    {
        return $this->client($account)->file($reference, AttachmentTypes::MAX_FETCH_BYTES);
    }

    // ------------------------------------------------------------------
    // Booking history and guests' change requests
    // ------------------------------------------------------------------

    /**
     * Every revision of one Channex booking, oldest first, from the revisions
     * list (Channex's certification refuses the bookings endpoints).
     *
     * @return list<array<string, mixed>> flattened booking revisions
     *
     * @throws ChannexRequestException
     */
    public function bookingRevisions(ChannelAccount $account, string $bookingId): array
    {
        $rows = $this->client($account)->all('booking_revisions', [
            'filter' => ['booking_id' => $bookingId],
        ]);

        $rows = array_values(array_filter(
            $rows,
            fn (array $row): bool => ($this->str($row, 'booking_id') ?? $bookingId) === $bookingId,
        ));

        usort($rows, fn (array $a, array $b): int => strcmp(
            (string) ($this->str($a, 'inserted_at') ?? ''),
            (string) ($this->str($b, 'inserted_at') ?? ''),
        ));

        return $rows;
    }

    /**
     * A booking revision read from Channex's revisions list, as the import
     * would read it: never acknowledged, since it is not from the feed. Null
     * when it cannot be read.
     *
     * @param  array<string, mixed>  $revision  flattened, as {@see bookingRevisions()} gives it
     */
    public function bookingFromRevision(array $revision): ?ChannelReservationPayload
    {
        return $this->reservation([self::FROM_LIST => true] + $revision);
    }

    /**
     * A live-feed inquiry event, as {@see liveFeedEvent()} reads it, as the
     * import reads inquiries. Null when it names no room and dates, or its
     * stay is over.
     *
     * @param  array<string, mixed>  $event
     */
    public function inquiryFromEvent(array $event): ?ChannelReservationPayload
    {
        return $this->inquiry($event);
    }

    /**
     * The Channex booking a message thread belongs to, read from the thread
     * itself. Null when the thread names none or cannot be read.
     */
    public function bookingIdOfThread(ChannelAccount $account, string $threadId): ?string
    {
        try {
            $body = $this->client($account)->get('message_threads/'.$threadId);
        } catch (ChannexRequestException) {
            return null;
        }

        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $id = $data['relationships']['booking']['data']['id'] ?? $data['attributes']['booking_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Guests' change requests in Channex's live feed, newest first: one page
     * of them, which is more than arrive between two pulls.
     *
     * @return list<array<string, mixed>> flattened live-feed events
     *
     * @throws ChannexRequestException
     */
    public function alterationRequestEvents(ChannelAccount $account): array
    {
        $body = $this->client($account)->get('live_feed', [
            'filter' => ['event' => 'alteration_request'],
            'order' => ['inserted_at' => 'desc'],
            'pagination' => ['page' => 1, 'limit' => self::INQUIRY_PAGE_SIZE],
        ]);

        // Checked, not assumed: a feed that ignored the filter would otherwise
        // turn every inquiry into a change request.
        return array_values(array_filter(
            ChannexClient::records($body),
            static fn (array $event): bool => ($event['event'] ?? null) === 'alteration_request',
        ));
    }

    /**
     * One live-feed event, flattened, or null when Channex has none by that id.
     *
     * @return array<string, mixed>|null
     *
     * @throws ChannexRequestException
     */
    public function liveFeedEvent(ChannelAccount $account, string $eventId): ?array
    {
        try {
            $read = $this->client($account)->get('live_feed/'.$eventId);
        } catch (ChannexRequestException $e) {
            if ($e->errorCode === 404) {
                return null;
            }

            throw $e;
        }

        $data = is_array($read['data'] ?? null) ? $read['data'] : [];
        $attributes = is_array($data['attributes'] ?? null) ? $data['attributes'] : [];

        return $attributes === [] ? null : $attributes + ['id' => $data['id'] ?? $eventId];
    }

    /**
     * Answer an Airbnb inquiry's live-feed event, as a person decided:
     * `{"type":"preapproval","block_instant_booking":true}`, or
     * `{"type":"special_offer","total_price":450}` where the price is the
     * whole stay (nights and cleaning, not taxes) as a whole number in the
     * listing's currency. Channex offers no decline, and an offer cannot be
     * withdrawn or changed afterwards.
     *
     * @return array<string, mixed>
     */
    public function answerInquiry(ChannelAccount $account, string $eventId, ?int $specialOfferTotal = null): array
    {
        $resolution = $specialOfferTotal === null
            ? ['type' => 'preapproval', 'block_instant_booking' => true]
            : ['type' => 'special_offer', 'total_price' => $specialOfferTotal];

        return $this->client($account)->post('live_feed/'.$eventId.'/resolve', ['resolution' => $resolution]);
    }

    /**
     * Accept or decline a guest's change request.
     *
     * `{"resolution": {"accept": "accept"}}` or `"decline"`: for an alteration
     * Channex takes a string, not the boolean a request to book takes. Called
     * only after a person confirmed it in Habitat; nothing here answers a
     * guest on its own.
     *
     * @return array<string, mixed> Channex's answer
     *
     * @throws ChannexRequestException
     */
    public function resolveAlteration(ChannelAccount $account, string $eventId, bool $accept): array
    {
        return $this->client($account)->post('live_feed/'.$eventId.'/resolve', [
            'resolution' => ['accept' => $accept ? 'accept' : 'decline'],
        ]);
    }

    /**
     * A booking in Channex's booking-revision format, as the reservation
     * screens read it: its dates, guests, total, nightly rate and payout.
     *
     * Used for a booking revision and for the booking an alteration request
     * carries (`payload.bms`), which Channex gives in the same format. The
     * nightly rate is the nightly prices (`rooms[].days`) added up and divided
     * by the nights where Channex gives them, and the total divided by the
     * nights where it does not. The payout is the total less `ota_commission`
     * where Channex gives the commission.
     *
     * @param  array<string, mixed>  $revision
     * @return array{booking_id: ?string, revision_id: ?string, ota_reservation_code: ?string, ota_name: ?string, status: ?string, check_in: ?string, check_out: ?string, nights: ?int, guests: ?int, currency: ?string, total: ?int, nightly_rate: ?int, nightly_basis: ?string, payout: ?int, inserted_at: ?string, message_thread_id: ?string}
     */
    public static function stayOf(array $revision): array
    {
        $revision = self::unwrapRecord($revision);
        $str = static fn (array $row, string $key): ?string => is_string($row[$key] ?? null) && $row[$key] !== '' ? $row[$key] : null;
        $int = static fn (array $row, string $key): ?int => is_numeric($row[$key] ?? null) ? (int) $row[$key] : null;

        $rooms = array_values(array_filter(is_array($revision['rooms'] ?? null) ? $revision['rooms'] : [], 'is_array'));
        $first = $rooms[0] ?? [];
        $checkIn = $str($revision, 'arrival_date') ?? $str($first, 'checkin_date');
        $checkOut = $str($revision, 'departure_date') ?? $str($first, 'checkout_date');
        $currency = $str($revision, 'currency');
        $currency = $currency !== null && preg_match('/^[A-Za-z]{3}$/', $currency) === 1 ? strtoupper($currency) : null;

        $occupancy = is_array($revision['occupancy'] ?? null) ? $revision['occupancy'] : [];
        $adults = $int($occupancy, 'adults');
        $children = $int($occupancy, 'children');
        $guests = $adults === null && $children === null ? null : (int) $adults + (int) $children;

        $nights = null;
        if ($checkIn !== null && $checkOut !== null) {
            try {
                $nights = (int) CarbonImmutable::parse($checkIn)->diffInDays(CarbonImmutable::parse($checkOut));
            } catch (\Throwable) {
                $nights = null;
            }
        }

        $total = $currency === null ? null : self::decimalMinor($revision['amount'] ?? null, $currency);

        $days = null;
        foreach ($rooms as $room) {
            foreach (is_array($room['days'] ?? null) ? $room['days'] : [] as $price) {
                $minor = $currency === null ? null : self::decimalMinor($price, $currency);
                if ($minor !== null) {
                    $days = ($days ?? 0) + $minor;
                }
            }
        }

        $rate = null;
        $basis = null;
        if ($nights !== null && $nights > 0) {
            if ($days !== null) {
                $rate = (int) round($days / $nights, 0, PHP_ROUND_HALF_UP);
                $basis = 'nightly_prices';
            } elseif ($total !== null) {
                $rate = (int) round($total / $nights, 0, PHP_ROUND_HALF_UP);
                $basis = 'total';
            }
        }

        $commission = $currency === null ? null : self::decimalMinor($revision['ota_commission'] ?? null, $currency);

        return [
            'booking_id' => $str($revision, 'booking_id'),
            'revision_id' => $str($revision, 'id'),
            'ota_reservation_code' => $str($revision, 'ota_reservation_code'),
            'ota_name' => $str($revision, 'ota_name'),
            'status' => $str($revision, 'status'),
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'nights' => $nights,
            'guests' => $guests,
            'currency' => $currency,
            'total' => $total,
            'nightly_rate' => $rate,
            'nightly_basis' => $basis,
            'payout' => $total !== null && $commission !== null ? $total - $commission : null,
            'inserted_at' => $str($revision, 'inserted_at'),
            'message_thread_id' => $str($revision, 'message_thread_id'),
        ];
    }

    /**
     * A record that may still be wrapped the way Channex sends one
     * (`{data: {id, attributes}}` or `{id, attributes}`), flattened.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private static function unwrapRecord(array $record): array
    {
        if (is_array($record['data'] ?? null) && ! array_is_list($record['data'])) {
            $record = $record['data'];
        }

        if (is_array($record['attributes'] ?? null)) {
            return $record['attributes'] + array_intersect_key($record, array_flip(['id', 'type']));
        }

        return $record;
    }

    private static function decimalMinor(mixed $amount, string $currency): ?int
    {
        if (! is_string($amount) && ! is_int($amount) && ! is_float($amount)) {
            return null;
        }

        try {
            return Money::fromDecimal(is_float($amount) ? (string) $amount : $amount, $currency)->minorUnits;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A Channex timestamp, which is UTC and written without a zone.
     *
     * @param  array<string, mixed>  $row
     */
    private function timestamp(array $row, string $key): ?DateTimeImmutable
    {
        $value = $this->str($row, $key);

        if ($value === null) {
            return null;
        }

        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Guests' reviews, from each Channex property linked here.
     *
     * One read per property rather than one for the account, because the
     * Messages & Reviews app is installed per property: a property without it
     * answers 403 and is named in {@see $reviewIssues}, and the others still
     * come in. When every property answers 403 the read is reported as
     * unavailable rather than failed.
     *
     * Newest first, stopping once a page is wholly older than the last pull
     * less {@see REVIEW_LOOKBACK_DAYS}: a review already here is read again
     * for a month, so one Airbnb was hiding, or one answered on Airbnb
     * itself, is brought up to date.
     *
     * @return list<ChannelReviewPayload>
     */
    public function importReviews(ChannelAccount $account, ?DateTimeImmutable $since = null): array
    {
        $this->reviewsUnavailable = null;
        $this->reviewIssues = [];

        $client = $this->client($account);
        $cutoff = $since === null ? null : CarbonImmutable::instance($since)->subDays(self::REVIEW_LOOKBACK_DAYS);
        $properties = $this->linkedProperties($account);
        $missingApp = 0;
        $payloads = [];

        foreach ($properties as $propertyId => $name) {
            try {
                $rows = $this->reviewRows($client, $propertyId, $cutoff);
            } catch (ChannexRequestException $e) {
                if ($e->errorCode === 403) {
                    $missingApp++;
                    $this->reviewIssues[] = sprintf('%s: %s', $name, self::NO_REVIEWS_APP);

                    continue;
                }

                throw $e;
            }

            foreach ($rows as $row) {
                // The filter is Channex's; a row for another property is
                // read with that property instead, never twice.
                $rowProperty = $this->str($row, 'property_id');

                if ($rowProperty !== null && $rowProperty !== $propertyId) {
                    continue;
                }

                $payload = $this->review($row, $propertyId);

                if ($payload !== null) {
                    $payloads[$payload->externalReviewId] = $payload;
                }
            }
        }

        if ($properties !== [] && $missingApp === count($properties)) {
            $this->reviewsUnavailable = self::NO_REVIEWS_APP;
            $this->reviewIssues = [];
        }

        return array_values($payloads);
    }

    /**
     * Every review of one Channex property, read now: what a `review` webhook
     * for that property asks for when it names no single review.
     *
     * @return list<ChannelReviewPayload>
     *
     * @throws ChannexRequestException
     */
    public function reviewsForProperty(ChannelAccount $account, string $propertyId): array
    {
        $payloads = [];

        foreach ($this->reviewRows($this->client($account), $propertyId, null) as $row) {
            $payload = $this->review($row, $propertyId);

            if ($payload !== null && ($payload->externalPropertyId === null || $payload->externalPropertyId === $propertyId)) {
                $payloads[] = $payload;
            }
        }

        return $payloads;
    }

    /**
     * One review, read now: what a `review` webhook names.
     *
     * Null when Channex no longer has it.
     *
     * @throws ChannexRequestException
     */
    public function reviewById(ChannelAccount $account, string $reviewId): ?ChannelReviewPayload
    {
        try {
            $body = $this->client($account)->get('reviews/'.$reviewId);
        } catch (ChannexRequestException $e) {
            if ($e->errorCode === 404) {
                return null;
            }

            throw $e;
        }

        $data = $body['data'] ?? null;
        $row = is_array($data) ? (ChannexClient::records(['data' => [$data]])[0] ?? null) : null;

        return $row === null ? null : $this->review($row, $this->str($row, 'property_id'));
    }

    /**
     * Post the host's reply to a guest's review.
     *
     * The review is read first, and a reply is refused when Channex says one
     * is already there or that Airbnb is still hiding the review: a review is
     * answered once, and a hidden one has nothing public to answer yet. Only
     * then is `POST /reviews/:id/reply` sent, with Channex's documented body.
     */
    public function replyToReview(ChannelAccount $account, string $externalReviewId, string $reply): ChannelSyncResult
    {
        $client = $this->client($account);

        try {
            $current = $this->reviewById($account, $externalReviewId);
        } catch (ChannexRequestException $e) {
            return $this->reviewFailure($e);
        }

        if ($current === null) {
            return ChannelSyncResult::permanentFailure('review_missing', 'Channex no longer has this review, so the reply could not be posted.');
        }

        if ($current->isHidden) {
            return ChannelSyncResult::permanentFailure(
                'review_hidden',
                'Airbnb is keeping this review hidden until you have reviewed the guest. It can be answered once it is public.',
            );
        }

        if ($current->isReplied) {
            return ChannelSyncResult::permanentFailure(
                'already_replied',
                'This review already has a reply on the channel. A review is answered once.',
                array_filter(['reply' => $current->response]),
            );
        }

        try {
            $answer = $client->post('reviews/'.$externalReviewId.'/reply', ['reply' => ['reply' => $reply]]);
        } catch (ChannexRequestException $e) {
            return $this->reviewFailure($e);
        }

        $data = is_array($answer['data'] ?? null) ? $answer['data'] : [];
        $attributes = is_array($data['attributes'] ?? null) ? $data['attributes'] : [];

        return ChannelSyncResult::success($externalReviewId, array_filter([
            'reply' => is_string($attributes['reply'] ?? null) ? $attributes['reply'] : null,
        ]));
    }

    /**
     * Post the host's review of an Airbnb guest.
     *
     * The stay's review object is read first: Channex takes the host's review
     * against it, and only for Airbnb. Then `POST /reviews/:id/guest_review`
     * is sent with Channex's documented body, and only `success: true` counts
     * as posted.
     */
    public function postGuestReview(ChannelAccount $account, string $externalReviewId, ChannelGuestReview $review): ChannelSyncResult
    {
        try {
            $current = $this->reviewById($account, $externalReviewId);
        } catch (ChannexRequestException $e) {
            return $this->guestReviewFailure($e);
        }

        if ($current === null) {
            return ChannelSyncResult::permanentFailure(
                'review_missing',
                'Channex no longer has this stay\'s review, so your review of the guest could not be posted. Post it on Airbnb instead.',
            );
        }

        if ($current->ota !== 'airbnb') {
            return ChannelSyncResult::permanentFailure(
                'not_airbnb',
                'Channex takes a host\'s review of the guest for Airbnb stays only.',
            );
        }

        $scores = [];

        foreach ($review->scores as $category => $rating) {
            $scores[] = ['category' => $category, 'rating' => $rating];
        }

        $body = array_filter([
            'scores' => $scores,
            'public_review' => $review->publicReview,
            'private_review' => blank($review->privateNote) ? null : $review->privateNote,
            'is_reviewee_recommended' => $review->recommend,
            'tags' => [],
        ], static fn (mixed $value): bool => $value !== null);

        try {
            $answer = $this->client($account)->post('reviews/'.$externalReviewId.'/guest_review', ['review' => $body]);
        } catch (ChannexRequestException $e) {
            return $this->guestReviewFailure($e);
        }

        if (($answer['success'] ?? null) !== true) {
            return ChannelSyncResult::permanentFailure(
                'not_accepted',
                'Channex did not confirm the review was posted. Check Airbnb before trying again.',
            );
        }

        return ChannelSyncResult::success($externalReviewId);
    }

    private function guestReviewFailure(ChannexRequestException $e): ChannelSyncResult
    {
        return match (true) {
            $e->errorCode === 403 => ChannelSyncResult::permanentFailure('reviews_app_missing', self::NO_REVIEWS_APP),
            $e->errorCode === 404 => ChannelSyncResult::permanentFailure(
                'review_missing',
                'Channex no longer has this stay\'s review, so your review of the guest could not be posted. Post it on Airbnb instead.',
            ),
            default => $this->failure($e),
        };
    }

    /**
     * The Channex properties this connection's mappings are linked to, with a
     * name for each that an operator will recognise.
     *
     * @return array<string, string> Channex property id => name
     */
    private function linkedProperties(ChannelAccount $account): array
    {
        $properties = [];

        $mappings = $account->listings()
            ->where(fn ($query) => $query->whereNotNull('property_id')->orWhereNotNull('listing_id'))
            ->with('property')
            ->get();

        foreach ($mappings as $mapping) {
            $id = $mapping->metadata[self::META]['property_id'] ?? null;

            if (is_string($id) && $id !== '' && ! isset($properties[$id])) {
                $properties[$id] = $mapping->property?->name ?? $mapping->external_name ?? 'A Channex property';
            }
        }

        return $properties;
    }

    /**
     * One property's reviews, newest first, as far back as `$cutoff`.
     *
     * @return list<array<string, mixed>>
     *
     * @throws ChannexRequestException
     */
    private function reviewRows(ChannexClient $client, string $propertyId, ?CarbonImmutable $cutoff): array
    {
        $rows = [];
        $limit = 100;

        for ($page = 1; $page <= 100; $page++) {
            $body = $client->get('reviews', [
                'filter' => ['property_id' => $propertyId],
                'order' => ['received_at' => 'desc'],
                'pagination' => ['page' => $page, 'limit' => $limit],
            ]);

            $batch = ChannexClient::records($body);
            array_push($rows, ...$batch);

            $oldest = $batch === [] ? null : $this->timestamp($batch[array_key_last($batch)], 'received_at');
            $total = $body['meta']['total'] ?? null;

            if (count($batch) < $limit
                || (is_int($total) && count($rows) >= $total)
                || ($cutoff !== null && $oldest !== null && $oldest < $cutoff)) {
                break;
            }
        }

        return $rows;
    }

    /**
     * A Channex review as the platform reads one.
     *
     * Channex scores everything out of ten, whatever the OTA's own scale, and
     * names categories its own way (Airbnb's "cleanliness" is its "clean").
     * Both are kept as Channex gives them. `reply` counts only when
     * `is_replied` says it is public.
     *
     * @param  array<string, mixed>  $row
     */
    private function review(array $row, ?string $propertyId): ?ChannelReviewPayload
    {
        $id = $this->str($row, 'id');

        if ($id === null) {
            return null;
        }

        $scores = [];

        foreach (is_array($row['scores'] ?? null) ? $row['scores'] : [] as $key => $entry) {
            $category = is_array($entry) ? ($entry['category'] ?? $key) : $key;
            $value = is_array($entry) ? ($entry['score'] ?? $entry['rating'] ?? null) : $entry;

            if (is_string($category) && $category !== '' && is_numeric($value)) {
                $scores[$category] = (float) $value;
            }
        }

        // Airbnb's two halves, where Channex passes them through as such.
        $raw = is_array($row['raw_content'] ?? null) ? $row['raw_content'] : [];
        $public = $this->str($row, 'content') ?? $this->str($raw, 'public_review') ?? $this->str($raw, 'public');
        $private = $this->str($raw, 'private_feedback') ?? $this->str($raw, 'private_review') ?? $this->str($raw, 'private');
        $replied = ($row['is_replied'] ?? false) === true;
        $provider = $this->str($row, 'ota');

        return new ChannelReviewPayload(
            externalReviewId: $id,
            externalReservationId: $this->str($row, 'ota_reservation_id'),
            externalListingId: null,
            rating: $this->float($row, 'overall_score') ?? 0.0,
            ratingScale: 10.0,
            publicComment: $public === null ? null : trim($public),
            privateComment: $private === null ? null : trim($private),
            reviewerName: $this->str($row, 'guest_name') ?? $this->str($row, 'reviewer_name'),
            categoryRatings: $scores,
            submittedAt: $this->timestamp($row, 'received_at') ?? $this->timestamp($row, 'inserted_at'),
            response: $replied ? $this->str($row, 'reply') : null,
            ota: match (mb_strtolower((string) $provider)) {
                '' => null,
                'airbnb' => 'airbnb',
                'bookingcom', 'booking.com', 'booking' => 'booking.com',
                'expedia' => 'expedia',
                default => mb_strtolower((string) $provider),
            },
            externalPropertyId: $this->str($row, 'property_id') ?? $propertyId,
            isHidden: ($row['is_hidden'] ?? false) === true,
            isReplied: $replied,
            metadata: [
                // A review with no score is not a review scored zero.
                'has_score' => $this->float($row, 'overall_score') !== null,
            ] + array_filter([
                'booking_id' => $this->str($row, 'booking_id'),
                'channel_id' => $this->str($row, 'channel_id'),
                'tags' => is_array($row['tags'] ?? null) && $row['tags'] !== [] ? array_values($row['tags']) : null,
                'reply_deadline' => $this->str($row, 'expired_at'),
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    private function reviewFailure(ChannexRequestException $e): ChannelSyncResult
    {
        return match (true) {
            $e->errorCode === 403 => ChannelSyncResult::permanentFailure('reviews_app_missing', self::NO_REVIEWS_APP),
            $e->errorCode === 404 => ChannelSyncResult::permanentFailure(
                'review_missing',
                'Channex no longer has this review, so the reply could not be posted.',
            ),
            default => $this->failure($e),
        };
    }

    // ------------------------------------------------------------------

    /**
     * Send many mappings' entries in as few messages as fit, and say how each
     * mapping fared.
     *
     * Each mapping is checked on its own first, so one that cannot be
     * addressed is refused by name and the rest still go. The entries that
     * survive are posted together, split only where a single message would
     * pass Channex's 10mb ceiling — and then at whole mappings, never through
     * the middle of one, so a mapping's result is the result of one call.
     *
     * @template TUpdate of ChannelAvailabilityUpdate|ChannelRateUpdate
     *
     * @param  'room_type_id'|'rate_plan_id'  $addressedBy  the id Channex names in a rejection
     * @param  list<array{0: ChannelListing, 1: TUpdate}>  $updates
     * @param  callable(ChannelListing, TUpdate): (array{address: string, values: list<array<string, mixed>>, nights: int}|ChannelSyncResult)  $build
     * @return list<ChannelSyncResult>
     */
    private function sendBatch(string $path, string $addressedBy, array $updates, callable $build): array
    {
        $updates = array_values($updates);
        $results = [];
        $built = [];

        foreach ($updates as $index => [$listing, $update]) {
            $entry = $build($listing, $update);

            if ($entry instanceof ChannelSyncResult) {
                $results[$index] = $entry;
            } else {
                $built[$index] = $entry;
            }
        }

        // A JSON entry is under 200 bytes, so the default is a few megabytes
        // a message: well inside 10mb, and far more than any real property's
        // changes in a scheduler cycle.
        $limit = max(1, (int) config('pms.channels.channex.max_values_per_call', 20000));
        $chunks = [];
        $chunk = [];
        $size = 0;

        foreach ($built as $index => $entry) {
            if ($chunk !== [] && $size + count($entry['values']) > $limit) {
                $chunks[] = $chunk;
                $chunk = [];
                $size = 0;
            }

            $chunk[$index] = $entry;
            $size += count($entry['values']);
        }

        if ($chunk !== []) {
            $chunks[] = $chunk;
        }

        foreach ($chunks as $chunk) {
            $first = $updates[array_key_first($chunk)][0];

            $results = $this->write($first, $path, $addressedBy, $chunk) + $results;
        }

        ksort($results);

        return array_values($results);
    }

    /**
     * Post one ARI message and turn the answer into a result per mapping.
     *
     * A 200 that refused something names what it refused, by room type or
     * rate plan. Channex applies the rest — "our application process all
     * correct information and ignores the problem ones" — so the mappings it
     * did not name succeeded, and only the named ones fail. Failing the whole
     * property instead would mark every room type broken for one bad night,
     * and after a few runs stop sending any of them. A refusal that names
     * nobody fails everybody, because nothing says what landed.
     *
     * @param  'room_type_id'|'rate_plan_id'  $addressedBy
     * @param  array<int, array{address: string, values: list<array<string, mixed>>, nights: int}>  $chunk
     * @return array<int, ChannelSyncResult>
     */
    private function write(ChannelListing $listing, string $path, string $addressedBy, array $chunk): array
    {
        $account = $listing->account;

        if ($account === null) {
            return array_map(fn (): ChannelSyncResult => ChannelSyncResult::permanentFailure(
                'account_missing',
                'This mapping has no Channex connection behind it.',
            ), $chunk);
        }

        $body = ['values' => array_merge(...array_values(array_column($chunk, 'values')))];

        $summary = fn (array $entry): array => [
            'endpoint' => $path,
            'entries' => count($entry['values']),
            'nights' => $entry['nights'],
            // How many mappings shared the message, so a job that quotes a
            // task id another mapping also quotes is not a mystery.
            'mappings_in_call' => count($chunk),
        ];

        try {
            $answer = $this->client($account)->post($path, $body);
        } catch (ChannexRequestException $e) {
            $named = $e->warnings === [] ? null : $this->rejectionsBy($e->body, $addressedBy);

            if ($named === null) {
                return array_map(fn (): ChannelSyncResult => $this->failure($e), $chunk);
            }

            $taskId = ChannexClient::taskId($e->body);
            $results = [];

            foreach ($chunk as $index => $entry) {
                $refused = $named[$entry['address']] ?? [];

                $results[$index] = $refused === []
                    ? ChannelSyncResult::success($taskId, $summary($entry))
                    : ChannelSyncResult::permanentFailure(
                        '422',
                        sprintf(
                            'Channex accepted POST %s with %d rejection(s) for this mapping: %s',
                            $path,
                            count($refused),
                            implode('; ', array_slice($refused, 0, 5)),
                        ),
                        ['warnings' => $refused],
                    );
            }

            return $results;
        }

        // The id Channex gave the queued task. This is what their support team
        // asks for and what the certification form wants quoted, which is why
        // it is carried back rather than discarded.
        $taskId = ChannexClient::taskId($answer);

        return array_map(fn (array $entry): ChannelSyncResult => ChannelSyncResult::success($taskId, $summary($entry)), $chunk);
    }

    /**
     * The rejections in a 200, grouped by the id each one names.
     *
     * Null when any of them names nothing this message addressed by, which
     * means the rejection cannot be laid at one mapping's door.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, list<string>>|null
     */
    private function rejectionsBy(array $body, string $addressedBy): ?array
    {
        $warnings = $body['meta']['warnings'] ?? null;

        if (! is_array($warnings) || $warnings === []) {
            return null;
        }

        $named = [];

        foreach ($warnings as $warning) {
            $id = is_array($warning) ? ($warning[$addressedBy] ?? null) : null;

            if (! is_string($id) || $id === '') {
                return null;
            }

            $named[$id][] = ChannexClient::describeWarning($warning);
        }

        return $named;
    }

    /**
     * The three Channex identifiers a write needs, or the reason it cannot go.
     *
     * @return array{property_id: string, room_type_id: string, rate_plan_id: ?string, currency: ?string}|ChannelSyncResult
     */
    private function target(ChannelListing $listing, bool $needsRatePlan): array|ChannelSyncResult
    {
        $meta = is_array($listing->metadata[self::META] ?? null) ? $listing->metadata[self::META] : [];

        $roomTypeId = $listing->external_listing_id;
        $propertyId = $this->str($meta, 'property_id');
        $ratePlanId = $this->str($meta, 'rate_plan_id');
        $currency = $this->str($meta, 'currency');

        /*
         * The plans the room type had at the last import, where known.
         *
         * A chosen plan that is no longer among them was deleted or moved in
         * Channex, and sending to it would be refused inside a 200 on every
         * push from now on. And where the list is known, the currency checked
         * is the chosen plan's own rather than whatever was stored beside it.
         */
        $offered = is_array($meta['rate_plans'] ?? null) ? $meta['rate_plans'] : null;

        if ($needsRatePlan && $ratePlanId !== null && $offered !== null) {
            $chosen = collect($offered)->first(fn (mixed $plan): bool => is_array($plan) && ($plan['id'] ?? null) === $ratePlanId);

            if ($chosen === null) {
                return ChannelSyncResult::permanentFailure(
                    'rate_plan_missing',
                    'The chosen Channex rate plan is no longer on this room type. Choose another on the mapping.',
                );
            }

            $currency = $this->str($chosen, 'currency') ?? $currency;
        }

        $missing = [];

        if (! is_string($roomTypeId) || $roomTypeId === '') {
            $missing[] = 'a Channex room type';
        }

        if ($propertyId === null) {
            $missing[] = 'a Channex property';
        }

        if ($needsRatePlan && $ratePlanId === null) {
            $missing[] = 'a Channex rate plan';
        }

        if ($missing !== []) {
            // Named rather than sent and rejected: Channex answers 422 for an
            // unknown UUID, and an operator should not have to read a sync log
            // to find out which half of the mapping is missing.
            return ChannelSyncResult::permanentFailure(
                'mapping_incomplete',
                sprintf('This mapping is missing %s. Re-map the listing.', implode(' and ', $missing)),
            );
        }

        return [
            'property_id' => (string) $propertyId,
            'room_type_id' => (string) $roomTypeId,
            'rate_plan_id' => $ratePlanId,
            'currency' => $currency === null ? null : strtoupper($currency),
        ];
    }

    /**
     * Collapse a date-keyed map into runs of equal consecutive value.
     *
     * The reason this adapter sends one request instead of hundreds. A
     * 500-day calendar priced in four seasons becomes four entries; a calendar
     * where every night differs becomes 500, which is still one request.
     *
     * @param  array<string, int|bool|null>  $map
     * @return list<array{from: string, to: string, value: int|bool}>
     */
    private function runs(array $map): array
    {
        $dates = array_filter($map, fn ($value): bool => $value !== null);

        if ($dates === []) {
            return [];
        }

        ksort($dates);

        $runs = [];
        $from = null;
        $to = null;
        $value = null;

        foreach ($dates as $date => $current) {
            if ($from !== null && $current === $value && $this->isNextDay($to, (string) $date)) {
                $to = (string) $date;

                continue;
            }

            if ($from !== null) {
                $runs[] = ['from' => $from, 'to' => $to, 'value' => $value];
            }

            $from = (string) $date;
            $to = (string) $date;
            $value = $current;
        }

        if ($from !== null) {
            $runs[] = ['from' => $from, 'to' => $to, 'value' => $value];
        }

        return $runs;
    }

    /**
     * A single date where a run covers one night, a range where it covers
     * more. Channex accepts either and the shorter form is clearer in a log.
     *
     * @param  array{from: string, to: string, value: int|bool}  $run
     * @return array<string, string>
     */
    private function window(array $run): array
    {
        return $run['from'] === $run['to']
            ? ['date' => $run['from']]
            : ['date_from' => $run['from'], 'date_to' => $run['to']];
    }

    private function isNextDay(?string $previous, string $date): bool
    {
        if ($previous === null) {
            return false;
        }

        return CarbonImmutable::parse($previous)->addDay()->toDateString() === $date;
    }

    /**
     * One booking revision, or null when it cannot be read.
     *
     * @param  array<string, mixed>  $revision
     */
    private function reservation(array $revision): ?ChannelReservationPayload
    {
        $rooms = is_array($revision['rooms'] ?? null) ? $revision['rooms'] : [];
        $first = is_array($rooms[0] ?? null) ? $rooms[0] : [];

        // The OTA's own code is what the platform deduplicates on, so a
        // revision without one cannot be imported safely: a redelivery would
        // become a second booking.
        $reference = $this->str($revision, 'ota_reservation_code')
            ?? $this->str($revision, 'unique_id')
            ?? $this->str($revision, 'booking_id');

        $roomTypeId = $this->str($first, 'room_type_id');
        $arrival = $this->str($revision, 'arrival_date') ?? $this->str($first, 'checkin_date');
        $departure = $this->str($revision, 'departure_date') ?? $this->str($first, 'checkout_date');

        if ($reference === null || $roomTypeId === null || $arrival === null || $departure === null) {
            return null;
        }

        $currency = $this->str($revision, 'currency') ?? 'XXX';
        $customer = is_array($revision['customer'] ?? null) ? $revision['customer'] : [];
        $occupancy = is_array($revision['occupancy'] ?? null) ? $revision['occupancy'] : [];

        return new ChannelReservationPayload(
            externalReservationId: $reference,
            externalListingId: $roomTypeId,
            status: match ($this->str($revision, 'status')) {
                'cancelled' => 'cancelled',
                'modified' => 'modified',
                default => 'confirmed',
            },
            checkIn: new DateTimeImmutable($arrival),
            checkOut: new DateTimeImmutable($departure),
            currency: $currency,
            // Channex sends decimal strings ("200.00"). Converted through
            // Money so the currency's own exponent decides, rather than an
            // assumption that everything has two decimal places.
            totalAmount: $this->minorUnits($revision['amount'] ?? null, $currency),
            adults: $this->int($occupancy, 'adults') ?? 1,
            children: $this->int($occupancy, 'children') ?? 0,
            infants: $this->int($occupancy, 'infants') ?? 0,
            guestFirstName: $this->str($customer, 'name'),
            guestLastName: $this->str($customer, 'surname'),
            guestEmail: $this->str($customer, 'mail'),
            guestPhone: $this->str($customer, 'phone'),
            guestCountry: $this->str($customer, 'country'),
            guestLanguage: $this->str($customer, 'language'),
            confirmationCode: $this->str($revision, 'ota_reservation_code'),
            raw: $revision,
        );
    }

    /**
     * A rate plan's default nightly price, as Channex wrote it, where there is
     * one above zero.
     *
     * @param  array<string, mixed>  $plan
     */
    private function defaultRate(array $plan): ?string
    {
        $options = is_array($plan['options'] ?? null) ? $plan['options'] : [];
        $primary = collect($options)->first(fn (mixed $option): bool => is_array($option) && ($option['is_primary'] ?? false) === true)
            ?? ($options[0] ?? null);
        $rate = is_array($primary) ? ($primary['rate'] ?? null) : null;

        return is_string($rate) && is_numeric($rate) && (float) $rate > 0 ? $rate : null;
    }

    private function minorUnits(mixed $amount, string $currency): int
    {
        if (! is_string($amount) && ! is_int($amount) && ! is_float($amount)) {
            return 0;
        }

        try {
            return Money::fromDecimal(is_float($amount) ? (string) $amount : $amount, $currency)->minorUnits;
        } catch (\Throwable) {
            return 0;
        }
    }

    private function failure(ChannexRequestException $e): ChannelSyncResult
    {
        $data = $e->warnings === [] ? [] : ['warnings' => $e->warnings];

        return $e->retryable
            ? ChannelSyncResult::transientFailure((string) ($e->errorCode ?? 'channex_error'), $e->getMessage(), $data)
            : ChannelSyncResult::permanentFailure((string) ($e->errorCode ?? 'channex_error'), $e->getMessage(), $data);
    }

    /**
     * The header Habitat registers its Channex webhooks with, carrying the
     * connection's secret ({@see ChannexWebhooks}).
     */
    public const WEBHOOK_SECRET_HEADER = 'X-Habitat-Webhook-Secret';

    /**
     * A message from Channex that something changed, such as a new booking.
     *
     * Believed only with the secret header Habitat registered the webhook
     * with. It is a nudge, never the booking itself: Habitat reads the booking
     * from Channex's feed, so a message that comes twice, late or out of order
     * changes nothing.
     *
     * @param  array<string, string|list<string>>  $headers
     */
    public function parseWebhook(ChannelAccount $account, string $payload, array $headers): ?WebhookEnvelope
    {
        $expected = $account->webhook_secret;
        $sent = $this->headerValue($headers, self::WEBHOOK_SECRET_HEADER);

        if (! is_string($expected) || $expected === '' || $sent === null || ! hash_equals($expected, $sent)) {
            return null;
        }

        $body = json_decode($payload, true);
        $event = is_array($body) ? ($body['event'] ?? null) : null;

        if (! is_string($event) || $event === '') {
            return null;
        }

        $details = is_array($body['payload'] ?? null) ? $body['payload'] : [];
        $revision = $details['revision_id'] ?? null;

        try {
            $at = is_string($body['timestamp'] ?? null) ? new DateTimeImmutable($body['timestamp']) : null;
        } catch (\Exception) {
            $at = null;
        }

        return new WebhookEnvelope(
            type: $event,
            // A booking revision is one event; anything else is told apart by
            // its whole body, which a redelivery repeats exactly.
            providerEventId: is_string($revision) && $revision !== '' ? $event.':'.$revision : hash('sha256', $payload),
            data: $body,
            occurredAt: $at,
        );
    }

    private function client(ChannelAccount $account): ChannexClient
    {
        return new ChannexClient(self::apiKey($account), $account->credential('base_url'));
    }

    /**
     * The connection's Channex API key, under whichever name it was stored.
     *
     * The Channels screen stores every channel's secret as `access_token`,
     * which is Hostex's word for it; Channex calls it an API key. Read only as
     * `api_key`, a connection made in the product sent an empty key and was
     * answered 401 — so it could not be certified from the product, which is
     * the only way Channex certifies.
     */
    public static function apiKey(ChannelAccount $account): string
    {
        return (string) ($account->credential('api_key') ?? $account->credential('access_token') ?? '');
    }

    /**
     * Channex wraps every record as `{type, id, attributes, relationships}`.
     * Flattened in the client, parents included, so the readers above do not
     * each have to know that.
     *
     * @param  array<string, mixed>  $body
     * @return list<array<string, mixed>>
     */
    private function collection(array $body): array
    {
        return ChannexClient::records($body);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function str(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function float(array $row, string $key): ?float
    {
        $value = $row[$key] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function int(array $row, string $key): ?int
    {
        $value = $row[$key] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }
}
