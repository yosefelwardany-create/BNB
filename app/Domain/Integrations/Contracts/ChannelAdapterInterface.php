<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Contracts;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Integrations\DataObjects\ChannelAvailabilityUpdate;
use App\Domain\Integrations\DataObjects\ChannelListingPayload;
use App\Domain\Integrations\DataObjects\ChannelMessagePayload;
use App\Domain\Integrations\DataObjects\ChannelRateUpdate;
use App\Domain\Integrations\DataObjects\ChannelReservationPayload;
use App\Domain\Integrations\DataObjects\ChannelReviewPayload;
use App\Domain\Integrations\DataObjects\ChannelSyncResult;
use App\Domain\Integrations\DataObjects\WebhookEnvelope;

/**
 * The contract every distribution channel implements.
 *
 * The platform is always the source of truth for availability, pricing and
 * reservations; a channel is a projection of that truth plus a source of
 * inbound bookings. Adapters therefore translate, they do not decide.
 *
 * Not every channel supports every capability — an iCal feed has no pricing
 * and no messaging — so {@see capabilities()} declares what is available and
 * the synchronisation engine skips the rest rather than failing.
 */
interface ChannelAdapterInterface
{
    public const CAPABILITY_IMPORT_LISTINGS = 'import_listings';

    public const CAPABILITY_PUBLISH_LISTINGS = 'publish_listings';

    public const CAPABILITY_AVAILABILITY = 'availability';

    public const CAPABILITY_PRICING = 'pricing';

    public const CAPABILITY_RESTRICTIONS = 'restrictions';

    /**
     * The channel accepts an explicit stop-sell, separately from inventory.
     *
     * Distinct from CAPABILITY_AVAILABILITY because the two say different
     * things. Availability says how many units are left; a stop-sell says the
     * night is closed to sale whatever that count is. We have always expressed
     * a hand-closed night by sending zero units, which most channels read
     * correctly but which is not the same statement — and a channel that
     * distinguishes them expects the flag.
     *
     * Declared only by adapters whose API genuinely carries the flag. An
     * adapter that claims it and then silently folds it into an inventory
     * count would make a closed night look explicitly closed on a report when
     * it was only implicitly so.
     */
    public const CAPABILITY_STOP_SELL = 'stop_sell';

    public const CAPABILITY_IMPORT_RESERVATIONS = 'import_reservations';

    public const CAPABILITY_MODIFY_RESERVATIONS = 'modify_reservations';

    public const CAPABILITY_CANCEL_RESERVATIONS = 'cancel_reservations';

    /**
     * The channel relays a guest's own request to change a booking (Airbnb's
     * alteration request) and takes the host's accept or decline.
     *
     * Not CAPABILITY_MODIFY_RESERVATIONS: answering what the guest asked is
     * not changing the booking ourselves, and no channel here lets the host
     * start a change. Airbnb sends a host's change request to the guest from
     * Airbnb's own screens.
     */
    public const CAPABILITY_RESOLVE_ALTERATIONS = 'resolve_alterations';

    /** Answer an Airbnb inquiry: pre-approve the guest or send a special offer. */
    public const CAPABILITY_ANSWER_INQUIRIES = 'answer_inquiries';

    public const CAPABILITY_MESSAGING = 'messaging';

    /**
     * A reply into the channel's thread can carry photos and files.
     *
     * Separate from CAPABILITY_MESSAGING because words and files are
     * different promises: Hostex relays a reply's words and nothing here
     * sends it a file. An adapter that claims this implements
     * {@see CarriesMessageFiles}, which says which types it takes.
     */
    public const CAPABILITY_MESSAGE_ATTACHMENTS = 'message_attachments';

    public const CAPABILITY_REVIEWS = 'reviews';

