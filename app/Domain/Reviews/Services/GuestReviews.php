<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Services;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Integrations\Contracts\ChannelAdapterInterface;
use App\Domain\Integrations\Contracts\PostsGuestReviews;
use App\Domain\Integrations\DataObjects\ChannelGuestReview;
use App\Domain\Integrations\DataObjects\ChannelSyncResult;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationAdjustments;
use App\Domain\Reviews\Exceptions\GuestReviewRefused;
use App\Domain\Reviews\Models\GuestReview;
use App\Domain\Reviews\Models\Review;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * The host's review of an Airbnb guest, from the guest's chat.
 *
 * ## Pending
 *
 * A guest is waiting for a review from us when their stay was booked on
 * Airbnb, they have left (the booking's departure, on the property's clock,
 * has passed), Airbnb's fourteen days to review them have not, and no host
 * review of them is known: none posted or marked posted here, no
 * host-to-guest review imported, and no review of theirs that Airbnb has
 * stopped hiding (Airbnb shows a guest's review inside the window only once
 * the host has reviewed them).
 *
 * Every check reads by an index: the booking is the conversation's own,
 * `guest_reviews.reservation_id` is unique and `reviews.reservation_id` is
 * indexed.
 *
 * ## Posting
 *
 * Only through Channex, which takes the host's review against the review
 * object it holds for the stay (`POST /reviews/:id/guest_review`), and only
 * after a person confirmed it. Never twice: one row per stay, a lock while it
 * is sent, and a conditional claim that only one request can win. It is
 * posted once Channex says so and not before. Where it cannot be posted
 * (Hostex, another channel, no review object from Channex yet) the reason is
 * given in words, and the screen offers to copy the review, open the stay on
 * Airbnb, and mark it posted by hand.
 */
final class GuestReviews
{
    /** Airbnb's window for reviewing a guest, from checkout. */
    public const WINDOW_DAYS = 14;

    /** A post still "posting" after this long lost its answer. */
    public const STALE_POSTING_MINUTES = 15;

    private const LOCK_SECONDS = 60;

    /** The stay on Airbnb's hosting pages, by its confirmation code. */
    public const AIRBNB_RESERVATION_URL = 'https://www.airbnb.com/hosting/reservations/details/';

    public const HOSTEX = 'Hostex does not let Habitat post your review of the guest to Airbnb. Copy it and post it on Airbnb.';

    public const NOT_THROUGH_CHANNEX = 'This booking did not come through Channex, so Habitat cannot post your review of the guest to Airbnb. Copy it and post it on Airbnb.';

    public const NO_CHANNEX_REVIEW = 'Channex has not sent this stay\'s review from Airbnb yet, and Channex only takes your review of the guest against it. Copy your review and post it on Airbnb, or come back later.';

    public const NOT_CONNECTED = 'The Channex connection for this booking is not connected, so the review cannot be posted from here. Reconnect it under Channels, or post it on Airbnb.';

    public const POSTING_NOW = 'This review is being posted now.';

    public const STALE = 'Habitat lost track of this review while posting it. Check the stay on Airbnb before trying again.';

    public function __construct(
        private readonly ChannelAdapterRegistry $adapters,
        private readonly AuditLogger $audit,
        private readonly AccessControl $access,
    ) {}

    /**
     * What the guest's chat shows while they wait for a review from us, or
     * null when they are not.
     *
     * @return array<string, mixed>|null
     */
    public function pendingFor(Conversation $conversation, ?User $viewer = null): ?array
    {
        $state = $this->stateFor($conversation, $viewer);

        return $state !== null && $state['pending'] ? $state : null;
    }

