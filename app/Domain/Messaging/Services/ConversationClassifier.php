<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Agents\Services\AttachmentContext;
use App\Domain\Integrations\Contracts\AIProviderInterface;
use App\Domain\Integrations\DataObjects\AIAttachment;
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
 * Each topic also keeps its evidence: which guest message, and where in it
 * the words are, so the thread can mark them. From the rules that is the
 * match itself; from the AI it is the words the AI quotes, kept only if the
 * guest really wrote them. A topic with nothing in the words to point at (a
 * review rated 3/5) keeps none and says what it rests on in its reason.
 *
 * Classifying is filing, nothing else. It sends nothing, flags nothing for a
 * person and notifies nobody, so it is as safe on a thread from before go-live
 * as on one from today.
 */
final class ConversationClassifier
{
    /** The newest guest messages read; older ones rarely change what a thread is about. */
    private const MESSAGES_READ = 30;

    /** Of those, the newest the AI reads. */
    private const MESSAGES_FOR_AI = 10;

    /** 4.5 out of 5, as a percentage: below it, a review is a risk. */
    private const LOW_REVIEW_PERCENT = 90;

    /** How every reason the AI gave starts. */
    private const BY_AI = 'Read by AI';

    /** A quote shorter than this points at nothing in particular. */
    private const SHORTEST_QUOTE = 2;

    public function __construct(private readonly AIProviderRegistry $providers) {}

    /**
     * Classify and store the result on the thread.
     */
    public function classify(Conversation $conversation, bool $useAi = true): Conversation
    {
        ['topics' => $topics, 'reasons' => $reasons, 'evidence' => $evidence] = $this->judge($conversation, $useAi);

        $conversation->forceFill([
            'topics' => $topics,
            'topic_reasons' => $reasons === [] ? null : $reasons,
            'topic_evidence' => $topics === [] ? null : $evidence,
            'classified_at' => now(),
        ])->saveQuietly();

        return $conversation;
    }

    /**
     * Mark the words behind a thread's topics without filing it again.
     *
     * For threads filed before evidence was kept. What the thread is filed
     * under, and why, stay exactly as they are: the word rules are read again
     * (cheap, and they find what they found then), and only a topic the AI
     * filed, which no rule can point at, goes back to the AI for its words,
     * when the AI may be asked. A topic with nothing found keeps a null: it
     * was looked at, so a second run leaves the thread alone.
     */
    public function recordEvidence(Conversation $conversation, bool $useAi = true): Conversation
    {
        $topics = array_values(array_filter((array) $conversation->topics, 'is_string'));

        if ($topics === []) {
            return $conversation;
        }

        $reasons = (array) $conversation->topic_reasons;
        $written = $this->guestWords($conversation);
        ['evidence' => $found] = $this->byRules($conversation, $written);

        $filedByAi = array_values(array_filter($topics, fn (string $topic): bool => ! isset($found[$topic])
            && str_starts_with((string) ($reasons[$topic] ?? ''), self::BY_AI)));

        if ($filedByAi !== [] && $useAi && $written !== []) {
            ['evidence' => $quoted] = $this->askAi($conversation, $written, $this->hasStay($conversation));
            $found += array_intersect_key($quoted, array_flip($filedByAi));
        }

        $conversation->forceFill([
            'topic_evidence' => $this->evidenceFor($topics, $found),
        ])->saveQuietly();

        return $conversation;
    }

    /**
     * @return array{topics: list<string>, reasons: array<string, string>, evidence: array<string, array{message_id: string, start: int, length: int, text: string}|null>}
     */
    public function judge(Conversation $conversation, bool $useAi = true): array
    {
        $written = $this->guestWords($conversation);
        ['reasons' => $reasons, 'evidence' => $evidence] = $this->byRules($conversation, $written);

        if ($reasons === [] && $useAi && $written !== []) {
            ['reasons' => $reasons, 'evidence' => $evidence] = $this->askAi($conversation, $written, $this->hasStay($conversation));
        }

        $topics = array_values(array_filter(ThreadTopics::keys(), fn (string $topic): bool => isset($reasons[$topic])));

        return [
            'topics' => $topics,
            'reasons' => array_intersect_key($reasons, array_flip($topics)),
            'evidence' => $this->evidenceFor($topics, $evidence),
        ];
    }

