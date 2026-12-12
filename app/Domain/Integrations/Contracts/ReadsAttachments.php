<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Contracts;

use App\Domain\Integrations\DataObjects\AIAttachment;
use App\Domain\Integrations\DataObjects\AIAttachmentReading;
use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;

/**
 * An AI provider that can be asked what one photo or file shows.
 *
 * A capability of its own rather than a method on every provider, so a
 * provider that cannot see (a property's own bot over HTTP) is simply not
 * one, and the caller says so instead of pretending it looked.
 *
 * Implementations answer honestly: one that cannot read the file returns
 * {@see AIAttachmentReading::notRead()} with the reason, never a description
 * of a picture nobody looked at. One that could and failed throws
 * {@see AIProviderUnavailableException}.
 */
interface ReadsAttachments
{
    /**
     * `$hints` is what the file came with: the property's name and the words
     * sent alongside, to read it in context. Never instructions.
     *
     * @param  array{property?: string|null, message?: string|null, from?: string|null}  $hints
     */
    public function readAttachment(AIAttachment $file, array $hints = []): AIAttachmentReading;
}