    /**
     * The review of this chat's guest as it stands: for an Airbnb stay inside
     * its review window, posted or not. Null for any other conversation.
     *
     * @return array<string, mixed>|null
     */
    public function stateFor(Conversation $conversation, ?User $viewer = null): ?array
    {
        $reservation = $this->stayOf($conversation);

        if ($reservation === null) {
            return null;
        }

        $now = CarbonImmutable::now();
        $departure = $reservation->departureMoment();
        $deadline = $departure->addDays(self::WINDOW_DAYS);
        $review = GuestReview::query()->where('reservation_id', $reservation->getKey())->first();
        $stale = $this->isStale($review, $now);
        $seenOnAirbnb = $this->reviewedOnChannel($reservation);
        $posted = $review?->isPosted() === true || $seenOnAirbnb;
        [, , $channelReviewId, $reason] = $this->route($reservation, $review);

        $status = match (true) {
            $review?->isPosted() === true => GuestReview::POSTED,
            $seenOnAirbnb => GuestReview::POSTED,
            $stale => GuestReview::FAILED,
            default => $review?->status,
        };

        if ($reason === null && $status === GuestReview::POSTING) {
            $reason = self::POSTING_NOW;
        }

        $code = ReservationAdjustments::airbnbCode($reservation);
        $property = $reservation->property;
        $guest = $conversation->guest;
        $guests = $reservation->guestCounts()['total'] ?? null;

        return [
            'reservation_id' => $reservation->getKey(),
            'conversation_id' => $conversation->getKey(),
            'pending' => ! $posted,
            'guest_name' => $guest?->first_name ?: ($guest?->display_name ?: null),
            'property_name' => $property?->displayName(),
            'check_in' => $reservation->check_in_date?->toDateString(),
            'check_out' => $reservation->check_out_date?->toDateString(),
            'nights' => $reservation->nights === null ? null : (int) $reservation->nights,
            'guests' => is_numeric($guests) ? (int) $guests : null,
            'checked_out_at' => $departure->toIso8601String(),
            'deadline' => $deadline->toIso8601String(),
            'days_left' => max(0, (int) ceil($now->diffInSeconds($deadline, false) / 86400)),
            'status' => $status,
            'posted_via' => $seenOnAirbnb && $review?->isPosted() !== true ? 'airbnb' : $review?->posted_via,
            'posted_at' => $review?->posted_at?->toIso8601String(),
            'error' => $stale ? self::STALE : ($status === GuestReview::FAILED ? $review?->error : null),
            'can_post' => $reason === null && ! $posted && $channelReviewId !== null,
            'reason' => $posted ? null : $reason,
            'may_post' => $viewer !== null && $this->access->allows($viewer, 'reviews.respond'),
            'confirmation_code' => $code,
            'airbnb_url' => $code === null ? null : self::AIRBNB_RESERVATION_URL.rawurlencode($code),
            'draft' => $review === null ? null : [
                'scores' => $this->scoresForScreen($review->scores),
                'public_review' => $review->public_review,
                'private_note' => $review->private_note,
                'recommend' => $review->recommend,
                'drafted_by_agent' => (bool) $review->drafted_by_agent,
            ],
        ];
    }

    /**
     * Keep what a person wrote, without posting it.
     *
     * @param  array{scores?: array<string, int|null>|null, public_review?: string|null, private_note?: string|null, recommend?: bool|null}  $input
     * @return array<string, mixed>
     */
    public function saveDraft(Conversation $conversation, array $input, User $by, bool $byAgent = false): array
    {
        $reservation = $this->reviewable($conversation);

        $this->withLock($reservation, function () use ($reservation, $conversation, $input, $by, $byAgent): void {
            $review = $this->rowFor($reservation, $conversation, $by);
            $this->refuseIfDone($review);

            $review->forceFill($this->fields($input) + [
                'conversation_id' => $conversation->getKey(),
                'drafted_by_agent' => $byAgent,
            ]);

            if ($review->status === GuestReview::FAILED || $this->isStale($review, CarbonImmutable::now())) {
                $review->status = GuestReview::DRAFT;
                $review->error = null;
            }

            $review->save();
        });

        return $this->stateFor($conversation->fresh(), $by) ?? [];
    }

