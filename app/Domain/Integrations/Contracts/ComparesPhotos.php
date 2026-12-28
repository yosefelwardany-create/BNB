<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Contracts;

use App\Domain\Integrations\DataObjects\AIPhotoComparison;
use App\Domain\Integrations\DataObjects\AIPhotoVerdict;
use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;

/**
 * An AI provider that can compare a photo of a room with a reference photo
 * taken from the same angle.
 *
 * A capability of its own, like {@see ReadsAttachments}: a provider that
 * cannot see answers {@see AIPhotoVerdict::notChecked()} with the reason. It
 * never answers "nothing wrong" about a photo nobody looked at, because that
 * answer closes a clean. One that could and failed throws
 * {@see AIProviderUnavailableException}.
 */
interface ComparesPhotos
{
    public function comparePhotos(AIPhotoComparison $comparison): AIPhotoVerdict;
}
