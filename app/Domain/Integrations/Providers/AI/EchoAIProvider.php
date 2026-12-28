<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Providers\AI;

use App\Domain\Integrations\Contracts\AIProviderInterface;
use App\Domain\Integrations\Contracts\ComparesPhotos;
use App\Domain\Integrations\Contracts\ReadsAttachments;
use App\Domain\Integrations\DataObjects\AIAttachment;
use App\Domain\Integrations\DataObjects\AIAttachmentReading;
use App\Domain\Integrations\DataObjects\AIClassification;
use App\Domain\Integrations\DataObjects\AICompletion;
use App\Domain\Integrations\DataObjects\AILearningContext;
use App\Domain\Integrations\DataObjects\AILearningResult;
use App\Domain\Integrations\DataObjects\AIMessageContext;
use App\Domain\Integrations\DataObjects\AIPhotoComparison;
use App\Domain\Integrations\DataObjects\AIPhotoVerdict;
use App\Domain\Integrations\DataObjects\AIReplySuggestions;
use App\Domain\Integrations\DataObjects\AITranslation;
use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;
use App\Domain\Integrations\Support\StaffAnswerPatterns;
use Illuminate\Support\Str;

/**
 * A deterministic, local stand-in for a language model.
 *
 * It uses keyword heuristics rather than a model, which is enough to develop
 * and test the surrounding workflow — drafting, routing, urgency escalation,
 * review analysis — without an external dependency or a per-test API cost.
 *
 * `isLive()` is false and the UI labels its output accordingly, so a manager
 * always knows they are looking at local heuristics rather than a model.
 */
class EchoAIProvider implements AIProviderInterface, ComparesPhotos, ReadsAttachments
{
    /** @var array<string, list<string>> */
    private const URGENCY_KEYWORDS = [
        'critical' => ['emergency', 'fire', 'flood', 'gas', 'break-in', 'broken into', 'no heat', 'no water', 'locked out'],
        'high' => ['urgent', 'asap', 'immediately', 'not working', 'broken', 'leak', 'cannot get in', "can't get in", 'no hot water'],
        'normal' => ['question', 'wondering', 'could you', 'would like'],
    ];

    /** @var array<string, list<string>> */
    private const INTENT_KEYWORDS = [
        'booking_change' => ['cancel', 'reschedule', 'change my dates', 'move my booking', 'extend'],
        'access' => ['check-in', 'checkin', 'code', 'key', 'access', 'door', 'directions', 'address'],
        'maintenance' => ['broken', 'leak', 'not working', 'repair', 'fix', 'clogged', 'wifi'],
        'cleaning' => ['dirty', 'clean', 'towels', 'linen', 'rubbish', 'trash'],
        'billing' => ['refund', 'charge', 'invoice', 'receipt', 'deposit', 'payment'],
        'upsell' => ['early check', 'late check', 'transfer', 'airport', 'extra bed', 'parking'],
        'review' => ['review', 'feedback', 'rating'],
    ];

    /** @var list<string> */
    private const NEGATIVE_WORDS = ['dirty', 'broken', 'terrible', 'awful', 'disappointed', 'rude', 'never again', 'worst', 'unacceptable', 'poor'];

    /** @var list<string> */
    private const POSITIVE_WORDS = ['great', 'excellent', 'lovely', 'perfect', 'amazing', 'wonderful', 'spotless', 'thank you', 'fantastic', 'recommend'];

    public function key(): string
    {
        return 'echo';
    }

    public function displayName(): string
    {
        return 'Local heuristics (development)';
    }

    public function isLive(): bool
    {
        return false;
    }

    public function simulationReason(): ?string
    {
        return 'No language model is configured, so drafts are composed locally from the '
            .'conversation rather than by a model. Set AI_DEFAULT_PROVIDER to use one.';
    }

