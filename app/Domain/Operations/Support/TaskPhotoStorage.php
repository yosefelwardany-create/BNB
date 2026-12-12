<?php

declare(strict_types=1);

namespace App\Domain\Operations\Support;

use App\Domain\Messaging\Support\AttachmentStorage;
use Illuminate\Support\Str;

/**
 * Where a turnover's proof photographs are kept.
 *
 * The task photo upload has always used the default disk, which production
 * leaves on the server's own disk (FILESYSTEM_DISK=local in render.yaml): a
 * deploy replaces it and the photographs with it. Proof that a flat was ready
 * is worth keeping, so these go to whichever disk outlasts a deploy:
 *
 *  1. the default disk, when it is object storage (FILESYSTEM_DISK=s3), as
 *     every other task photo does;
 *  2. else the private `attachments` bucket (ATTACHMENTS_DISK), the one the
 *     inbox keeps guests' files in, when it is set up properly;
 *  3. else the server's own disk, and the sheet says plainly that the photos
 *     will not survive the next deploy ({@see notice()}).
 *
 * Neither bucket is public: a photo is read back through the task photo route
 * or a short-lived signed link, after the task policy has said who may see it.
 */
final class TaskPhotoStorage
{
    public static function disk(): string
    {
        $default = (string) config('filesystems.default', 'local');

        if (self::driverOf($default) !== 'local') {
            return $default;
        }

        if (AttachmentStorage::isDurable() && AttachmentStorage::problem() === null) {
            return AttachmentStorage::DISK;
        }

        return $default;
    }

    public static function isDurable(): bool
    {
        return self::driverOf(self::disk()) !== 'local';
    }

    /** What the Mark ready sheet says about keeping photos, or null when nothing needs saying. */
    public static function notice(): ?string
    {
        if (self::isDurable()) {
            return null;
        }

        return 'Photos are kept on the server\'s own disk, which is replaced at every deploy: a photo taken here is lost at the next one. Set ATTACHMENTS_DISK and a private bucket (or FILESYSTEM_DISK=s3) to keep them.';
    }

    /** A folder of the task's own, and a random name, so one photo's key says nothing about another. */
    public static function directory(string $organizationId, string $taskId): string
    {
        return sprintf('organizations/%s/tasks/%s', $organizationId, $taskId);
    }

    public static function fileName(string $extension): string
    {
        return Str::random(40).'.'.$extension;
    }

    private static function driverOf(string $disk): ?string
    {
        $driver = config('filesystems.disks.'.$disk.'.driver');

        return is_string($driver) ? $driver : null;
    }
}
