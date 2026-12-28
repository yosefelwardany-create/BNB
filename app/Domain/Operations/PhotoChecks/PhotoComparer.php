<?php

declare(strict_types=1);

namespace App\Domain\Operations\PhotoChecks;

use App\Domain\Integrations\Contracts\ComparesPhotos;
use App\Domain\Integrations\DataObjects\AIPhotoComparison;
use App\Domain\Integrations\DataObjects\AIPhotoVerdict;
use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\PhotoFinding;
use App\Domain\Operations\Models\PhotoShot;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Asks the AI about one photo. What the answer means is
 * {@see PhotoChecks::record()}'s business.
 */
final class PhotoComparer
{
    /** How long damage somebody waved through ("that is wear") stays waved through. */
    private const KNOWN_DAYS = 180;

    private const MAX_KNOWN = 25;

    public function __construct(
        private readonly AIProviderRegistry $providers,
        private readonly PhotoChecks $checks,
    ) {}

    public function compare(string $shotId): void
    {
        $shot = PhotoShot::query()->with(['check', 'check.property', 'angle', 'reference', 'comparedShot'])->find($shotId);

        // Delivered twice, or taken over since: already answered.
        if ($shot === null || $shot->status !== PhotoShot::CHECKING) {
            return;
        }

        try {
            $verdict = $this->ask($shot);
        } catch (AIProviderUnavailableException $unavailable) {
            $verdict = AIPhotoVerdict::notChecked('', $unavailable->getMessage());
        } catch (Throwable $exception) {
            report($exception);
            $verdict = AIPhotoVerdict::notChecked('', 'Something went wrong while checking this photo.');
        }

        $this->checks->record($shot, $verdict);
    }

    private function ask(PhotoShot $shot): AIPhotoVerdict
    {
        $provider = $this->providers->forProperty($shot->check->property);

        // A property's own chat bot cannot see; the platform's AI may.
        if (! $provider instanceof ComparesPhotos) {
            $provider = $this->providers->default();
        }

        if (! $provider instanceof ComparesPhotos) {
            return AIPhotoVerdict::notChecked($provider->key(), sprintf('%s cannot look at photos.', $provider->displayName()));
        }

        $before = $shot->comparedShot ?? $shot->reference;
        $beforeBytes = $before === null ? null : Storage::disk((string) $before->disk)->get((string) $before->path);
        $nowBytes = Storage::disk((string) $shot->disk)->get((string) $shot->path);

        if ($beforeBytes === null || $nowBytes === null) {
            return AIPhotoVerdict::notChecked($provider->key(), $nowBytes === null
                ? 'The photo is no longer in storage.'
                : 'The reference photo is no longer in storage. A manager has to take it again.');
        }

        return $provider->comparePhotos(new AIPhotoComparison(
            purpose: $shot->check->kind === PhotoCheck::CHECKOUT ? AIPhotoComparison::CHECKOUT : AIPhotoComparison::CLEANING,
            before: $beforeBytes,
            now: $nowBytes,
            room: $shot->angle->room,
            angle: $shot->angle->name,
            lookFor: $shot->angle->look_for,
            known: $this->known($shot),
        ));
    }

    /**
     * Damage already on record at this angle, or judged not to be damage, and
     * anything a manager waved through during this very check.
     *
     * @return list<string>
     */
    private function known(PhotoShot $shot): array
    {
        return PhotoFinding::query()
            ->where('photo_angle_id', $shot->photo_angle_id)
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('kind', PhotoFinding::DAMAGE)
                    ->where(fn ($d) => $d->where('status', PhotoFinding::OPEN)
                        ->orWhere(fn ($w) => $w->where('status', PhotoFinding::DISMISSED)->where('created_at', '>=', now()->subDays(self::KNOWN_DAYS)))))
                ->orWhere(fn ($q) => $q->where('photo_check_id', $shot->photo_check_id)->where('status', PhotoFinding::DISMISSED)))
            ->latest('id')
            ->limit(self::MAX_KNOWN)
            ->get()
            ->map(fn (PhotoFinding $finding): string => $finding->location === null ? $finding->note : sprintf('%s (%s)', $finding->note, $finding->location))
            ->all();
    }
}
