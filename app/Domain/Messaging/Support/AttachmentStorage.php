<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Where message files are kept: the `attachments` disk, private.
 *
 * Not the `media` disk the booking websites use. That one is a public
 * Cloudflare R2 bucket in production, every object readable by anyone with
 * its link, which is right for a hero photo and wrong for a guest's passport.
 * This disk has no public link at all: a file is read back only by the
 * inbox's endpoint, after it has checked who is asking.
 *
 * Its own settings (`ATTACHMENTS_DISK`, `ATTACHMENTS_BUCKET` and the rest,
 * see docs/deployment.md), local unless they are set. The server's own disk
 * is replaced at every deploy, so on it uploads do not last, and the composer
 * says so ({@see notice()}).
 */
final class AttachmentStorage
{
    public const DISK = 'attachments';

    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /** On object storage, so files outlast a deploy. */
    public static function isDurable(): bool
    {
        return config('filesystems.disks.'.self::DISK.'.driver') !== 'local';
    }

    /**
     * Why files cannot be kept at all, when the settings are wrong: no bucket
     * named, or the website images' public bucket named. Null when they can.
     */
    public static function problem(): ?string
    {
        $disk = (array) config('filesystems.disks.'.self::DISK, []);

        if (($disk['driver'] ?? null) !== 's3') {
            return null;
        }

        $bucket = (string) ($disk['bucket'] ?? '');

        if ($bucket === '') {
            return 'Files cannot be kept: ATTACHMENTS_BUCKET is not set. Set it to a private bucket on habitat-api.';
        }

        $public = config('filesystems.disks.media.driver') === 's3' ? (string) config('filesystems.disks.media.bucket') : '';

        if ($public !== '' && $bucket === $public) {
            return 'Files cannot be kept: ATTACHMENTS_BUCKET names the website images\' public bucket, where anyone with a link could read a guest\'s passport. Use a separate private bucket.';
        }

        return null;
    }

    /** Why a file kept on the server's own disk cannot be shown any more. */
    public const LOST_IN_DEPLOY = 'This file was kept on the server\'s own disk, and a deploy has since replaced it. Set up the private file bucket (ATTACHMENTS_DISK) so files outlast deploys.';

    /**
     * What the composer says about keeping files, or null when nothing needs
     * saying.
     *
     * @param  bool  $channelKeepsSentFiles  Replies here go through a channel
     *                                       that keeps its own copy of each
     *                                       file (Channex), which is read
     *                                       again if this server's is lost.
     */
    public static function notice(bool $channelKeepsSentFiles = false): ?string
    {
        if (($problem = self::problem()) !== null) {
            return $problem;
        }

        if (self::isDurable()) {
            return null;
        }

        return $channelKeepsSentFiles
            ? 'Files sent to the guest stay available through Channex after a deploy. Files on notes and files not yet sent are kept on the server\'s own disk, which is replaced at every deploy: set ATTACHMENTS_DISK and a private bucket to keep those too.'
            : 'Files are kept on the server\'s own disk, which is replaced at every deploy: a file attached here is lost at the next one. Set ATTACHMENTS_DISK and a private bucket to keep them.';
    }

    /**
     * Whether a kept copy is still where its row says. Asked only of the
     * server's own disk, which a deploy replaces; a bucket keeps what it is
     * given, and asking it would cost a request on every file shown.
     */
    public static function stillHas(string $path): bool
    {
        return self::isDurable() || self::disk()->exists($path);
    }

    /**
     * A new key for a file: under the organisation, and random, so that one
     * cannot be guessed from another or from anything on the message.
     */
    public static function newPath(string $organizationId, string $conversationId): string
    {
        return sprintf('organizations/%s/conversations/%s/%s', $organizationId, $conversationId, Str::random(40));
    }
}
