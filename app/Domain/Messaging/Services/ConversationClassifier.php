<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Integrations\Contracts\AIProviderInterface;
use App\Domain\Integrations\DataObjects\AIClassification;
use App\Domain\Integrations\DataObjects\AIMessageContext;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\ThreadTopics;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reviews\Models\Review;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Files a thread under the inbox's topics: money claim, complaint, check-in
 * issue, extension or change, review risk.
 *
 * Only what the guest wrote is read; a member of staff writing "refund" in a
 * reply does not make the thread a money claim. The obvious cases are found
 * by the word rules in ThreadTopics, and each carries the words that matched
 * so staff can see why ("Mentions refund"). When no rule finds anything and
 * the account's AI provider is live, the AI reads the latest messages and its
 * judgement is used, labelled as the AI's.
 *
 * Classifying is filing, nothing else. It sends nothing, flags nothing for a
 * person and notifies nobody, so it is as safe on a thread from before go-live
 * as on one from today.
 */
final class ConversationClassifier
{
    /** The newest guest messages read; older ones rarely change what a thread is about. */
    private const MESSAGES_READ = 30;

    /** 4.5 out of 5, as a percentage: below it, a review is a risk. */
    private const LOW_REVIEW_PERCENT = 90;

    public function __construct(private readonly AIProviderRegistry $providers) {}

    /**
     * Classify and store the result on the thread.
     */
    public function classify(Conversation $conversation, bool $useAi = true): Conversation
    {
        ['topics' => $topics, 'reasons' => $reasons] = $this->judge($conversation, $useAi);

        $conversation->forceFill([
            'topics' => $topics,
            'topic_reasons' => $reasons === [] ? null : $reasons,
            'classified_at' => now(),
        ])->saveQuietly();

        return $conversation;
    }

    /**
     * @return array{topics: list<string>, reasons: array<string, string>}
     */
    public function judge(Conversation $conversation, bool $useAi = true): array
    {
        $written = $this->guestWords($conversation);
        $text = implode("\n", $written);
        $reasons = [];

        foreach (ThreadTopics::RULES as $topic => $patterns) {
            $match = ThreadTopics::firstMatch($text, $patterns);

            if ($match !== null) {
                $reasons[$topic] = 'Mentions '.$match;
            }
        }

        $hasStay = $this->hasStay($conversation);
        $unhappy = ThreadTopics::firstMatch($text, ThreadTopics::UNHAPPY);

        if ($hasStay) {
            $review = $this->lowReview($conversation);

            $reasons[ThreadTopics::REVIEW_RISK] = match (true) {
                $review !== null => sprintf('Rated %d/%d', (int) $review->rating, (int) $review->rating_scale),
                $unhappy !== null => 'Unhappy tone: mentions '.$unhappy,
                // Asking for a deposit back is not unhappiness; a complaint is.
                isset($reasons[ThreadTopics::COMPLAINT]) => 'Complaint about the stay',
                default => null,
            };

            if ($reasons[ThreadTopics::REVIEW_RISK] === null) {
                unset($reasons[ThreadTopics::REVIEW_RISK]);
            }
        }

        if ($reasons === [] && $useAi && $written !== []) {
            $reasons = $this->askAi($conversation, $written, $hasStay);
        }

        $topics = array_values(array_filter(ThreadTopics::keys(), fn (string $topic): bool => isset($reasons[$topic])));

        return ['topics' => $topics, 'reasons' => array_intersect_key($reasons, array_flip($topics))];
    }

    /**
     * What the guest (or owner, on an owner thread) wrote, oldest first.
     *
     * @return list<string>
     */
    private function guestWords(Conversation $conversation): array
    {
        return Message::query()
            ->where('conversation_id', $conversation->getKey())
            ->where('direction', Message::INBOUND)
            ->where('is_internal_note', false)
            ->whereNotNull('body')
            ->orderByDesc('created_at')
            ->limit(self::MESSAGES_READ)
            ->pluck('body')
            ->reverse()
            ->map(fn ($body): string => (string) $body)
            ->filter(fn (string $body): bool => trim($body) !== '')
            ->values()
            ->all();
    }

    /** A booked stay, not an inquiry and not a cancelled one: something a review can follow. */
    private function hasStay(Conversation $conversation): bool
    {
        $status = $conversation->reservation?->status;

        return $status !== null && in_array($status, [
            ReservationStatus::Confirmed,
            ReservationStatus::CheckedIn,
            ReservationStatus::CheckedOut,
            ReservationStatus::Tentative,
        ], true);
    }

    private function lowReview(Conversation $conversation): ?Review
    {
        if ($conversation->reservation_id === null) {
            return null;
        }

        return Review::query()
            ->where('reservation_id', $conversation->reservation_id)
            ->whereNotNull('rating_percent')
            ->where('rating_percent', '<', self::LOW_REVIEW_PERCENT)
            ->orderBy('rating_percent')
            ->first();
    }

    /**
     * The account's AI, when one is live and is not a property's own bot.
     * Failure is not fatal: the thread is simply filed under nothing.
     *
     * @param  list<string>  $written
     * @return array<string, string>
     */
    private function askAi(Conversation $conversation, array $written, bool $hasStay): array
    {
        $provider = $this->provider();

        if ($provider === null) {
            return [];
        }

        try {
            $judgement = $provider->classify(new AIMessageContext(
                messages: array_map(fn (string $body): array => ['role' => 'guest', 'body' => $body], array_slice($written, -10)),
                reservation: ['status' => $conversation->reservation?->status?->value],
            ));
        } catch (Throwable $exception) {
            // The reason only: never the guest's words.
            Log::warning('Thread classification by AI failed.', [
                'conversation_id' => $conversation->getKey(),
                'error' => $exception::class,
            ]);

            return [];
        }

        return $this->fromAi($judgement, $hasStay);
    }

    /**
     * @return array<string, string>
     */
    private function fromAi(AIClassification $judgement, bool $hasStay): array
    {
        $reasons = [];
        $negative = $judgement->sentiment === 'negative';
        $urgent = in_array($judgement->urgency, ['high', 'critical'], true);

        if ($judgement->intent === 'complaint') {
            $reasons[ThreadTopics::COMPLAINT] = 'Read by AI as a complaint';
        }

        if ($judgement->intent === 'payment' && $negative) {
            $reasons[ThreadTopics::MONEY_CLAIM] = 'Read by AI as a money claim';
        }

        if ($judgement->intent === 'booking_change') {
            $reasons[ThreadTopics::CHANGE_REQUEST] = 'Read by AI as a change request';
        }

        if ($judgement->intent === 'access' && ($urgent || $negative)) {
            $reasons[ThreadTopics::CHECK_IN_ISSUE] = 'Read by AI as a check-in problem';
        }

        if ($hasStay && $negative) {
            $reasons[ThreadTopics::REVIEW_RISK] = 'Read by AI as unhappy';
        }

        return $reasons;
    }

    private function provider(): ?AIProviderInterface
    {
        try {
            $provider = $this->providers->default();
        } catch (Throwable) {
            return null;
        }

        // A property's own bot answers guests; it is not asked to file threads.
        return $provider->isLive() && $provider->key() !== 'bot' ? $provider : null;
    }
}
