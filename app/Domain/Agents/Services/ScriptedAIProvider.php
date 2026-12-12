<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Integrations\Contracts\AIProviderInterface;
use App\Domain\Integrations\Contracts\ReadsAttachments;
use App\Domain\Integrations\DataObjects\AIAttachment;
use App\Domain\Integrations\DataObjects\AIAttachmentReading;
use App\Domain\Integrations\DataObjects\AIClassification;
use App\Domain\Integrations\DataObjects\AICompletion;
use App\Domain\Integrations\DataObjects\AILearningContext;
use App\Domain\Integrations\DataObjects\AILearningResult;
use App\Domain\Integrations\DataObjects\AILearningSuggestion;
use App\Domain\Integrations\DataObjects\AIMessageContext;
use App\Domain\Integrations\DataObjects\AIReplySuggestions;
use App\Domain\Integrations\DataObjects\AITranslation;
use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;

/**
 * A provider whose answers are dictated by the test.
 *
 * The agent's job is to decide what a model is allowed to know and whether its
 * answer may be sent. Testing that against a real model would measure the
 * model; testing it against the keyword provider would measure the keywords.
 * Neither tells you whether the gates hold.
 *
 * So the tests say "return this intent with this confidence" and then assert on
 * what the agent did about it — including the cases a real model would rarely
 * produce and which matter most: full confidence on a refund question, an
 * invented intent, a reply that parrots back a door code it was never given.
 *
 * It also records the context it was handed, which is how the important
 * assertion in this feature is written: *the prompt did not contain the secret.*
 */
class ScriptedAIProvider implements AIProviderInterface, ReadsAttachments
{
    /** @var list<AIMessageContext> */
    public array $seen = [];

    /**
     * What the learning review was shown, for asserting on what left.
     *
     * @var list<AILearningContext>
     */
    public array $learningSeen = [];

    /**
     * The instruction each draft or suggestion request carried, in order, so a
     * test can assert on what the agent was told as well as what it was shown.
     *
     * @var list<string|null>
     */
    public array $instructions = [];

    /** @var list<AILearningSuggestion> */
    private array $learnings = [];

    /** @var list<string>|null */
    private ?array $suggestions = null;

    private ?string $suggestionRefusal = null;

    private ?string $learningRefusal = null;

    /**
     * What a guest message is said to be in, and its translation; null means
     * "already in the language asked for", which is what an unscripted
     * provider answers so no other test grows a translation.
     *
     * @var array{language: string, text: string}|null
     */
    private ?array $translation = null;

    private ?string $translationRefusal = null;

    /**
     * Every guest message handed over for translation, with the language
     * asked for, so a test can count the calls and see what left.
     *
     * @var list<array{text: string, target: string}>
     */
    public array $translationsAsked = [];

    /**
     * Every reply translated before sending, with the languages named.
     *
     * @var list<array{text: string, target: string, source: string|null}>
     */
    public array $repliesTranslated = [];

    /**
     * Every photo or file handed over to be read, with its hints, so a test
     * can see the bytes went and count the calls.
     *
     * @var list<array{file: AIAttachment, hints: array<string, mixed>}>
     */
    public array $filesRead = [];

    private ?AIAttachmentReading $reading = null;

    private ?string $readingRefusal = null;

    public function __construct(
        private string $reply = 'Scripted reply.',
        private string $intent = 'amenity',
        private float $confidence = 0.9,
        private bool $live = true,
    ) {}

    public function reply(string $reply): self
    {
        $this->reply = $reply;

        return $this;
    }

    public function classifyAs(string $intent, float $confidence = 0.9): self
    {
        $this->intent = $intent;
        $this->confidence = $confidence;

        return $this;
    }

    /**
     * The suggestions the learning review gets back. Clears an earlier
     * refusal, so a test can have the model come back.
     *
     * @param  list<AILearningSuggestion>  $suggestions
     */
    public function learns(array $suggestions): self
    {
        $this->learnings = $suggestions;
        $this->learningRefusal = null;

        return $this;
    }

    /** Fail the learning review the way an unreachable model does. */
    public function refuseLearning(string $message = 'The model could not be reached.'): self
    {
        $this->learningRefusal = $message;

        return $this;
    }

    /**
     * The replies a suggestion request gets back, exactly as given: a test can
     * hand back two, or the same one three times, to see what the caller does.
     *
     * @param  list<string>  $replies
     */
    public function suggests(array $replies): self
    {
        $this->suggestions = $replies;
        $this->suggestionRefusal = null;

        return $this;
    }

    /** Fail a suggestion request the way an unreachable model does. */
    public function refuseSuggestions(string $message = 'The model could not be reached.'): self
    {
        $this->suggestionRefusal = $message;

        return $this;
    }

    /** Guest messages are said to be in `$language` and to read as `$text`. */
    public function translatesAs(string $language, string $text): self
    {
        $this->translation = ['language' => $language, 'text' => $text];
        $this->translationRefusal = null;

        return $this;
    }

    /** Fail a translation the way an unreachable model does. */
    public function refuseTranslation(string $message = 'The model could not be reached.'): self
    {
        $this->translationRefusal = $message;

        return $this;
    }

