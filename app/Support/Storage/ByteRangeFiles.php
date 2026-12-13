<?php

declare(strict_types=1);

namespace App\Support\Storage;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A stored file answered the way a browser's video player asks for it: with
 * its real type and in byte ranges (`Range: bytes=…` → 206). Safari will not
 * play a video at all without ranges, and every browser needs them to seek.
 *
 * Laravel's own responses for a disk stream the whole file and ignore
 * `Range`, both on the authorised task photo route and on a signed link to
 * the server's own disk. On a local disk this answers with a file response,
 * which handles ranges itself when the request is prepared; elsewhere a
 * single range is cut from the stream.
 */
final class ByteRangeFiles
{
    /**
     * Serve signed links on every local disk that serves them with byte
     * ranges. Called once at boot.
     */
    public static function serveLocalDisks(): void
    {
        foreach ((array) config('filesystems.disks', []) as $name => $config) {
            if (! is_array($config) || ($config['driver'] ?? null) !== 'local' || ! ($config['serve'] ?? false)) {
                continue;
            }

            $disk = Storage::disk((string) $name);

            if ($disk instanceof FilesystemAdapter) {
                $disk->serveUsing(static fn (Request $request, string $path, array $headers = []): Response => self::respond($disk, $request, $path, $headers));
            }
        }
    }

    /**
     * @param  array<string, string>  $headers
     */
    public static function respond(FilesystemAdapter $disk, Request $request, string $path, array $headers = [], ?string $mimeType = null): Response
    {
        $mimeType ??= $disk->mimeType($path) ?: 'application/octet-stream';
        $headers = ['Content-Type' => $mimeType, 'Accept-Ranges' => 'bytes', 'X-Content-Type-Options' => 'nosniff'] + $headers;

        if ($disk instanceof LocalFilesystemAdapter) {
            // The router prepares the response, which answers `Range`.
            $response = new BinaryFileResponse($disk->path($path), 200, $headers, false, 'inline', false, true);
            $response->headers->set('Content-Type', $mimeType);

            return $response;
        }

        return self::stream($disk, $request, $path, $headers);
    }

    /**
     * One range cut from a stream (object storage behind the authorised
     * route); several ranges, or one that cannot be met, answer the way HTTP
     * says to.
     *
     * @param  array<string, string>  $headers
     */
    private static function stream(FilesystemAdapter $disk, Request $request, string $path, array $headers): Response
    {
        $size = (int) $disk->size($path);
        [$start, $end] = [0, $size - 1];
        $status = 200;

        $range = $request->isMethod('GET') ? (string) $request->headers->get('Range', '') : '';

        if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $match) === 1 && ($match[1] !== '' || $match[2] !== '')) {
            if ($match[1] === '') {
                $start = max(0, $size - (int) $match[2]);
            } else {
                $start = (int) $match[1];
                $end = $match[2] === '' ? $size - 1 : min((int) $match[2], $size - 1);
            }

            if ($start > $end || $start >= $size) {
                return new Response('', 416, ['Content-Range' => 'bytes */'.$size] + $headers);
            }

            $status = 206;
            $headers['Content-Range'] = sprintf('bytes %d-%d/%d', $start, $end, $size);
        }

        $headers['Content-Length'] = (string) max(0, $end - $start + 1);
        $headers['Content-Disposition'] ??= 'inline';

        return new StreamedResponse(static function () use ($disk, $path, $start, $end): void {
            $stream = $disk->readStream($path);

            if (! is_resource($stream)) {
                return;
            }

            if ($start > 0 && (stream_get_meta_data($stream)['seekable'] ?? false) && fseek($stream, $start) === 0) {
                $skip = 0;
            } else {
                $skip = $start;
            }

            while ($skip > 0 && ! feof($stream)) {
                $read = fread($stream, (int) min(8192, $skip));
                $skip -= $read === false ? $skip : strlen($read);
            }

            $left = $end - $start + 1;

            while ($left > 0 && ! feof($stream)) {
                $chunk = fread($stream, (int) min(65536, $left));

                if ($chunk === false || $chunk === '') {
                    break;
                }

                echo $chunk;
                $left -= strlen($chunk);
            }

            fclose($stream);
        }, $status, $headers);
    }
}
