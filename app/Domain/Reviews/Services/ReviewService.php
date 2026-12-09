<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Services;

use App\Domain\Agents\Models\AgentAction;
use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Integrations\Contracts\ChannelAdapterInterface;
use App\Domain\Integrations\DataObjects\ChannelSyncResult;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reviews\Exceptions\ReviewReplyRefused;
use App\Domain\Reviews\Models\Review;
use App\Domain\Users\Models\User;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reviews in, responses out.
 *
 * Importing is idempotent on the channel's own identifier, because channels
 * redeliver and a review that appeared twice would halve an average rating for
 * no reason.
 *
 * The review body is never edited here. It is what the guest said; the public
 * copy on the channel is the authority, and a local edit would only make the
 * two disagree while looking authoritative. Only the response is the
 * operator's.
 *
 * A response to a review that came from a channel is posted to that channel,
 * and recorded as the response only once the channel has accepted it. One
 * whose channel takes no replies is kept here, and marked as kept here only.
 */
class ReviewService
{
    /**
     * How long a post may stay "posting" before an import that finds no reply
     * on the channel may call it failed. Longer than any request to a
     * channel takes.
     */
    private const STALE_POSTING_MINUTES = 15;

    public function __construct(
        private readonly TenantContext $tenancy,
        private readonly AuditLogger $audit,
        private readonly ChannelAdapterRegistry $adapters,
    ) {}

    /**
     * Record a review that arrived from a channel.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function import(array $attributes): Review
    {
        try {
            return $this->importOnce($attributes);
        } catch (UniqueConstraintViolationException) {
            // Imported by a webhook and the hourly pull at the same moment:
            // the other one created it, so this one refreshes it.
            return $this->importOnce($attributes);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function importOnce(array $attributes): Review
    {
        $organization = $this->tenancy->organizationOrFail();

        return DB::transaction(function () use ($attributes, $organization): Review {
            $existing = isset($attributes['external_id'])
                ? Review::query()
                    ->where('source', $attributes['source'] ?? 'direct')
                    ->where('external_id', $attributes['external_id'])
                    ->first()
                : null;

            // Already here. A channel redelivering a review must not halve the
            // property's average by counting it twice.
            if ($existing !== null) {
                return $this->refresh($existing, $attributes);
            }

            $review = new Review;

            // `reservation` is a model this method consumes itself, not a
            // column. Models here are unguarded, so filling it blindly would
            // try to write the whole reservation into a `reservation` column
            // and fail — which is exactly what happened the first time a
            // caller used the argument this method documents.
            $review->fill(collect($attributes)->except(['reservation', 'channel_reply'])->all());
            $review->organization_id = $organization->getKey();
            $review->submitted_at ??= now();

            $this->attachStay($review, $attributes['reservation'] ?? null);

            if (array_key_exists('channel_reply', $attributes)) {
                $this->takeChannelReply($review, $attributes['channel_reply']);
            }

            $review->save();

            return $review;
        });
    }

    /**
     * Reply to a guest.
     *
     * The response is ours to write; the review is not. Where the review came
     * from a channel that publishes replies, the reply is posted there first
     * and becomes the response only once the channel accepts it. A refusal is
     * kept on the review with the channel's reason (`reply_status` failed),
     * and it may be tried again.
     *
     * A review is answered on a channel once. A second reply, a reply to a
     * review Airbnb is still hiding, and a reply while another is being
     * posted are refused before anything is sent ({@see ReviewReplyRefused}).
     * The posting claim is a single conditional update, so two people — or a
     * person and the bot — pressing at the same moment send one reply.
     *
     * A channel that takes no replies keeps the old behaviour: the response
     * is saved here, may be corrected, and is marked as saved here only.
     */
    public function respond(Review $review, string $response, ?User $by = null, bool $byBot = false): Review
    {
        $by ??= auth()->user() instanceof User ? auth()->user() : null;
        $review->refresh();

        if ($review->hidden_on_channel) {
            throw new ReviewReplyRefused(sprintf(
                '%s is keeping this review hidden until you have reviewed the guest. It can be answered once it is public.',
                $review->channelLabel() ?? 'The channel',
            ));
        }

        if ($review->reply_status === Review::REPLY_POSTED) {
            throw new ReviewReplyRefused(sprintf(
                'This review already has a reply on %s. A review is answered once, and the reply there cannot be changed from here.',
                $review->channelLabel() ?? 'the channel',
            ));
        }

        if ($review->reply_status === Review::REPLY_POSTING) {
            throw new ReviewReplyRefused('A reply to this review is being posted now.');
        }

        $target = $this->replyTarget($review);

        if ($target === null) {
            return $this->keepHere($review, $response, $by);
        }

        [$account, $adapter] = $target;

        if (! $account->isConnected()) {
            throw new ReviewReplyRefused(sprintf(
                'The %s connection is not connected, so the reply cannot be posted. Reconnect it under Channels and try again.',
                $adapter->displayName(),
            ));
        }

        $claimed = Review::query()
            ->whereKey($review->getKey())
            ->where('hidden_on_channel', false)
            ->where(fn ($query) => $query->whereNull('reply_status')
                ->orWhereIn('reply_status', [Review::REPLY_FAILED, Review::REPLY_LOCAL]))
            ->update(['reply_status' => Review::REPLY_POSTING, 'reply_error' => null, 'updated_at' => now()]);

        if ($claimed !== 1) {
            throw new ReviewReplyRefused('This review was answered, or is being answered, by somebody else just now.');
        }

        try {
            $result = $adapter->replyToReview($account, (string) $review->external_id, $response);
        } catch (Throwable $e) {
            $result = ChannelSyncResult::transientFailure('reply_error', 'The reply could not be posted: '.Str::limit($e->getMessage(), 300));
        }

        $review->refresh();

        if ($result->successful) {
            $previous = $review->response;

            $review->forceFill([
                'response' => $response,
                'responded_at' => now(),
                'responded_by_id' => $by?->getKey(),
                'status' => $review->status === Review::HIDDEN ? Review::HIDDEN : Review::RESPONDED,
                'reply_status' => Review::REPLY_POSTED,
                'reply_error' => null,
                'reply_posted_at' => now(),
                'metadata' => array_merge($review->metadata ?? [], ['reply_posted_by' => $byBot ? 'bot' : 'person']),
            ])->save();

            $this->closeDraft($review);

            $this->audit->record(
                action: 'review.reply_posted',
                subject: $review,
                description: sprintf(
                    'Posted a reply on %s to a review of %s%s.',
                    $review->channelLabel() ?? 'the channel',
                    $review->property?->name ?? 'a property',
                    $byBot ? ', written by the bot' : '',
                ),
                context: array_filter(['previous_local_response' => $previous]),
            );

            return $review->fresh();
        }

        $this->recordRefusal($review, $result);

        return $review->fresh();
    }