    public function draftReply(AIMessageContext $context, ?string $instruction = null): AICompletion
    {
        $guestMessage = $context->lastGuestMessage() ?? '';
        $classification = $this->classifyText($guestMessage);
        $name = $context->guestName ? explode(' ', trim($context->guestName))[0] : 'there';

        $body = match ($classification->intent) {
            'access' => sprintf(
                "Hi %s,\n\nHere are your arrival details for %s. Check-in is from %s and the access instructions are in your guest portal.\n\nLet me know if anything is unclear and I will help straight away.",
                $name,
                $context->property['name'] ?? 'your stay',
                $context->reservation['check_in_time'] ?? '3:00 pm',
            ),
            'maintenance' => sprintf(
                "Hi %s,\n\nThank you for letting me know — I am sorry about that. I am arranging for someone to look at it and will confirm a time with you shortly.\n\nApologies for the inconvenience.",
                $name,
            ),
            'cleaning' => sprintf(
                "Hi %s,\n\nThank you for flagging this. I am sending our housekeeping team over to put it right, and I will confirm once they are on their way.",
                $name,
            ),
            'booking_change' => sprintf(
                "Hi %s,\n\nI can look into that for you. Your booking currently runs from %s to %s. Could you confirm the dates you would prefer and I will check availability and any difference in price?",
                $name,
                $context->reservation['check_in'] ?? 'your arrival date',
                $context->reservation['check_out'] ?? 'your departure date',
            ),
            'billing' => sprintf(
                "Hi %s,\n\nThank you for getting in touch. I am reviewing the charges on your booking now and will come back to you with a full breakdown shortly.",
                $name,
            ),
            'upsell' => sprintf(
                "Hi %s,\n\nThat should be possible. I am checking availability now and will confirm the options and cost for you shortly.",
                $name,
            ),
            default => sprintf(
                "Hi %s,\n\nThank you for your message. I am looking into this and will come back to you shortly.",
                $name,
            ),
        };

        if ($instruction !== null && trim($instruction) !== '') {
            $body .= "\n\n(Drafted with the instruction: ".trim($instruction).')';
        }

        // Keywords cannot see. Said on the draft a person reads, rather than
        // a reply that sounds as if somebody looked at the photo.
        if ($context->attachments !== []) {
            $body .= "\n\n(".self::notSeen($context->attachments).')';
        }

        return new AICompletion(
            text: $body,
            provider: $this->key(),
            model: 'heuristic-v1',
            promptTokens: (int) ceil(mb_strlen($guestMessage) / 4),
            completionTokens: (int) ceil(mb_strlen($body) / 4),
            finishReason: 'stop',
        );
    }

    /**
     * Three fixed shapes of reply, composed locally and labelled as such.
     *
     * The local draft, a holding reply and a question back. Enough to develop
     * and test the screen that offers them; `usedModel` is false, so nobody
     * mistakes them for a model's judgement.
     */
    public function suggestReplies(AIMessageContext $context, string $instruction, int $count): AIReplySuggestions
    {
        $name = $context->guestName ? explode(' ', trim($context->guestName))[0] : 'there';

        $replies = [
            $this->draftReply($context)->text,
            sprintf("Hi %s,\n\nThanks for your message. Let me check this for you and I will come back to you shortly.", $name),
            sprintf("Hi %s,\n\nThanks for getting in touch. Could you tell me a little more, so I can help properly?", $name),
        ];

        return new AIReplySuggestions(
            replies: array_slice($replies, 0, max(1, $count)),
            provider: $this->key(),
            usedModel: false,
            model: 'heuristic-v1',
        );
    }

    public function summarise(AIMessageContext $context): AICompletion
    {
        $count = count($context->messages);
        $guestMessages = array_values(array_filter(
            $context->messages,
            fn (array $m): bool => ($m['role'] ?? '') === 'guest',
        ));

        $topics = [];
        foreach ($guestMessages as $message) {
            $topics = array_merge($topics, $this->classifyText($message['body'] ?? '')->topics);
        }
        $topics = array_values(array_unique($topics));

        $summary = sprintf(
            '%d message%s exchanged%s. %s',
            $count,
            $count === 1 ? '' : 's',
            $context->guestName !== null ? ' with '.$context->guestName : '',
            $topics === []
                ? 'No specific issues were raised.'
                : 'Topics raised: '.implode(', ', $topics).'.',
        );

        $last = $context->lastGuestMessage();

        if ($last !== null) {
            $summary .= ' Most recent guest message: "'.Str::limit($last, 160).'"';
        }

        return new AICompletion(
            text: $summary,
            provider: $this->key(),
            model: 'heuristic-v1',
            finishReason: 'stop',
        );
    }

    public function translate(string $text, string $targetLanguage, ?string $sourceLanguage = null): AICompletion
    {
        // No translation is performed locally, and the output says so rather
        // than returning the original text as though it had been translated.
        return new AICompletion(
            text: sprintf('[%s translation unavailable locally] %s', strtoupper($targetLanguage), $text),
            provider: $this->key(),
            model: 'heuristic-v1',
            finishReason: 'stop',
        );
    }

    /**
     * Declined. Keywords cannot tell Portuguese from Spanish, let alone
     * translate either, and a guess shown under "Translated from" would be
     * the one thing the inbox must never do: put words in a guest's mouth.
     */
    public function translateGuestMessage(string $text, string $targetLanguage): AITranslation
    {
        throw new AIProviderUnavailableException(
            'No language model is configured, so guest messages are not translated. Set AI_DEFAULT_PROVIDER to use one.',
        );
    }