    /**
     * The channel publishes a host's reply to a guest's review.
     *
     * Separate from CAPABILITY_REVIEWS because reading reviews and answering
     * them are different promises: Hostex hands reviews over and nothing here
     * posts a reply through it. A channel without this keeps a reply in
     * Habitat only, and the screen says so in the channel's name.
     */
    public const CAPABILITY_REVIEW_REPLIES = 'review_replies';

    /**
     * The channel posts the host's review of a guest (Airbnb, through
     * Channex). An adapter claiming it implements
     * {@see PostsGuestReviews}; one without it gets a copy-and-open-Airbnb
     * fallback, and the screen says why.
     */
    public const CAPABILITY_GUEST_REVIEWS = 'guest_reviews';

    public const CAPABILITY_WEBHOOKS = 'webhooks';

    /**
     * Registry key, e.g. "airbnb", "booking_com", "ical", "direct".
     */
    public function key(): string;

    public function displayName(): string;

    /**
     * Whether the adapter talks to a real external system. A simulated adapter
     * is always labelled as such in the interface.
     */
    public function isLive(): bool;

    /**
     * Why this adapter is not talking to the real thing, in words an operator
     * can act on.
     *
     * Null when the adapter is live. Never a technical excuse: "Airbnb's API
     * requires a signed partner agreement" tells somebody what to do next;
     * "not implemented" does not.
     */
    public function simulationReason(): ?string;

    /**
     * @return list<string>
     */
    public function capabilities(): array;

    public function supports(string $capability): bool;

    /**
     * Verify stored credentials are usable. Called when a connection is
     * created and periodically afterwards.
     */
    public function testConnection(ChannelAccount $account): ChannelSyncResult;

    /**
     * Discover listings that already exist on the channel so they can be
     * mapped to internal listings.
     *
     * @return list<ChannelListingPayload>
     */
    public function importListings(ChannelAccount $account): array;

    /**
     * Create or update the channel-side listing from ours.
     */
    public function publishListing(ChannelListing $listing, ChannelListingPayload $payload): ChannelSyncResult;

    /**
     * Push availability for a date range.
     */
    public function pushAvailability(ChannelListing $listing, ChannelAvailabilityUpdate $update): ChannelSyncResult;

    /**
     * Push nightly rates and stay restrictions.
     */
    public function pushRates(ChannelListing $listing, ChannelRateUpdate $update): ChannelSyncResult;

    /**
     * Pull reservations changed since a point in time.
     *
     * @return list<ChannelReservationPayload>
     */
    public function importReservations(ChannelAccount $account, ?\DateTimeImmutable $since = null): array;

    /**
     * Tell the channel about a reservation change we originated.
     */
    public function pushReservationChange(ChannelListing $listing, ChannelReservationPayload $payload): ChannelSyncResult;

    /**
     * Cancel a reservation on the channel.
     */
    public function cancelReservation(ChannelListing $listing, string $externalReservationId, ?string $reason = null): ChannelSyncResult;

    /**
     * Send a guest message through the channel's own thread.
     */
    public function sendMessage(ChannelListing $listing, ChannelMessagePayload $message): ChannelSyncResult;

    /**
     * Pull reviews left on the channel.
     *
     * @return list<ChannelReviewPayload>
     */
    public function importReviews(ChannelAccount $account, ?\DateTimeImmutable $since = null): array;

    /**
     * Publish the host's reply to a guest's review on the channel.
     *
     * Checked against CAPABILITY_REVIEW_REPLIES first. Success means the
     * channel accepted the reply; anything else is a failure with the
     * channel's reason, and the review is not marked answered.
     */
    public function replyToReview(ChannelAccount $account, string $externalReviewId, string $reply): ChannelSyncResult;

    /**
     * Authenticate and normalise an inbound webhook. Returning null means the
     * payload failed verification and must be ignored.
     *
     * @param  array<string, string|list<string>>  $headers
     */
    public function parseWebhook(ChannelAccount $account, string $payload, array $headers): ?WebhookEnvelope;
}