    /**
     * Whether a reply to this review would be posted to its channel.
     */
    public function postsToChannel(Review $review): bool
    {
        return $this->replyTarget($review) !== null;
    }

    /**
     * Suppress a review in our own interface.
     *
     * Deliberately named for what it does. It changes nothing on the channel,
     * where the review remains public, and pretending otherwise would let an
     * operator believe they had removed something they had not.
     */
    public function hide(Review $review, string $reason): Review
    {
        $review->forceFill([
            'status' => Review::HIDDEN,
            'metadata' => array_merge($review->metadata ?? [], [
                'hidden_reason' => $reason,
                'hidden_by' => auth()->id(),
                'hidden_at' => now()->toIso8601String(),
            ]),
        ])->save();

        $this->audit->record(
            action: 'review.hidden',
            subject: $review,
            description: 'Hidden from internal views. The review is unchanged on the channel.',
            context: ['reason' => $reason],
        );

        return $review->fresh();
    }

    public function unhide(Review $review): Review
    {
        $review->forceFill([
            'status' => $review->hasResponse() ? Review::RESPONDED : Review::PUBLISHED,
        ])->save();

        return $review->fresh();
    }

    /**
     * Rating summary for a property or the whole portfolio.
     *
     * Averaged on the normalised percentage, never on the raw score: a 9 from
     * a channel that rates out of 10 and a 9 from one that rates out of 5 are
     * not the same review, and averaging them raw produces a number that means
     * nothing.
     *
     * @return array<string, mixed>
     */
    public function summary(?string $propertyId = null, ?CarbonImmutable $since = null, ?array $propertyIds = null): array
    {
        $query = Review::query()->fromGuests()->visible();

        if ($propertyId !== null) {
            $query->where('property_id', $propertyId);
        }

        if ($propertyIds !== null) {
            $query->whereIn('property_id', $propertyIds);
        }

        if ($since !== null) {
            $query->where('submitted_at', '>=', $since);
        }

        $row = (clone $query)
            ->selectRaw(
                'count(*) as total, '
                .'avg(rating_percent) as average_percent, '
                .'count(*) filter (where rating_percent < 70) as negative, '
                .'count(*) filter (where response is not null) as responded'
            )
            ->first();

        $total = (int) ($row->total ?? 0);
        $responded = (int) ($row->responded ?? 0);

        return [
            'reviews' => $total,
            // Reported on a 0-100 scale because that is the only scale the
            // sources have in common. A five-star equivalent is offered
            // alongside for display, derived rather than stored.
            'average_percent' => $row->average_percent === null
                ? null
                : round((float) $row->average_percent, 1),
            'average_out_of_five' => $row->average_percent === null
                ? null
                : round((float) $row->average_percent / 20, 2),
            'negative' => (int) ($row->negative ?? 0),
            'responded' => $responded,
            'response_rate' => $total > 0 ? round($responded / $total * 100, 1) : 0.0,
            'awaiting_response' => (clone $query)->whereNull('response')->count(),
        ];
    }