    /**
     * What every photo or file is said to show.
     *
     * @param  list<string>  $keywords
     */
    public function readsAs(
        string $category,
        string $subject,
        float $confidence = 0.9,
        string $summary = 'A scripted reading of the photo.',
        array $keywords = [],
        ?string $extractedText = null,
    ): self {
        $this->reading = new AIAttachmentReading(
            read: true,
            summary: $summary,
            category: $category,
            subject: $subject,
            keywords: $keywords,
            extractedText: $extractedText,
            confidence: $confidence,
            provider: $this->key(),
        );
        $this->readingRefusal = null;

        return $this;
    }

    /** Fail a reading the way an unreachable model does. */
    public function refuseReading(string $message = 'The model could not be reached.'): self
    {
        $this->readingRefusal = $message;

        return $this;
    }

    public function readAttachment(AIAttachment $file, array $hints = []): AIAttachmentReading
    {
        $this->filesRead[] = ['file' => $file, 'hints' => $hints];

        if ($this->readingRefusal !== null) {
            throw new AIProviderUnavailableException($this->readingRefusal);
        }

        if (! $this->live) {
            return AIAttachmentReading::notRead($this->key(), 'Scripted as not live, so the photo was not read.');
        }

        return $this->reading ?? new AIAttachmentReading(
            read: true,
            summary: 'A scripted reading of the photo.',
            provider: $this->key(),
            confidence: 0.5,
        );
    }

    public function lastInstruction(): string
    {
        $last = end($this->instructions);

        return is_string($last) ? $last : '';
    }

    public function notLive(): self
    {
        $this->live = false;

        return $this;
    }

    /**
     * Everything the provider was told, flattened, for asserting on absence.
     */
    public function lastPromptText(): string
    {
        $last = end($this->seen);

        if ($last === false) {
            return '';
        }

        return json_encode([
            $last->messages,
            $last->reservation,
            $last->property,
            $last->organizationVoice,
        ], JSON_UNESCAPED_SLASHES) ?: '';
    }

    public function key(): string
    {
        return 'scripted';
    }

    public function displayName(): string
    {
        return 'Scripted';
    }

    public function isLive(): bool
    {
        return $this->live;
    }

    public function simulationReason(): ?string
    {
        return $this->live ? null : 'Scripted for a test.';
    }

    public function draftReply(AIMessageContext $context, ?string $instruction = null): AICompletion
    {
        $this->seen[] = $context;
        $this->instructions[] = $instruction;

        return new AICompletion(
            text: $this->reply,
            provider: $this->key(),
            model: 'scripted-1',
            promptTokens: 100,
            completionTokens: 20,
        );
    }

    public function suggestReplies(AIMessageContext $context, string $instruction, int $count): AIReplySuggestions
    {
        $this->seen[] = $context;
        $this->instructions[] = $instruction;

        if ($this->suggestionRefusal !== null) {
            throw new AIProviderUnavailableException($this->suggestionRefusal);
        }

        return new AIReplySuggestions(
            replies: $this->suggestions ?? array_map(
                fn (int $n): string => $n === 1 ? $this->reply : sprintf('%s (option %d)', $this->reply, $n),
                range(1, $count),
            ),
            provider: $this->key(),
            usedModel: $this->live,
            model: 'scripted-1',
        );
    }

    public function summarise(AIMessageContext $context): AICompletion
    {
        $this->seen[] = $context;

        return new AICompletion(text: 'Scripted summary.', provider: $this->key());
    }

    public function translate(string $text, string $targetLanguage, ?string $sourceLanguage = null): AICompletion
    {
        $this->repliesTranslated[] = ['text' => $text, 'target' => $targetLanguage, 'source' => $sourceLanguage];

        if ($this->translationRefusal !== null) {
            throw new AIProviderUnavailableException($this->translationRefusal);
        }

        return new AICompletion(text: sprintf('[%s] %s', $targetLanguage, $text), provider: $this->key(), model: 'scripted-1');
    }

    public function translateGuestMessage(string $text, string $targetLanguage): AITranslation
    {
        $this->translationsAsked[] = ['text' => $text, 'target' => $targetLanguage];

        if ($this->translationRefusal !== null) {
            throw new AIProviderUnavailableException($this->translationRefusal);
        }

        if ($this->translation === null || $this->translation['language'] === $targetLanguage) {
            return new AITranslation(sourceLanguage: $targetLanguage, sameLanguage: true, text: '', provider: $this->key(), model: 'scripted-1');
        }

        return new AITranslation(
            sourceLanguage: $this->translation['language'],
            sameLanguage: false,
            text: $this->translation['text'],
            provider: $this->key(),
            model: 'scripted-1',
        );
    }

    public function classify(AIMessageContext $context): AIClassification
    {
        $this->seen[] = $context;

        return new AIClassification(
            intent: $this->intent,
            urgency: 'normal',
            sentiment: 'neutral',
            confidence: $this->confidence,
            provider: $this->key(),
        );
    }

    public function analyseReview(string $reviewText, ?int $rating = null): AIClassification
    {
        return new AIClassification(
            intent: 'review',
            urgency: 'low',
            sentiment: 'neutral',
            confidence: $this->confidence,
            provider: $this->key(),
        );
    }

    public function proposeLearnings(AILearningContext $context): AILearningResult
    {
        $this->learningSeen[] = $context;

        if ($this->learningRefusal !== null) {
            throw new AIProviderUnavailableException($this->learningRefusal);
        }

        return new AILearningResult(
            suggestions: $this->learnings,
            provider: $this->key(),
            usedModel: $this->live,
            model: 'scripted-1',
        );
    }
}