    /**
     * Post the review to Airbnb through Channex. A person confirmed it.
     *
     * @param  array{scores: array<string, int>, public_review: string, private_note?: string|null, recommend: bool}  $input
     * @return array<string, mixed>
     */
    public function post(Conversation $conversation, array $input, User $by): array
    {
        $reservation = $this->reviewable($conversation);
        $existing = GuestReview::query()->where('reservation_id', $reservation->getKey())->first();
        [$account, $adapter, $channelReviewId, $reason] = $this->route($reservation, $existing);

        if ($reason !== null || $account === null || $adapter === null || $channelReviewId === null) {
            throw new GuestReviewRefused($reason ?? self::NO_CHANNEX_REVIEW);
        }

        $this->withLock($reservation, function () use ($reservation, $conversation, $input, $by, $account, $adapter, $channelReviewId): void {
            $review = $this->rowFor($reservation, $conversation, $by);
            $this->refuseIfDone($review);

            $review->forceFill($this->fields($input) + ['conversation_id' => $conversation->getKey()])->save();

            $staleBefore = CarbonImmutable::now()->subMinutes(self::STALE_POSTING_MINUTES);
            $claimed = GuestReview::query()
                ->whereKey($review->getKey())
                ->where(fn ($query) => $query->whereIn('status', [GuestReview::DRAFT, GuestReview::FAILED])
                    ->orWhere(fn ($query) => $query->where('status', GuestReview::POSTING)
                        ->where(fn ($query) => $query->whereNull('posting_started_at')->orWhere('posting_started_at', '<', $staleBefore))))
                ->update([
                    'status' => GuestReview::POSTING,
                    'posting_started_at' => now(),
                    'error' => null,
                    'channel_account_id' => $account->getKey(),
                    'channel_review_id' => $channelReviewId,
                    'updated_at' => now(),
                ]);

            if ($claimed !== 1) {
                throw new GuestReviewRefused('This review was posted, or is being posted, by somebody else just now.');
            }

            $review->refresh();

            try {
                $result = $adapter->postGuestReview($account, $channelReviewId, new ChannelGuestReview(
                    scores: $this->scoresOf($review->scores),
                    publicReview: (string) $review->public_review,
                    privateNote: $review->private_note,
                    recommend: (bool) $review->recommend,
                ));
            } catch (Throwable $e) {
                $result = ChannelSyncResult::transientFailure('guest_review_error', 'The review could not be posted: '.Str::limit($e->getMessage(), 300));
            }

            if ($result->successful) {
                $review->forceFill([
                    'status' => GuestReview::POSTED,
                    'posted_via' => GuestReview::VIA_CHANNEX,
                    'posted_by_id' => $by->getKey(),
                    'posted_at' => now(),
                    'error' => null,
                ])->save();

                $this->audit->record(
                    action: 'guest_review.posted',
                    subject: $review,
                    description: sprintf('Posted a review of the guest to Airbnb for a stay at %s.', $reservation->property?->name ?? 'a property'),
                );

                return;
            }

            $message = (string) ($result->errorMessage ?? 'Channex did not accept the review.');

            if ($result->retryable) {
                $message .= ' Check the stay on Airbnb before trying again.';
            }

            $review->forceFill(['status' => GuestReview::FAILED, 'error' => Str::limit($message, 495)])->save();

            $this->audit->record(
                action: 'guest_review.failed',
                subject: $review,
                description: 'A review of the guest was not posted to Airbnb.',
                context: ['code' => $result->errorCode],
            );
        });

        return $this->stateFor($conversation->fresh(), $by) ?? [];
    }

    /**
     * A person posted the review on Airbnb themselves: the card goes away.
     *
     * @param  array{scores?: array<string, int|null>|null, public_review?: string|null, private_note?: string|null, recommend?: bool|null}  $input
     * @return array<string, mixed>
     */
    public function markPostedByHand(Conversation $conversation, array $input, User $by): array
    {
        $reservation = $this->reviewable($conversation);

        $this->withLock($reservation, function () use ($reservation, $conversation, $input, $by): void {
            $review = $this->rowFor($reservation, $conversation, $by);
            $this->refuseIfDone($review);

            $review->forceFill($this->fields($input) + [
                'conversation_id' => $conversation->getKey(),
                'status' => GuestReview::POSTED,
                'posted_via' => GuestReview::VIA_HAND,
                'posted_by_id' => $by->getKey(),
                'posted_at' => now(),
                'error' => null,
            ])->save();

            $this->audit->record(
                action: 'guest_review.marked_posted',
                subject: $review,
                description: sprintf('Marked the review of the guest as posted on Airbnb by hand, for a stay at %s.', $reservation->property?->name ?? 'a property'),
            );
        });

        return $this->stateFor($conversation->fresh(), $by) ?? [];
    }