    /**
     * How the score has moved: each of the last twelve months, and the last
     * ninety days against the ninety before.
     *
     * Months with no reviews are listed with a null average rather than
     * left out, so a chart of them has the gaps where the gaps are. On the
     * same normalised scale as {@see summary()}, with a five-point equivalent.
     *
     * @param  list<string>|null  $propertyIds  null for every property
     * @return array{months: list<array{month: string, reviews: int, average_out_of_five: float|null}>, recent_out_of_five: float|null, previous_out_of_five: float|null, change_out_of_five: float|null}
     */
    public function trend(?array $propertyIds = null): array
    {
        $base = Review::query()->fromGuests()->visible()->whereNotNull('submitted_at');

        if ($propertyIds !== null) {
            $base->whereIn('property_id', $propertyIds);
        }

        $start = CarbonImmutable::now('UTC')->startOfMonth()->subMonths(11);

        $rows = (clone $base)
            ->where('submitted_at', '>=', $start)
            ->selectRaw("to_char(date_trunc('month', submitted_at at time zone 'UTC'), 'YYYY-MM') as month, count(*) as total, avg(rating_percent) as average_percent")
            ->groupByRaw('1')
            ->get()
            ->keyBy('month');

        $months = [];

        for ($i = 0; $i < 12; $i++) {
            $key = $start->addMonths($i)->format('Y-m');
            $row = $rows->get($key);

            $months[] = [
                'month' => $key,
                'reviews' => (int) ($row->total ?? 0),
                'average_out_of_five' => $row === null || $row->average_percent === null ? null : round((float) $row->average_percent / 20, 2),
            ];
        }

        $now = CarbonImmutable::now();
        $average = function (CarbonImmutable $from, CarbonImmutable $to) use ($base): ?float {
            $value = (clone $base)->where('submitted_at', '>=', $from)->where('submitted_at', '<', $to)->avg('rating_percent');

            return $value === null ? null : round((float) $value / 20, 2);
        };

        $recent = $average($now->subDays(90), $now->addMinute());
        $previous = $average($now->subDays(180), $now->subDays(90));

        return [
            'months' => $months,
            'recent_out_of_five' => $recent,
            'previous_out_of_five' => $previous,
            'change_out_of_five' => $recent === null || $previous === null ? null : round($recent - $previous, 2),
        ];
    }

    /**
     * Update a review we already hold from a fresh copy.
     *
     * Channels do amend reviews — a guest edits theirs, a moderator removes a
     * line — so the imported copy is refreshed rather than ignored. The
     * response is never touched, because it is not theirs.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function refresh(Review $review, array $attributes): Review
    {
        $wasHidden = $review->hidden_on_channel;

        $review->fill(collect($attributes)
            ->only([
                'rating', 'rating_scale', 'rating_value', 'category_ratings', 'title',
                'public_comment', 'private_comment', 'external_url', 'submitted_at',
                'ota', 'hidden_on_channel', 'channel_account_id',
            ])
            ->all());

        if (isset($attributes['metadata']) && is_array($attributes['metadata'])) {
            $review->metadata = array_merge($review->metadata ?? [], $attributes['metadata']);
        }

        // Placed now where it could not be before: the booking arrived after
        // the review did.
        if ($review->reservation_id === null && ($attributes['reservation'] ?? null) instanceof Reservation) {
            $this->attachStay($review, $attributes['reservation']);
        }

        if (array_key_exists('channel_reply', $attributes)) {
            $this->takeChannelReply($review, $attributes['channel_reply']);
        }

        $review->save();

        $fresh = $review->fresh();
        $fresh->becameVisible = $wasHidden && ! $fresh->hidden_on_channel;

        return $fresh;
    }

    /**
     * What the channel says about a reply, from a fresh copy of the review.
     *
     * A string is a reply the channel shows publicly — posted from here, or
     * typed on the channel itself — and it is the response from now on,
     * because it is what guests read. Null is "no reply there": a post that
     * stopped without an answer long ago is then known not to have landed,
     * and may be tried again.
     */
    private function takeChannelReply(Review $review, mixed $reply): void
    {
        if (is_string($reply) && trim($reply) !== '') {
            if ($review->reply_status !== Review::REPLY_POSTED || $review->response !== $reply) {
                $review->forceFill([
                    'response' => $reply,
                    'responded_at' => $review->responded_at ?? now(),
                    'status' => $review->status === Review::HIDDEN ? Review::HIDDEN : Review::RESPONDED,
                    'reply_status' => Review::REPLY_POSTED,
                    'reply_error' => null,
                    'reply_posted_at' => $review->reply_posted_at ?? now(),
                ]);
            }

            return;
        }

        if ($review->reply_status === Review::REPLY_POSTING
            && $review->updated_at !== null
            && $review->updated_at->lt(now()->subMinutes(self::STALE_POSTING_MINUTES))) {
            $review->forceFill([
                'reply_status' => Review::REPLY_FAILED,
                'reply_error' => 'The last attempt stopped before the channel answered, and the channel shows no reply. It can be posted again.',
            ]);
        }
    }

