<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Services;

use App\Domain\Agents\Jobs\ReplyToGuestAutomatically;
use App\Domain\Integrations\Contracts\AIProviderInterface;
use App\Domain\Integrations\Providers\AI\EchoAIProvider;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\ThreadTopics;
use App\Domain\Payments\Models\Refund;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reviews\Models\Review;
use Illuminate\Support\Str;
use Throwable;

/**
 * Whether a stay had an issue or a conflict, as far as a reply to its review
 * is concerned.
 *
 * The bot answers a review on its own only when this finds nothing. Each
 * reason comes back with a code and a sentence, and the sentence is shown on
 * the draft waiting for approval, so a person can see why the bot did not
 * answer alone without reading this file.
 *
 * Conservative on purpose. A review that cannot be checked — no score, no
 * booking here to look at, wording no provider could read — counts as an
 * issue, because the cost of a cheerful automatic reply under a complaint is
 * far higher than the cost of a person pressing Approve.
 *
 * What is checked, and where it lives:
 *
 *  - the score: below 4.5 out of 5, or 9 out of 10, on the review's own
 *    scale and to the decimal the channel gave;
 *  - the words: read by the configured AI provider's `analyseReview()` (the
 *    local heuristics when no live one is set), without the score — a
 *    provider lets a high score overrule the words, and a five-star review
 *    that says "the sheets were dirty" is still a complaint — and by the
 *    inbox's own complaint and unhappy word lists ({@see ThreadTopics});
 *  - the stay's conversations: handed to a person (`needs_human_at`), a bot
 *    reply held or failed (`messages.metadata.automatic_reply.status`, as
 *    {@see ReplyToGuestAutomatically} records it),
 *    or filed as a money claim or complaint (`conversations.topics`);
 *  - the booking: any refund (the reservation's refund totals, or a refund
 *    row that did not fail), a cancellation by the host (`cancelled_by`).
 *
 * Staff notes carry no incident flag in this codebase. The nearest thing is
 * a tag, so a booking or conversation tagged "incident" counts as one.
 */
class ReviewIssues
{
    /** Below this share of the scale a score is an issue: 4.5 of 5, 9 of 10. */
    private const GOOD_SHARE = 0.9;

    public function __construct(private readonly AIProviderRegistry $providers) {}

    /**
     * Every reason this review should go to a person, or none.
     *
     * @return list<array{code: string, label: string}>
     */
    public function for(Review $review): array
    {
        $reasons = [];

        $this->score($review, $reasons);
        $this->words($review, $reasons);

        $reservation = $review->reservation;

        if ($reservation === null) {
            $reasons[] = $this->reason('no_stay', 'The review is not linked to a booking here, so the stay could not be checked.');

            return $reasons;
        }

        $this->conversations($reservation, $reasons);
        $this->booking($reservation, $reasons);

        return $reasons;
    }

    /**
     * @param  list<array{code: string, label: string}>  $reasons
     */
    private function score(Review $review, array &$reasons): void
    {
        $score = $review->rating_value ?? $review->rating;
        $scale = (int) $review->rating_scale;

        if ($score === null || $scale <= 0) {
            $reasons[] = $this->reason('no_rating', 'The review has no score to check.');

            return;
        }

        $bar = $scale * self::GOOD_SHARE;

        if ((float) $score < $bar - 1e-9) {
            $reasons[] = $this->reason('low_rating', sprintf(
                'Scored %s out of %d, below %s.',
                $review->scoreLabel(),
                $scale,
                $scale === 5 ? '4.5' : rtrim(rtrim(number_format($bar, 1, '.', ''), '0'), '.'),
            ));
        }
    }

