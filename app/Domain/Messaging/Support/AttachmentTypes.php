<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\MessageAttachment;

/**
 * What a message may carry, and how a file is shown: as a picture or as a
 * file to download.
 *
 * One list, so the upload's check, the composer's file picker and the
 * download's headers cannot disagree about what is a picture.
 */
final class AttachmentTypes
{
    /** Files on one message. */
    public const MAX_FILES = 5;

    /** Per file, for an upload: 10 MB. */
    public const MAX_BYTES = 10 * 1024 * 1024;

    /**
     * A guest's file read from the channel. Larger than an upload because a
     * phone's photo is what it is; refused above this rather than held in
     * memory without end.
     */
    public const MAX_FETCH_BYTES = 25 * 1024 * 1024;

    /**
     * Drawn as a picture, here and in the browser. Deliberately short: SVG
     * can carry script and HEIC does not display in most browsers, so both
     * are files to download.
     */
    public const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /**
     * What a person may attach, by extension and the type it must really be.
     * Photos, PDFs and the common office formats.
     *
     * @var array<string, list<string>>
     */
    public const UPLOADS = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'heic' => ['image/heic', 'image/heif'],
        'heif' => ['image/heif', 'image/heic'],
        'pdf' => ['application/pdf'],
        'txt' => ['text/plain'],
        'csv' => ['text/csv', 'text/plain', 'application/csv'],
        'doc' => ['application/msword', 'application/vnd.ms-office', 'application/octet-stream', 'application/CDFV2'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'xls' => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/octet-stream', 'application/CDFV2'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/vnd.ms-office', 'application/octet-stream', 'application/CDFV2'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
        'odt' => ['application/vnd.oasis.opendocument.text', 'application/zip', 'application/octet-stream'],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip', 'application/octet-stream'],
    ];

    /**
     * The type a file is served as, by extension, when what it really is
     * says no more than "a zip" or "some bytes" (an office file is a zip).
     *
     * @var array<string, string>
     */
    public const SERVED = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'heic' => 'image/heic',
        'heif' => 'image/heif',
        'pdf' => 'application/pdf',
        'txt' => 'text/plain',
        'csv' => 'text/csv',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
    ];

    /** Opened in the browser rather than saved; everything else is a download. */
    public const INLINE_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'];

    /** The extensions the composer's picker offers, as an `accept` list. */
    public static function accept(): string
    {
        return implode(',', array_map(static fn (string $extension): string => '.'.$extension, array_keys(self::UPLOADS)));
    }

    public static function extensionOf(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        $extension = mb_strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return preg_match('/^[a-z0-9]{1,5}$/', $extension) === 1 ? $extension : null;
    }

    /**
     * A picture, a file, or not yet known (a channel's file nobody has opened,
     * whose link says nothing about what it is).
     */
    public static function kindOf(?string $mime, ?string $name): string
    {
        if ($mime !== null && $mime !== '' && $mime !== 'application/octet-stream') {
            return in_array(mb_strtolower($mime), self::IMAGE_MIMES, true)
                ? MessageAttachment::KIND_IMAGE
                : MessageAttachment::KIND_FILE;
        }

        $extension = self::extensionOf($name);

        if ($extension === null) {
            return MessageAttachment::KIND_UNKNOWN;
        }

        return in_array(self::SERVED[$extension] ?? null, self::IMAGE_MIMES, true)
            ? MessageAttachment::KIND_IMAGE
            : MessageAttachment::KIND_FILE;
    }

    /**
     * The type to serve a stored file as: what its bytes are, unless that is
     * only "a zip" or "some bytes" and its name says better.
     */
    public static function servedType(?string $sniffed, ?string $name): string
    {
        $sniffed = $sniffed === null ? null : mb_strtolower($sniffed);
        $byName = self::SERVED[self::extensionOf($name) ?? ''] ?? null;

        if ($sniffed === null || in_array($sniffed, ['application/octet-stream', 'application/zip', 'application/vnd.ms-office', 'application/cdfv2'], true)) {
            return $byName ?? 'application/octet-stream';
        }

        return $sniffed;
    }

    /** Whether an upload's real type is one its extension allows. */
    public static function allowsUpload(?string $extension, ?string $sniffed): bool
    {
        $allowed = self::UPLOADS[$extension ?? ''] ?? null;

        return $allowed !== null && $sniffed !== null && in_array(mb_strtolower($sniffed), array_map('mb_strtolower', $allowed), true);
    }
}
