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

/**
 * Declines every request.
 *
 * This is the correct provider for an organization that has not opted into AI
 * assistance. Callers receive an explicit exception rather than silently
 * degraded output, so no feature can quietly pretend a model answered.
 */
class NullAIProvider implements AIProviderInterface, ComparesPhotos, ReadsAttachments
{
    public function key(): string
    {
        return 'null';
    }

    public function displayName(): string
    {
        return 'Disabled';
    }

    public function isLive(): bool
    {
        return false;
    }

    public function simulationReason(): ?string
    {
        return 'Assisted drafting is switched off for this deployment.';
    }

    public function draftReply(AIMessageContext $context, ?string $instruction = null): AICompletion
    {
        throw $this->unavailable();
    }

    public function suggestReplies(AIMessageContext $context, string $instruction, int $count): AIReplySuggestions
    {
        throw $this->unavailable();
    }

    public function summarise(AIMessageContext $context): AICompletion
    {
        throw $this->unavailable();
    }

    public function translate(string $text, string $targetLanguage, ?string $sourceLanguage = null): AICompletion
    {
        throw $this->unavailable();
    }

    public function translateGuestMessage(string $text, string $targetLanguage): AITranslation
    {
        throw $this->unavailable();
    }

    public function classify(AIMessageContext $context): AIClassification
    {
        throw $this->unavailable();
    }

    public function analyseReview(string $reviewText, ?int $rating = null): AIClassification
    {
        throw $this->unavailable();
    }

    public function proposeLearnings(AILearningContext $context): AILearningResult
    {
        throw $this->unavailable();
    }

    public function comparePhotos(AIPhotoComparison $comparison): AIPhotoVerdict
    {
        return AIPhotoVerdict::notChecked($this->key(), 'AI assistance is not enabled for this organization, so this photo was not checked.');
    }

    /**
     * Not read, and said so: a reading row that says why is what the thread
     * shows, rather than an error nobody can act on.
     */
    public function readAttachment(AIAttachment $file, array $hints = []): AIAttachmentReading
    {
        return AIAttachmentReading::notRead(
            $this->key(),
            sprintf('AI assistance is not enabled for this organization, so no vision-capable AI is configured and the %s was not read.', $file->noun()),
        );
    }

    private function unavailable(): AIProviderUnavailableException
    {
        return new AIProviderUnavailableException(
            'AI assistance is not enabled for this organization.'
        );
    }
}