    /**
     * @param  list<array{code: string, label: string}>  $reasons
     */
    private function words(Review $review, array &$reasons): void
    {
        $text = trim(implode("\n\n", array_filter([
            $review->title, $review->public_comment, $review->private_comment,
        ], static fn (?string $part): bool => ! blank($part))));

        if ($text === '') {
            return;
        }

        $said = ThreadTopics::firstMatch($text, ThreadTopics::RULES[ThreadTopics::COMPLAINT])
            ?? ThreadTopics::firstMatch($text, ThreadTopics::UNHAPPY);

        if ($said !== null) {
            $reasons[] = $this->reason('negative_text', sprintf('The review says "%s".', $said));

            return;
        }

        try {
            $reading = $this->reader()->analyseReview($text);
        } catch (Throwable $e) {
            $reasons[] = $this->reason('text_unread', 'The wording could not be checked: '.Str::limit($e->getMessage(), 160));

            return;
        }

        $complaint = in_array('complaint', array_map('strval', $reading->topics), true) || $reading->intent === 'complaint';

        if ($reading->sentiment === 'negative' || $complaint) {
            $reasons[] = $this->reason('negative_text', $complaint
                ? 'Read as a complaint.'
                : 'Read as negative.');
        }
    }

    /**
     * @param  list<array{code: string, label: string}>  $reasons
     */
    private function conversations(Reservation $reservation, array &$reasons): void
    {
        $conversations = Conversation::query()->where('reservation_id', $reservation->getKey())->get();

        $handedOver = $conversations->first(fn (Conversation $c): bool => $c->needs_human_at !== null);

        if ($handedOver !== null) {
            $reasons[] = $this->reason('handed_to_person', trim(sprintf(
                'The stay\'s conversation was handed to a person. %s',
                (string) $handedOver->needs_human_reason,
            )));
        }

        if ($conversations->isNotEmpty()) {
            $outcomes = Message::query()
                ->whereIn('conversation_id', $conversations->modelKeys())
                ->whereIn('metadata->automatic_reply->status', ['held', 'failed'])
                ->pluck('metadata')
                ->map(fn (mixed $metadata): ?string => is_array($metadata) ? ($metadata['automatic_reply']['status'] ?? null) : null)
                ->filter()
                ->unique()
                ->all();

            if (in_array('held', $outcomes, true)) {
                $reasons[] = $this->reason('bot_reply_held', 'The bot held a reply to this guest for a person.');
            }

            if (in_array('failed', $outcomes, true)) {
                $reasons[] = $this->reason('bot_reply_failed', 'A bot reply to this guest failed.');
            }
        }

        $topics = $conversations->flatMap(fn (Conversation $c): array => is_array($c->topics) ? $c->topics : [])->unique()->all();

        if (in_array(ThreadTopics::MONEY_CLAIM, $topics, true)) {
            $reasons[] = $this->reason('money_claim', 'The stay\'s conversation is filed as a money claim.');
        }

        if (in_array(ThreadTopics::COMPLAINT, $topics, true)) {
            $reasons[] = $this->reason('complaint', 'The stay\'s conversation is filed as a complaint.');
        }

        if ($conversations->contains(fn (Conversation $c): bool => $this->taggedIncident($c))) {
            $reasons[] = $this->reason('incident', 'The stay\'s conversation is tagged as an incident.');
        }
    }

    /**
     * @param  list<array{code: string, label: string}>  $reasons
     */
    private function booking(Reservation $reservation, array &$reasons): void
    {
        $refunded = (int) $reservation->refunded_total > 0
            || (int) $reservation->cancellation_refund > 0
            || Refund::query()->where('reservation_id', $reservation->getKey())->where('status', '!=', 'failed')->exists();

        if ($refunded) {
            $reasons[] = $this->reason('refund', 'Money was refunded on this booking.');
        }

        if ($reservation->cancelled_by === 'host') {
            $reasons[] = $this->reason('host_cancelled', 'The host cancelled this booking.');
        }

        if ($this->taggedIncident($reservation)) {
            $reasons[] = $this->reason('incident', 'The booking is tagged as an incident.');
        }
    }

    private function taggedIncident(Conversation|Reservation $record): bool
    {
        return $record->tags()->where('slug', 'incident')->exists();
    }

    /**
     * Whoever reads the words: the live provider when there is one, and the
     * local heuristics otherwise, so a review is never waved through for
     * want of a model.
     */
    private function reader(): AIProviderInterface
    {
        return ReviewAutoReplies::liveProvider($this->providers) ?? app(EchoAIProvider::class);
    }

    /**
     * @return array{code: string, label: string}
     */
    private function reason(string $code, string $label): array
    {
        return ['code' => $code, 'label' => $label];
    }
}