    /**
     * The stay this conversation is about, when it is an Airbnb stay inside
     * its review window. Departure and deadline are the property's clock.
     */
    public function stayOf(Conversation $conversation): ?Reservation
    {
        if ($conversation->participant_type !== 'guest' || $conversation->reservation_id === null) {
            return null;
        }

        $conversation->loadMissing(['reservation.property', 'guest']);
        $reservation = $conversation->reservation;

        if ($reservation === null || $reservation->property === null || $reservation->check_out_date === null) {
            return null;
        }

        if (! in_array($reservation->status, [ReservationStatus::Confirmed, ReservationStatus::CheckedIn, ReservationStatus::CheckedOut], true)) {
            return null;
        }

        if ($reservation->bookingChannel() !== 'airbnb') {
            return null;
        }

        $now = CarbonImmutable::now();
        $departure = $reservation->departureMoment();

        if ($departure->greaterThan($now) || ! $departure->addDays(self::WINDOW_DAYS)->greaterThan($now)) {
            return null;
        }

        return $reservation;
    }

    /**
     * The channel connection, adapter and Channex review id a review of this
     * stay would be posted through, or the reason it cannot be.
     *
     * @return array{0: ?ChannelAccount, 1: (ChannelAdapterInterface&PostsGuestReviews)|null, 2: ?string, 3: ?string}
     */
    private function route(Reservation $reservation, ?GuestReview $review): array
    {
        if ($reservation->source === 'hostex') {
            return [null, null, null, self::HOSTEX];
        }

        if ($reservation->source !== 'channex') {
            return [null, null, null, self::NOT_THROUGH_CHANNEX];
        }

        $account = $reservation->channelAccount;

        if ($account === null || ! $this->adapters->has((string) $account->channel)) {
            return [null, null, null, self::NOT_THROUGH_CHANNEX];
        }

        $adapter = $this->adapters->make((string) $account->channel);

        if (! $adapter instanceof PostsGuestReviews || ! $adapter->supports(ChannelAdapterInterface::CAPABILITY_GUEST_REVIEWS)) {
            return [null, null, null, sprintf(
                '%s does not take a host\'s review of the guest from Habitat. Copy it and post it on Airbnb.',
                $adapter->displayName(),
            )];
        }

        if (! $account->isConnected()) {
            return [$account, null, null, self::NOT_CONNECTED];
        }

        $reviewId = $review?->channel_review_id ?? Review::query()
            ->where('reservation_id', $reservation->getKey())
            ->where('channel_account_id', $account->getKey())
            ->where('direction', Review::GUEST_TO_HOST)
            ->where('ota', 'airbnb')
            ->whereNotNull('external_id')
            ->latest('submitted_at')
            ->value('external_id');

        if (! is_string($reviewId) || $reviewId === '') {
            return [$account, $adapter, null, self::NO_CHANNEX_REVIEW];
        }

        return [$account, $adapter, $reviewId, null];
    }

    /**
     * Whether the host's review of this stay is already on Airbnb, as far as
     * anything imported says: a host-to-guest review, or the guest's own
     * review which Airbnb no longer hides.
     */
    private function reviewedOnChannel(Reservation $reservation): bool
    {
        return Review::query()
            ->where('reservation_id', $reservation->getKey())
            ->where(fn ($query) => $query->where('direction', Review::HOST_TO_GUEST)
                ->orWhere(fn ($query) => $query->where('direction', Review::GUEST_TO_HOST)
                    ->where('source', 'channex')
                    ->where('ota', 'airbnb')
                    ->where('hidden_on_channel', false)))
            ->exists();
    }

