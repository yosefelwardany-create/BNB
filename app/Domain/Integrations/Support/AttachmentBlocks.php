<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Support;

use App\Domain\Integrations\DataObjects\AIAttachment;
use Throwable;
use ZipArchive;

/**
 * Photos and files as the content blocks a vision-capable model reads, within
 * the limits of one request.
 *
 * ## The limits, and why
 *
 *  - {@see MAX_IMAGES} pictures and {@see MAX_PDFS} PDFs per request, the
 *    newest first. A thread of thirty holiday snaps is not thirty pictures'
 *    worth of tokens on every draft: the older ones go as what an earlier
 *    reading saw (their text), or by name.
 *  - A picture over {@see MAX_IMAGE_BYTES} or a PDF over
 *    {@see MAX_PDF_BYTES} is not sent: the API refuses them, and refusing the
 *    whole draft over one file would be worse than naming it.
 *  - A picture longer than {@see MAX_IMAGE_EDGE} on its long edge is scaled
 *    down first, with GD, where the server has it: the model reads pictures at
 *    about that size anyway, so a phone's 12-megapixel photo is mostly upload
 *    time. Without GD it is sent as it is if it is under the byte limit, and
 *    named with the reason if it is not.
 *  - The same bytes twice in one request (a photo forwarded back, the same
 *    file on two messages) are sent once.
 *  - Anything else is named, not guessed at: "the guest sent a .heic file the
 *    agent could not read". Plain text and CSV go as text; a Word document's
 *    words are read out of it where the server can open it.
 *
 * Encoding happens here, when the request is built, and nowhere earlier: the
 * bytes travel through the platform raw and are never stored as base64.
 */
final class AttachmentBlocks
{
    public const MAX_IMAGES = 4;

    public const MAX_PDFS = 2;

    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    public const MAX_PDF_BYTES = 10 * 1024 * 1024;

    public const MAX_IMAGE_EDGE = 1568;

    /** Text read out of a file is cut here: a spreadsheet export is not a novel. */
    public const MAX_TEXT_CHARS = 8000;

    /**
     * What each file becomes in the request, by its index in `$files`.
     *
     * `sent` is whether its content (picture, PDF, or text read out of it)
     * is in the blocks; when it is not, `note` says why, in a sentence.
     *
     * @param  list<AIAttachment>  $files  oldest first, as they were sent
     * @return array<int, array{blocks: list<array<string, mixed>>, sent: bool, note: string|null}>
     */
    public static function plan(array $files): array
    {
        $images = 0;
        $pdfs = 0;
        $seen = [];
        $plan = [];

        // Newest first: the limits keep the latest pictures, not the oldest.
        for ($index = count($files) - 1; $index >= 0; $index--) {
            $plan[$index] = self::one($files[$index], $images, $pdfs, $seen);
        }

        ksort($plan);

        return $plan;
    }

    /**
     * The words in a text file, CSV or Word document, cut to length; null for
     * anything else or what cannot be opened here.
     */
    public static function textOf(AIAttachment $file): ?string
    {
        if (! $file->hasBytes()) {
            return null;
        }

        $type = mb_strtolower((string) $file->mediaType);
        $extension = $file->extension();
        $text = null;

        if (in_array($type, ['text/plain', 'text/csv', 'application/csv'], true) || in_array($extension, ['txt', 'csv'], true)) {
            $text = (string) $file->bytes;
        } elseif ($extension === 'docx' && class_exists(ZipArchive::class)) {
            $text = self::docxText((string) $file->bytes);
        }

        if ($text === null) {
            return null;
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
        }

        $text = trim((string) preg_replace("/\n{3,}/", "\n\n", str_replace("\r\n", "\n", $text)));

        if ($text === '') {
            return null;
        }

        return mb_strlen($text) > self::MAX_TEXT_CHARS
            ? mb_substr($text, 0, self::MAX_TEXT_CHARS).'… (cut here)'
            : $text;
    }

    /**
     * A picture fit to send: its bytes and type, scaled down if it is larger
     * than it needs to be, or the reason it cannot be sent.
     *
     * @return array{0: string, 1: string}|string
     */
    public static function image(AIAttachment $file): array|string
    {
        $bytes = (string) $file->bytes;
        $size = @getimagesizefromstring($bytes);

        if ($size === false) {
            return 'it could not be opened as a picture';
        }

        $tooHeavy = strlen($bytes) > self::MAX_IMAGE_BYTES;
        $tooLarge = max((int) $size[0], (int) $size[1]) > self::MAX_IMAGE_EDGE;

        if (! $tooHeavy && ! $tooLarge) {
            return [$bytes, mb_strtolower((string) $file->mediaType)];
        }

        $scaled = self::scaleDown($bytes, (int) $size[0], (int) $size[1]);

        if ($scaled !== null && strlen($scaled) <= self::MAX_IMAGE_BYTES) {
            return [$scaled, 'image/jpeg'];
        }

        if ($tooHeavy) {
            return 'it is over 5 MB and could not be made smaller here';
        }

        // Large but light: the model scales it itself.
        return [$bytes, mb_strtolower((string) $file->mediaType)];
    }