    /**
     * What the word rules, and a low review, find.
     *
     * Each reason names the words of the first rule that matched, and its
     * evidence is where those words are in the newest guest message that has
     * them. A review risk from a low review has none: it rests on a rating,
     * not on anything the guest wrote here.
     *
     * @param  array<string, string>  $written
     * @return array{reasons: array<string, string>, evidence: array<string, array{message_id: string, start: int, length: int, text: string}>}
     */
    private function byRules(Conversation $conversation, array $written): array
    {
        $reasons = [];
        $evidence = [];

        foreach (ThreadTopics::RULES as $topic => $patterns) {
            $match = ThreadTopics::locate($written, $patterns);

            if ($match !== null) {
                $reasons[$topic] = 'Mentions '.mb_strtolower($match['text']);
                $evidence[$topic] = $this->spanOf($match);
            }
        }

        if (! $this->hasStay($conversation)) {
            return ['reasons' => $reasons, 'evidence' => $evidence];
        }

        $review = $this->lowReview($conversation);
        $unhappy = ThreadTopics::locate($written, ThreadTopics::UNHAPPY);

        if ($review !== null) {
            $reasons[ThreadTopics::REVIEW_RISK] = sprintf('Rated %d/%d', (int) $review->rating, (int) $review->rating_scale);
        } elseif ($unhappy !== null) {
            $reasons[ThreadTopics::REVIEW_RISK] = 'Unhappy tone: mentions '.mb_strtolower($unhappy['text']);
            $evidence[ThreadTopics::REVIEW_RISK] = $this->spanOf($unhappy);
        } elseif (isset($reasons[ThreadTopics::COMPLAINT])) {
            // Asking for a deposit back is not unhappiness; a complaint is,
            // and its words are what put the review at risk.
            $reasons[ThreadTopics::REVIEW_RISK] = 'Complaint about the stay';
            $evidence[ThreadTopics::REVIEW_RISK] = $evidence[ThreadTopics::COMPLAINT];
        }

        return ['reasons' => $reasons, 'evidence' => $evidence];
    }

    /**
     * What the guest (or owner, on an owner thread) wrote, oldest first, by
     * message id.
     *
     * @return array<string, string>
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
            ->pluck('body', 'id')
            ->reverse()
            ->map(fn ($body): string => (string) $body)
            ->filter(fn (string $body): bool => trim($body) !== '')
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
     * @param  array<string, string>  $written
     * @return array{reasons: array<string, string>, evidence: array<string, array{message_id: string, start: int, length: int, text: string}>}
     */
    private function askAi(Conversation $conversation, array $written, bool $hasStay): array
    {
        $provider = $this->provider();

        if ($provider === null) {
            return ['reasons' => [], 'evidence' => []];
        }

        $shown = array_slice($written, -self::MESSAGES_FOR_AI, preserve_keys: true);

        try {
            $judgement = $provider->classify(new AIMessageContext(
                messages: array_values(array_map(fn (string $body): array => ['role' => 'guest', 'body' => $body], $shown)),
                reservation: ['status' => $conversation->reservation?->status?->value],
                quoteEvidence: true,
                attachments: $this->filesOf($conversation, $shown),
            ));
        } catch (Throwable $exception) {
            // The reason only: never the guest's words.
            Log::warning('Thread classification by AI failed.', [
                'conversation_id' => $conversation->getKey(),
                'error' => $exception::class,
            ]);

            return ['reasons' => [], 'evidence' => []];
        }

        $reasons = $this->fromAi($judgement, $hasStay);
        $span = $this->quoted($judgement->quote, $shown);

        return [
            'reasons' => $reasons,
            'evidence' => $span === null ? [] : array_fill_keys(array_keys($reasons), $span),
        ];
    }