    /**
     * The connection and adapter a reply to this review is posted through,
     * or null when it is kept here: a review typed in by hand, or one from a
     * channel that takes no replies.
     *
     * @return array{0: ChannelAccount, 1: ChannelAdapterInterface}|null
     */
    private function replyTarget(Review $review): ?array
    {
        if ($review->channel_account_id === null || blank($review->external_id)) {
            return null;
        }

        $account = $review->channelAccount;

        if ($account === null || ! $this->adapters->has((string) $account->channel)) {
            return null;
        }

        $adapter = $this->adapters->make((string) $account->channel);

        return $adapter->supports(ChannelAdapterInterface::CAPABILITY_REVIEW_REPLIES) ? [$account, $adapter] : null;
    }

    /**
     * The response, saved here only. Rewriting one is allowed — a hasty reply
     * is better fixed than left — and the audit log keeps both.
     */
    private function keepHere(Review $review, string $response, ?User $by): Review
    {
        $previous = $review->response;

        $review->forceFill([
            'response' => $response,
            'responded_at' => now(),
            'responded_by_id' => $by?->getKey(),
            'status' => $review->status === Review::HIDDEN
                ? Review::HIDDEN
                : Review::RESPONDED,
            // Said, for a review from a channel: the guest will not see it
            // there, and the screen names the channel.
            'reply_status' => $review->channelLabel() === null ? null : Review::REPLY_LOCAL,
            'reply_error' => null,
        ])->save();

        $this->closeDraft($review);

        $this->audit->record(
            action: $previous === null ? 'review.responded' : 'review.response_edited',
            subject: $review,
            description: sprintf('Responded to a review of %s.', $review->property?->name ?? 'a property'),
            context: array_filter(['previous_response' => $previous]),
        );

        return $review->fresh();
    }

    /**
     * A bot draft still waiting for this review is closed once a reply is
     * written by hand, so nobody approves a second reply to it later. A draft
     * being approved is no longer waiting, and is not touched.
     */
    private function closeDraft(Review $review): void
    {
        if ($review->reply_action_id === null) {
            return;
        }

        AgentAction::query()->whereKey($review->reply_action_id)
            ->where('status', AgentAction::STATUS_PROPOSED)
            ->update([
                'status' => AgentAction::STATUS_REJECTED,
                'outcome' => 'Answered by hand instead.',
                'decided_at' => now(),
            ]);
    }

    /**
     * The channel said no. Kept with its reason; where the reason is news
     * about the review itself — Airbnb is hiding it, or a reply is already
     * there — the review is brought up to date with that too.
     */
    private function recordRefusal(Review $review, ChannelSyncResult $result): void
    {
        $code = $result->errorCode ?? null;
        $reason = Str::limit((string) ($result->errorMessage ?? 'The channel did not accept the reply.'), 490);

        $review->forceFill(match ($code) {
            'review_hidden' => ['hidden_on_channel' => true, 'reply_status' => null, 'reply_error' => $reason],
            'already_replied' => ['reply_status' => Review::REPLY_FAILED, 'reply_error' => $reason],
            default => ['reply_status' => Review::REPLY_FAILED, 'reply_error' => $reason],
        });

        if ($code === 'already_replied' && is_string($result->data['reply'] ?? null)) {
            $this->takeChannelReply($review, $result->data['reply']);
        }

        $review->save();

        $this->audit->record(
            action: 'review.reply_failed',
            subject: $review,
            description: sprintf('The reply to a review of %s was not posted: %s', $review->property?->name ?? 'a property', $reason),
        );
    }

    private function attachStay(Review $review, ?Reservation $reservation): void
    {
        if ($reservation === null) {
            return;
        }

        $review->reservation_id = $reservation->getKey();
        $review->property_id ??= $reservation->property_id;
        $review->listing_id ??= $reservation->listing_id;
        $review->guest_id ??= $reservation->guest_id;
        $review->stay_date ??= $reservation->check_out_date;
    }
}