    private function reviewable(Conversation $conversation): Reservation
    {
        $reservation = $this->stayOf($conversation);

        if ($reservation === null) {
            throw new GuestReviewRefused('This guest\'s stay is not waiting for a review on Airbnb: it was not booked on Airbnb, has not ended, or its 14 days to review have passed.');
        }

        if ($this->reviewedOnChannel($reservation)) {
            throw new GuestReviewRefused('Airbnb already shows a review of this guest from you.');
        }

        return $reservation;
    }

    private function refuseIfDone(GuestReview $review): void
    {
        if ($review->isPosted()) {
            throw new GuestReviewRefused('This review of the guest is already posted. A guest is reviewed once.');
        }

        if ($review->status === GuestReview::POSTING && ! $this->isStale($review, CarbonImmutable::now())) {
            throw new GuestReviewRefused(self::POSTING_NOW);
        }
    }

    private function isStale(?GuestReview $review, CarbonImmutable $now): bool
    {
        return $review?->status === GuestReview::POSTING
            && ($review->posting_started_at === null
                || $review->posting_started_at->lessThan($now->subMinutes(self::STALE_POSTING_MINUTES)));
    }

    /**
     * The one row for this stay, made the first time anything is saved.
     */
    private function rowFor(Reservation $reservation, Conversation $conversation, User $by): GuestReview
    {
        $existing = GuestReview::query()->where('reservation_id', $reservation->getKey())->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return GuestReview::query()->create([
                'organization_id' => $reservation->organization_id,
                'property_id' => $reservation->property_id,
                'reservation_id' => $reservation->getKey(),
                'conversation_id' => $conversation->getKey(),
                'channel_account_id' => $reservation->source === 'channex' ? $reservation->channel_account_id : null,
                'status' => GuestReview::DRAFT,
                'created_by_id' => $by->getKey(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return GuestReview::query()->where('reservation_id', $reservation->getKey())->firstOrFail();
        }
    }

    /**
     * @param  callable(): void  $work
     */
    private function withLock(Reservation $reservation, callable $work): void
    {
        $lock = Cache::lock('guest-review:'.$reservation->getKey(), self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw new GuestReviewRefused(self::POSTING_NOW);
        }

        try {
            $work();
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function fields(array $input): array
    {
        $fields = [];

        if (array_key_exists('scores', $input)) {
            $fields['scores'] = is_array($input['scores']) ? $this->scoresOf($input['scores']) : null;
        }

        foreach (['public_review', 'private_note'] as $key) {
            if (array_key_exists($key, $input)) {
                $value = is_string($input[$key]) ? trim($input[$key]) : null;
                $fields[$key] = $value === '' ? null : $value;
            }
        }

        if (array_key_exists('recommend', $input)) {
            $fields['recommend'] = is_bool($input['recommend']) ? $input['recommend'] : null;
        }

        return $fields;
    }

    /**
     * Airbnb's three scores, each 1 to 5, in Airbnb's order.
     *
     * @param  array<string, mixed>|null  $scores
     * @return array<string, int>
     */
    private function scoresOf(?array $scores): array
    {
        $out = [];

        foreach (GuestReview::SCORE_CATEGORIES as $category) {
            $value = $scores[$category] ?? null;

            if (is_numeric($value) && (int) $value >= 1 && (int) $value <= 5) {
                $out[$category] = (int) $value;
            }
        }

        return $out;
    }

    /**
     * Each of the three scores, or null where none was given.
     *
     * @param  array<string, mixed>|null  $scores
     * @return array<string, int|null>
     */
    private function scoresForScreen(?array $scores): array
    {
        $given = $this->scoresOf($scores);

        return array_map(static fn (string $category): ?int => $given[$category] ?? null, array_combine(GuestReview::SCORE_CATEGORIES, GuestReview::SCORE_CATEGORIES));
    }
}
