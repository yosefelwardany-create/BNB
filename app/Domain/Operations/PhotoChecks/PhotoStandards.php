<?php

declare(strict_types=1);

namespace App\Domain\Operations\PhotoChecks;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Operations\Models\PhotoAngle;
use App\Domain\Operations\Models\PhotoReference;
use App\Domain\Operations\Models\PhotoStandard;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Setting up what an apartment should look like.
 *
 * A reference photo is judged against nothing, so it is the one thing here
 * that can quietly lower the bar: replacing one is a manager's decision, and
 * the old photo is kept.
 */
final class PhotoStandards
{
    public const MAX_ANGLES = 30;

    public function __construct(private readonly AuditLogger $audit) {}

    /** The apartment's standard, made (switched off) if it has none. */
    public function for(Property $property, ?string $unitId): PhotoStandard
    {
        $units = $property->units()->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();

        if ($unitId !== null && ! in_array($unitId, $units, true)) {
            throw ValidationException::withMessages(['unit_id' => 'That unit is not in this property.']);
        }

        if (count($units) > 1 && $unitId === null) {
            throw ValidationException::withMessages(['unit_id' => 'This property has several units. Choose which one.']);
        }

        // One unit is the property itself: bookings may or may not name it.
        $unitId = count($units) > 1 ? $unitId : null;

        return PhotoStandard::query()->firstOrCreate(
            ['property_id' => $property->getKey(), 'unit_id' => $unitId],
            ['organization_id' => $property->organization_id],
        );
    }

    /** @param array<string, mixed> $data */
    public function addAngle(PhotoStandard $standard, array $data): PhotoAngle
    {
        return DB::transaction(function () use ($standard, $data): PhotoAngle {
            PhotoStandard::query()->whereKey($standard->getKey())->lockForUpdate()->first();

            if ($standard->angles()->count() >= self::MAX_ANGLES) {
                throw ValidationException::withMessages(['name' => sprintf('An apartment can have at most %d angles.', self::MAX_ANGLES)]);
            }

            return PhotoAngle::query()->create([
                ...$data,
                'organization_id' => $standard->organization_id,
                'photo_standard_id' => $standard->getKey(),
                'position' => (int) $standard->angles()->max('position') + 1,
            ]);
        });
    }

    /** Remove an angle. Its photos stay with the checks they were taken for. */
    public function removeAngle(PhotoAngle $angle, User $by): void
    {
        DB::transaction(function () use ($angle, $by): void {
            $angle->delete();
            $standard = $angle->standard;

            // Nothing left to check: say so, rather than an "on" that asks for nothing.
            if ($standard->is_active && ! $standard->readyAngles()->exists()) {
                $standard->update(['is_active' => false]);
            }

            $this->audit->record(
                action: 'photo_standard.angle_removed',
                subject: $standard,
                oldValues: ['angle' => $angle->label()],
                description: sprintf('%s removed the angle "%s"', $by->fullName(), $angle->label()),
            );
        });
    }

    /**
     * Take an angle's reference photo.
     *
     * @param  array{pitch?: float|null, roll?: float|null, heading?: float|null}  $pose  how the phone was held
     *
     * @throws ValidationException when it is blurry or dark, or replaces one without the right to
     */
    public function setReference(PhotoAngle $angle, UploadedFile $file, User $by, bool $mayReplace, array $pose = []): PhotoReference
    {
        $photo = PhotoFile::from($file);

        if (($problem = $photo->problem()) !== null) {
            throw ValidationException::withMessages(['photo' => $problem]);
        }

        $stored = null;

        try {
            return DB::transaction(function () use ($angle, $photo, $by, $mayReplace, $pose, &$stored): PhotoReference {
                PhotoAngle::query()->whereKey($angle->getKey())->lockForUpdate()->firstOrFail();
                $current = $angle->reference()->first();

                // The same photo again: a retry on a bad connection.
                if ($current !== null && $current->sha256 === $photo->sha256) {
                    return $current;
                }

                if ($current !== null && ! $mayReplace) {
                    throw ValidationException::withMessages(['photo' => 'This angle already has a reference photo. A manager can replace it.']);
                }

                $stored = $photo->store(sprintf('organizations/%s/photo-standards/%s', $angle->organization_id, $angle->photo_standard_id));
                $current?->update(['retired_at' => now()]);

                $reference = PhotoReference::query()->create([
                    ...$stored,
                    ...$pose,
                    'organization_id' => $angle->organization_id,
                    'photo_angle_id' => $angle->getKey(),
                    'width' => $photo->width,
                    'height' => $photo->height,
                    'sha256' => $photo->sha256,
                    'sharpness' => $photo->sharpness,
                    'taken_by_id' => $by->getKey(),
                ]);

                $this->audit->record(
                    action: $current === null ? 'photo_standard.reference_set' : 'photo_standard.reference_replaced',
                    subject: $angle->standard,
                    oldValues: $current === null ? [] : ['photo_reference_id' => $current->getKey()],
                    newValues: ['photo_reference_id' => $reference->getKey(), 'angle' => $angle->label()],
                    description: sprintf('%s %s the reference photo for "%s"', $by->fullName(), $current === null ? 'took' : 'replaced', $angle->label()),
                );

                return $reference;
            });
        } catch (Throwable $exception) {
            if ($stored !== null) {
                Storage::disk($stored['disk'])->delete($stored['path']);
            }

            throw $exception;
        }
    }

    /** Turn the check on or off for an apartment. On, cleans there close only once it passes. */
    public function setActive(PhotoStandard $standard, bool $active, User $by): PhotoStandard
    {
        if ($active && ! $standard->readyAngles()->exists()) {
            throw ValidationException::withMessages(['is_active' => 'Take at least one reference photo before turning the check on.']);
        }

        if ($standard->is_active === $active) {
            return $standard;
        }

        $standard->update([
            'is_active' => $active,
            ...($active ? ['activated_at' => now(), 'activated_by_id' => $by->getKey()] : []),
        ]);

        return $standard;
    }
}
