<?php

declare(strict_types=1);

namespace App\Domain\Operations\PhotoChecks;

use App\Domain\Operations\Support\TaskPhotoStorage;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A photo from the supervisor app, made ready to keep and to compare:
 * upright, at most {@see MAX_EDGE} pixels, and measured for blur and light.
 *
 * Writing it out again also drops everything the camera wrote into the file,
 * the phone's location included. The hash is of the file as it was sent, so
 * the same photo sent twice is recognised.
 *
 * Blur is the variance of the Laplacian, the usual measure of how much fine
 * detail a picture has. A tiled kitchen has more of it than a white wall, so a
 * photo is judged against its own angle's reference photo and only a very low
 * floor applies to all of them.
 */
final class PhotoFile
{
    public const MAX_EDGE = 2048;

    private const MEASURE_EDGE = 1024;

    /** Larger than any phone's ordinary photo; decoding more would exhaust memory. */
    private const MAX_PIXELS = 50_000_000;

    /** Below this there is no detail to compare, whatever the room. */
    private const SHARPNESS_FLOOR = 15.0;

    /** A photo with less than this share of its reference's detail is blurry. */
    private const SHARPNESS_SHARE = 0.4;

    private const DARK = 28.0;

    private function __construct(
        public readonly string $bytes,
        public readonly int $width,
        public readonly int $height,
        public readonly string $sha256,
        public readonly float $sharpness,
        public readonly float $brightness,
    ) {}

    /** @throws ValidationException when it is not a picture that can be opened */
    public static function from(UploadedFile $file): self
    {
        $path = (string) $file->getRealPath();
        $size = @getimagesize($path);

        if ($size === false || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS) {
            throw self::unreadable();
        }

        $sent = (string) file_get_contents($path);
        $image = @imagecreatefromstring($sent);

        if ($image === false) {
            throw self::unreadable();
        }

        // Shrink before turning: a turned copy of a full-size photo would
        // double the memory it takes.
        $image = self::upright(self::shrink($image, self::MAX_EDGE), $path, (int) $size[2]);

        ob_start();
        imagejpeg($image, null, 88);
        $bytes = (string) ob_get_clean();

        [$sharpness, $brightness] = self::measure($image);

        return new self($bytes, imagesx($image), imagesy($image), hash('sha256', $sent), $sharpness, $brightness);
    }

    /**
     * Why this photo has to be taken again, or null when it is good enough.
     */
    public function problem(?float $referenceSharpness = null): ?string
    {
        if ($this->brightness < self::DARK) {
            return 'This photo is too dark. Turn the lights on and take it again.';
        }

        $needed = max(self::SHARPNESS_FLOOR, ($referenceSharpness ?? 0.0) * self::SHARPNESS_SHARE);

        if ($this->sharpness < $needed) {
            return 'This photo is blurry. Hold the phone still, let it focus and take it again.';
        }

        return null;
    }

    /**
     * Keep it, and return where.
     *
     * @return array{disk: string, path: string}
     */
    public function store(string $directory): array
    {
        $disk = TaskPhotoStorage::disk();
        $path = $directory.'/'.TaskPhotoStorage::fileName('jpg');

        abort_unless(Storage::disk($disk)->put($path, $this->bytes) === true, 503, 'The photo could not be saved. Try again.');

        return ['disk' => $disk, 'path' => $path];
    }

    /** A short-lived signed link, the only way a photo is read back. */
    public static function url(?string $disk, ?string $path): ?string
    {
        if ($disk === null || $path === null) {
            return null;
        }

        try {
            return Storage::disk($disk)->temporaryUrl($path, now()->addHour());
        } catch (Throwable) {
            return null;
        }
    }

    private static function shrink(GdImage $image, int $edge): GdImage
    {
        $longest = max(imagesx($image), imagesy($image));

        if ($longest <= $edge) {
            return $image;
        }

        $scale = $edge / $longest;
        $width = max(1, (int) round(imagesx($image) * $scale));
        $height = max(1, (int) round(imagesy($image) * $scale));
        $small = imagecreatetruecolor($width, $height);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $small;
    }

    /** Phones store a turned photo with a note saying which way is up. */
    private static function upright(GdImage $image, string $path, int $type): GdImage
    {
        if ($type !== IMAGETYPE_JPEG || ! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($path);
        $degrees = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => 270,
            8 => 90,
            default => 0,
        };

        $turned = $degrees === 0 ? $image : imagerotate($image, $degrees, 0);

        return $turned === false ? $image : $turned;
    }

    /** @return array{0: float, 1: float} sharpness and mean brightness */
    private static function measure(GdImage $image): array
    {
        $image = self::shrink($image, self::MEASURE_EDGE);
        $width = imagesx($image);
        $height = imagesy($image);
        $rows = [];
        $light = 0;

        for ($y = 0; $y < $height; $y++) {
            $row = [];

            for ($x = 0; $x < $width; $x++) {
                $colour = imagecolorat($image, $x, $y);
                $grey = (((($colour >> 16) & 255) * 299) + ((($colour >> 8) & 255) * 587) + (($colour & 255) * 114)) / 1000;
                $row[] = $grey;
                $light += $grey;
            }

            $rows[] = $row;
        }

        $sum = 0.0;
        $squares = 0.0;
        $count = 0;

        for ($y = 1; $y < $height - 1; $y++) {
            [$above, $here, $below] = [$rows[$y - 1], $rows[$y], $rows[$y + 1]];

            for ($x = 1; $x < $width - 1; $x++) {
                $edge = $above[$x] + $below[$x] + $here[$x - 1] + $here[$x + 1] - 4 * $here[$x];
                $sum += $edge;
                $squares += $edge * $edge;
                $count++;
            }
        }

        $mean = $count === 0 ? 0.0 : $sum / $count;

        return [$count === 0 ? 0.0 : $squares / $count - $mean * $mean, $light / ($width * $height)];
    }

    private static function unreadable(): ValidationException
    {
        return ValidationException::withMessages(['photo' => 'The photo could not be opened. Take it again.']);
    }
}