    /**
     * The guest's photos on the messages shown: kept copies of the newest,
     * what an earlier reading saw of the rest. Nothing is fetched from a
     * channel to file a thread, and a file that cannot be had is left out
     * rather than costing the thread its topics.
     *
     * @param  array<string, string>  $shown  by message id
     * @return list<AIAttachment>
     */
    private function filesOf(Conversation $conversation, array $shown): array
    {
        try {
            return app(AttachmentContext::class)->forThread(
                $conversation,
                array_map('strval', array_keys($shown)),
                fetch: false,
                bookingFiles: false,
            )->files;
        } catch (Throwable $exception) {
            Log::warning('Thread files could not be gathered for classification.', [
                'conversation_id' => $conversation->getKey(),
                'error' => $exception::class,
            ]);

            return [];
        }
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
            $reasons[ThreadTopics::COMPLAINT] = self::BY_AI.' as a complaint';
        }

        if ($judgement->intent === 'payment' && $negative) {
            $reasons[ThreadTopics::MONEY_CLAIM] = self::BY_AI.' as a money claim';
        }

        if ($judgement->intent === 'booking_change') {
            $reasons[ThreadTopics::CHANGE_REQUEST] = self::BY_AI.' as a change request';
        }

        if ($judgement->intent === 'access' && ($urgent || $negative)) {
            $reasons[ThreadTopics::CHECK_IN_ISSUE] = self::BY_AI.' as a check-in problem';
        }

        if ($hasStay && $negative) {
            $reasons[ThreadTopics::REVIEW_RISK] = self::BY_AI.' as unhappy';
        }

        return $reasons;
    }

    /**
     * Where the AI's quote is in what the guest wrote, newest message first,
     * ignoring case; null if the guest never wrote it. A model asked to copy
     * words can still tidy, translate or invent them, and a mark on words
     * the guest did not write would be worse than no mark at all.
     *
     * @param  array<string, string>  $shown
     * @return array{message_id: string, start: int, length: int, text: string}|null
     */
    private function quoted(?string $quote, array $shown): ?array
    {
        // The quotation marks a model may wrap it in are not the guest's.
        $quote = (string) preg_replace('/^[\s"\'“”‘’«»]+|[\s"\'“”‘’«»]+$/u', '', (string) $quote);
        $length = mb_strlen($quote);

        if ($length < self::SHORTEST_QUOTE) {
            return null;
        }

        foreach (array_reverse($shown, true) as $id => $body) {
            $start = mb_stripos($body, $quote);

            if ($start === false) {
                continue;
            }

            $text = mb_substr($body, $start, $length);

            // Read back from the message itself, so a letter whose lower case
            // is longer than it cannot shift the mark off the words.
            if (mb_strtolower($text) === mb_strtolower($quote)) {
                return $this->spanOf(['key' => $id, 'start' => $start, 'length' => $length, 'text' => $text]);
            }
        }

        return null;
    }

    /**
     * @param  array{key: array-key, start: int, length: int, text: string}  $match
     * @return array{message_id: string, start: int, length: int, text: string}
     */
    private function spanOf(array $match): array
    {
        return [
            'message_id' => (string) $match['key'],
            'start' => $match['start'],
            'length' => $match['length'],
            'text' => $match['text'],
        ];
    }

    /**
     * One entry per topic found, null where nothing in the words points at it.
     *
     * @param  list<string>  $topics
     * @param  array<string, array{message_id: string, start: int, length: int, text: string}>  $found
     * @return array<string, array{message_id: string, start: int, length: int, text: string}|null>
     */
    private function evidenceFor(array $topics, array $found): array
    {
        $evidence = [];

        foreach ($topics as $topic) {
            $evidence[$topic] = $found[$topic] ?? null;
        }

        return $evidence;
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
