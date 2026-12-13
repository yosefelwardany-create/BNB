<?php

declare(strict_types=1);

namespace App\Domain\Operations\CleanerPortal;

use Closure;
use finfo;
use Illuminate\Http\UploadedFile;

/**
 * What a cleaner's phone may send as a photo or a video, judged by the file's
 * contents (its magic bytes), never by its name or the type the browser
 * claims.
 *
 * The limits fit the deploy: PHP accepts uploads up to 110 MB
 * (docker/php.ini), and a video is capped at 100 MB and ten minutes. On most
 * phones that is three to five minutes of 1080p; a 4K walkthrough runs out
 * sooner, which the portal says before it uploads.
 */
final class MediaRules
{
    public const IMAGE_MAX_MB = 12;

    public const VIDEO_MAX_MB = 100;

    public const VIDEO_MAX_SECONDS = 600;

    public const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'];

    public const VIDEO_TYPES = ['video/mp4', 'video/quicktime', 'video/webm'];

    /** Where a piece of media belongs in the story of a turnover. */
    public const STAGES = ['before', 'after', 'damage', 'issue', 'supplies', 'left_behind', 'ready'];

    /**
     * A validation rule for one file: a photo up to 12 MB or a video up to
     * 100 MB, by what the file really is.
     *
     * @return list<mixed>
     */
    public static function file(): array
    {
        return ['file', self::check()];
    }

    /** An image only (a poster, a supply photo). @return list<mixed> */
    public static function image(): array
    {
        return ['file', function (string $attribute, mixed $value, Closure $fail): void {
            if (! $value instanceof UploadedFile || self::typeOf($value) !== 'image') {
                $fail('Choose a photo: JPEG, PNG, WebP or HEIC.');

                return;
            }

            if ($value->getSize() > self::IMAGE_MAX_MB * 1024 * 1024) {
                $fail(sprintf('A photo can be at most %d MB.', self::IMAGE_MAX_MB));
            }
        }];
    }

    /** "image", "video", or null for anything else. */
    public static function typeOf(UploadedFile $file): ?string
    {
        $mime = self::sniff($file);

        return match (true) {
            in_array($mime, self::IMAGE_TYPES, true) => 'image',
            in_array($mime, self::VIDEO_TYPES, true) => 'video',
            default => null,
        };
    }

    /**
     * The type the file's own bytes declare (libmagic), never the name or the
     * type the browser sent.
     */
    public static function sniff(UploadedFile $file): ?string
    {
        $path = $file->getRealPath();

        if (! is_string($path) || $path === '' || ! is_readable($path)) {
            return null;
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);

        return is_string($mime) ? strtolower($mime) : null;
    }

    /**
     * The file's sniffed type and the extension to store it under.
     *
     * @return array{0: string|null, 1: string}
     */
    public static function storedAs(UploadedFile $file): array
    {
        $mime = self::sniff($file);

        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/heic', 'image/heic-sequence' => 'heic',
            'image/heif', 'image/heif-sequence' => 'heif',
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            'video/webm' => 'webm',
            default => strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'bin'),
        };

        return [$mime ?? $file->getMimeType(), $extension];
    }

    /** @return array{image_max_mb: int, video_max_mb: int, video_max_seconds: int} */
    public static function limits(): array
    {
        return [
            'image_max_mb' => self::IMAGE_MAX_MB,
            'video_max_mb' => self::VIDEO_MAX_MB,
            'video_max_seconds' => self::VIDEO_MAX_SECONDS,
        ];
    }

    private static function check(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! $value instanceof UploadedFile) {
                $fail('Choose a photo or a video.');

                return;
            }

            $type = self::typeOf($value);

            if ($type === null) {
                $fail('Only photos (JPEG, PNG, WebP, HEIC) and videos (MP4, MOV, WebM) can be added.');

                return;
            }

            $limit = ($type === 'video' ? self::VIDEO_MAX_MB : self::IMAGE_MAX_MB) * 1024 * 1024;

            if ($value->getSize() > $limit) {
                $fail($type === 'video'
                    ? sprintf('A video can be at most %d MB. Record a shorter clip, or in 1080p rather than 4K.', self::VIDEO_MAX_MB)
                    : sprintf('A photo can be at most %d MB.', self::IMAGE_MAX_MB));
            }
        };
    }
}
