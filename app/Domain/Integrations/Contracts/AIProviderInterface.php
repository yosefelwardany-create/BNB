<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Contracts;

use App\Domain\Integrations\DataObjects\AIClassification;
use App\Domain\Integrations\DataObjects\AICompletion;
use App\Domain\Integrations\DataObjects\AILearningContext;
use App\Domain\Integrations\DataObjects\AILearningResult;
use App\Domain\Integrations\DataObjects\AIMessageContext;
use App\Domain\Integrations\DataObjects\AIReplySuggestions;
use App\Domain\Integrations\DataObjects\AITranslation;
use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;

/**
 * Language-model capabilities used by the messaging and review modules.
 *
 * Two rules hold for every implementation:
 *
 *  - Nothing produced here is sent to a guest automatically unless the
 *    organization has explicitly enabled automatic sending for that use.
 *  - Every generated artefact is recorded as AI-generated, so a manager can
 *    always tell what a human wrote and what a model drafted.
 */
interface AIProviderInterface
{
    public function key(): string;

    public function displayName(): string;

    /**
     * Whether the implementation calls an external model. The bundled `echo`
     * provider does not and is labelled accordingly.
     */
    public function isLive(): bool;

    /**
     * Why this implementation is not live, phrased for a person.
     *
     * Null when {@see isLive()} is true. Declared alongside it so that every
     * integration point in the platform can explain itself and not merely admit
     * to being a simulation — "no API credentials are configured" is actionable
     * and "not live" is not.
     */
    public function simulationReason(): ?string;

    /**
     * Draft a reply to a guest in the organization's voice.
     */
    public function draftReply(AIMessageContext $context, ?string $instruction = null): AICompletion;

    /**
     * Several different replies to the guest's latest message, in one request,
     * for a person to choose between and edit.
     *
     * Never sent by anything: the caller shows them to a person, and a reply
     * reaches a guest only when somebody clicks send. One that cannot do this
     * throws {@see AIProviderUnavailableException}.
     */
    public function suggestReplies(AIMessageContext $context, string $instruction, int $count): AIReplySuggestions;

    /**
     * Summarise a conversation for a manager picking it up mid-thread.
     */
    public function summarise(AIMessageContext $context): AICompletion;

    /**
     * Translate text into the target language.
     *
     * Languages are named in English ("Portuguese"), which every model reads
     * unambiguously; a bare code like "pt" leaves Brazilian and European to
     * guesswork. Used for a reply a person wrote and will read again before
     * it is sent.
     */
    public function translate(string $text, string $targetLanguage, ?string $sourceLanguage = null): AICompletion;

    /**
     * Say what language a guest's message is in and, unless it is already in
     * the target language, translate it — in one request.
     *
     * For reading only: the translation is shown to staff beside the guest's
     * own words and is never sent anywhere. `$targetLanguage` is an ISO 639-1
     * code. One that cannot do this throws
     * {@see AIProviderUnavailableException}; nothing may return the original
     * text dressed up as a translation.
     */
    public function translateGuestMessage(string $text, string $targetLanguage): AITranslation;

    /**
     * Classify an inbound message: intent, urgency, sentiment and whether it
     * implies an operational task.
     */
    public function classify(AIMessageContext $context): AIClassification;

    /**
     * Analyse a review's content into themes and sentiment.
     */
    public function analyseReview(string $reviewText, ?int $rating = null): AIClassification;

    /**
     * Suggest what a property's knowledge base should learn from how staff
     * answered guests in finished threads.
     *
     * Suggestions only: the caller puts each one in front of a person and
     * nothing is written until somebody approves it. The result states whether
     * a model produced it, because some implementations answer with simple
     * pattern matching and the screen must say so. One that cannot do this at
     * all throws {@see AIProviderUnavailableException}.
     */
    public function proposeLearnings(AILearningContext $context): AILearningResult;
}