    public function classify(AIMessageContext $context): AIClassification
    {
        return $this->classifyText($context->lastGuestMessage() ?? '');
    }

    public function analyseReview(string $reviewText, ?int $rating = null): AIClassification
    {
        $classification = $this->classifyText($reviewText);

        // An explicit star rating is a stronger signal than the wording.
        $sentiment = match (true) {
            $rating !== null && $rating <= 2 => 'negative',
            $rating !== null && $rating >= 4 => 'positive',
            $rating !== null => 'neutral',
            default => $classification->sentiment,
        };

        return new AIClassification(
            intent: 'review',
            urgency: $sentiment === 'negative' ? 'high' : 'low',
            sentiment: $sentiment,
            confidence: $rating !== null ? 0.9 : $classification->confidence,
            topics: $classification->topics,
            suggestedTasks: $sentiment === 'negative' ? $classification->suggestedTasks : [],
            summary: Str::limit($reviewText, 200),
            provider: $this->key(),
        );
    }

    /**
     * Pattern notes by keyword, and labelled as exactly that.
     *
     * No model reads anything here, so the result says `usedModel: false` and
     * the screen presents these as simple pattern notes rather than something
     * an AI concluded.
     */
    public function proposeLearnings(AILearningContext $context): AILearningResult
    {
        return new AILearningResult(
            suggestions: StaffAnswerPatterns::suggest($context),
            provider: $this->key(),
            usedModel: false,
            model: 'heuristic-v1',
            note: 'No language model is configured, so only simple pattern notes were drawn from staff replies.',
        );
    }

    public function comparePhotos(AIPhotoComparison $comparison): AIPhotoVerdict
    {
        return AIPhotoVerdict::notChecked($this->key(), 'No vision-capable AI is configured, so this photo was not checked.');
    }

    /**
     * Declined, honestly: nothing here can look at a picture or read a file,
     * and a description of one nobody looked at would be invented.
     */
    public function readAttachment(AIAttachment $file, array $hints = []): AIAttachmentReading
    {
        return AIAttachmentReading::notRead($this->key(), self::notSeen([$file]));
    }

    /**
     * @param  list<AIAttachment>  $files
     */
    private static function notSeen(array $files): string
    {
        $photos = array_filter($files, static fn (AIAttachment $file): bool => $file->noun() === 'photo');

        return match (true) {
            count($files) === 1 => sprintf('No vision-capable AI is configured, so the %s was not read.', $files[0]->noun()),
            count($photos) === count($files) => 'No vision-capable AI is configured, so the photos were not read.',
            default => 'No vision-capable AI is configured, so the photos and files were not read.',
        };
    }

    private function classifyText(string $text): AIClassification
    {
        $haystack = mb_strtolower($text);

        $urgency = 'low';
        foreach (self::URGENCY_KEYWORDS as $level => $keywords) {
            foreach ($keywords as $keyword) {
                if (str_contains($haystack, $keyword)) {
                    $urgency = $level;
                    break 2;
                }
            }
        }

        $intent = 'general';
        $topics = [];
        foreach (self::INTENT_KEYWORDS as $candidate => $keywords) {
            foreach ($keywords as $keyword) {
                if (str_contains($haystack, $keyword)) {
                    $topics[] = $candidate;

                    if ($intent === 'general') {
                        $intent = $candidate;
                    }

                    break;
                }
            }
        }

        $negative = $this->countMatches($haystack, self::NEGATIVE_WORDS);
        $positive = $this->countMatches($haystack, self::POSITIVE_WORDS);

        $sentiment = match (true) {
            $negative > $positive => 'negative',
            $positive > $negative => 'positive',
            default => 'neutral',
        };

        $suggestedTasks = match ($intent) {
            'maintenance' => ['Raise a maintenance ticket for the reported issue'],
            'cleaning' => ['Schedule a housekeeping visit'],
            'access' => ['Confirm the access code is active for this stay'],
            default => [],
        };

        return new AIClassification(
            intent: $intent,
            urgency: $urgency,
            sentiment: $sentiment,
            // Heuristics are honest about being uncertain: automation
            // thresholds are set above this, so nothing auto-sends on them.
            confidence: $topics === [] ? 0.35 : 0.6,
            topics: array_values(array_unique($topics)),
            suggestedTasks: $suggestedTasks,
            provider: $this->key(),
        );
    }

    /**
     * @param  list<string>  $words
     */
    private function countMatches(string $haystack, array $words): int
    {
        $count = 0;

        foreach ($words as $word) {
            if (str_contains($haystack, $word)) {
                $count++;
            }
        }

        return $count;
    }
}