    /**
     * @param  array<string, true>  $seen
     * @return array{blocks: list<array<string, mixed>>, sent: bool, note: string|null}
     */
    private static function one(AIAttachment $file, int &$images, int &$pdfs, array &$seen): array
    {
        $label = self::label($file);

        if (! $file->hasBytes()) {
            return self::fallback($file, $label, $file->note);
        }

        $hash = sha1((string) $file->bytes);

        if (isset($seen[$hash])) {
            return ['blocks' => [self::text($label.' — the same file as another one in this conversation, which is shown there.')], 'sent' => true, 'note' => null];
        }

        if ($file->isImage()) {
            if ($images >= self::MAX_IMAGES) {
                return self::fallback($file, $label, sprintf('not shown: only the newest %d photos are sent with each request', self::MAX_IMAGES));
            }

            $prepared = self::image($file);

            if (is_string($prepared)) {
                return self::fallback($file, $label, $prepared);
            }

            $images++;
            $seen[$hash] = true;

            return ['blocks' => [
                self::text($label),
                ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $prepared[1], 'data' => base64_encode($prepared[0])]],
            ], 'sent' => true, 'note' => null];
        }

        if ($file->isPdf()) {
            if ($pdfs >= self::MAX_PDFS) {
                return self::fallback($file, $label, sprintf('not shown: only the newest %d PDFs are sent with each request', self::MAX_PDFS));
            }

            if (strlen((string) $file->bytes) > self::MAX_PDF_BYTES) {
                return self::fallback($file, $label, 'it is over 10 MB, too large to read here');
            }

            $pdfs++;
            $seen[$hash] = true;

            return ['blocks' => [
                self::text($label),
                ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => base64_encode((string) $file->bytes)], 'title' => mb_substr($file->filename, 0, 200)],
            ], 'sent' => true, 'note' => null];
        }

        $text = self::textOf($file);

        if ($text !== null) {
            $seen[$hash] = true;

            return ['blocks' => [self::text($label.":\n".$text)], 'sent' => true, 'note' => null];
        }

        return self::fallback($file, $label, null);
    }

    /**
     * What is known instead of the content: an earlier reading, or the name
     * and the reason, said plainly so the model does not guess.
     *
     * @return array{blocks: list<array<string, mixed>>, sent: bool, note: string}
     */
    private static function fallback(AIAttachment $file, string $label, ?string $reason): array
    {
        $note = $reason ?? self::unreadable($file);

        if ($file->text !== null && trim($file->text) !== '') {
            return ['blocks' => [self::text(sprintf('%s (%s). What an earlier reading of it saw: %s', $label, $note, trim($file->text)))], 'sent' => false, 'note' => $note];
        }

        return ['blocks' => [self::text(sprintf('%s — %s. Its content is not available to you: do not guess what it shows.', $label, $note))], 'sent' => false, 'note' => $note];
    }

    /** "The guest sent a .heic file the agent could not read." */
    public static function unreadable(AIAttachment $file): string
    {
        $extension = $file->extension();

        return sprintf(
            '%s sent %s the agent could not read',
            ucfirst($file->from()),
            $extension === null ? 'a file' : sprintf('a .%s file', $extension),
        );
    }

    private static function label(AIAttachment $file): string
    {
        return sprintf('[%s from %s: %s]', ucfirst($file->noun()), $file->from(), mb_substr($file->filename, 0, 200));
    }

    /** @return array{type: 'text', text: string} */
    private static function text(string $text): array
    {
        return ['type' => 'text', 'text' => $text];
    }

    /** A JPEG no longer than the long edge allows, or null without GD. */
    private static function scaleDown(string $bytes, int $width, int $height): ?string
    {
        if (! function_exists('imagecreatefromstring') || $width < 1 || $height < 1) {
            return null;
        }

        try {
            $source = @imagecreatefromstring($bytes);

            if ($source === false) {
                return null;
            }

            $scale = min(1, self::MAX_IMAGE_EDGE / max($width, $height));
            $target = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
            imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
            imagecopyresampled($target, $source, 0, 0, 0, 0, imagesx($target), imagesy($target), $width, $height);

            ob_start();
            imagejpeg($target, null, 85);

            return (string) ob_get_clean();
        } catch (Throwable) {
            return null;
        }
    }

    private static function docxText(string $bytes): ?string
    {
        $path = tempnam(sys_get_temp_dir(), 'docx');

        if ($path === false) {
            return null;
        }

        try {
            file_put_contents($path, $bytes);
            $zip = new ZipArchive;

            if ($zip->open($path) !== true) {
                return null;
            }

            $xml = $zip->getFromName('word/document.xml');
            $zip->close();

            if (! is_string($xml)) {
                return null;
            }

            $xml = str_replace(['</w:p>', '<w:tab/>', '<w:br/>'], ["\n", "\t", "\n"], $xml);

            return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
        } catch (Throwable) {
            return null;
        } finally {
            @unlink($path);
        }
    }
}
