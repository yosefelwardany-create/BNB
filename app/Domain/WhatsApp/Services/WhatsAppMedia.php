<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Services;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Integrations\Contracts\CarriesMessageFiles;
use App\Domain\Messaging\Support\AttachmentTypes;
use App\Domain\WhatsApp\Exceptions\WhatsAppRequestException;
use App\Domain\WhatsApp\Jobs\DownloadWhatsAppMedia;
use App\Domain\WhatsApp\Support\WhatsApp;

/**
 * A WhatsApp customer's photos and files, read from Meta by media id, and
 * what a reply may carry.
 *
 * A media id is all a message brings. Meta turns it into a download address
 * that lasts a few minutes and opens only with the number's token, so the
 * file is fetched on the queue as it arrives and kept here like any other
 * attachment ({@see DownloadWhatsAppMedia}); Meta
 * itself keeps it for 30 days.
 */
class WhatsAppMedia implements CarriesMessageFiles
{
    /**
     * What a reply may carry: photos WhatsApp shows as photos, and the
     * documents it accepts.
     */
    public const TYPES = [
        'image/jpeg',
        'image/png',
        'application/pdf',
        'text/plain',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    public function __construct(private readonly WhatsAppClient $client) {}

    public function attachmentTypes(): array
    {
        return self::TYPES;
    }

    /** A media id, on a WhatsApp connection: nothing else is opened with its token. */
    public function opensAttachment(ChannelAccount $account, string $reference): bool
    {
        return $account->channel === WhatsApp::CHANNEL && preg_match('/^\d{1,40}$/', $reference) === 1;
    }

    public function fetchAttachment(ChannelAccount $account, string $reference): array
    {
        $token = $account->credential('access_token');

        if (! is_string($token) || $token === '') {
            throw new WhatsAppRequestException('WhatsApp is not connected, so this file cannot be read from WhatsApp now. Connect the number again to open it.');
        }

        try {
            $media = $this->client->get($token, $reference);
        } catch (WhatsAppRequestException $exception) {
            if ($exception->isUnknownObject()) {
                throw new WhatsAppRequestException('WhatsApp no longer has this file: it keeps media for 30 days.');
            }

            throw $exception;
        }

        $size = $media['file_size'] ?? null;

        if (is_numeric($size) && (int) $size > AttachmentTypes::MAX_FETCH_BYTES) {
            throw new WhatsAppRequestException(sprintf(
                'This file is larger than %d MB, so it is not kept here. Open it on WhatsApp.',
                intdiv(AttachmentTypes::MAX_FETCH_BYTES, 1024 * 1024),
            ));
        }

        $url = $media['url'] ?? null;

        if (! is_string($url) || $url === '') {
            throw new WhatsAppRequestException('WhatsApp did not say where this file is. Try again in a minute.', retryable: true);
        }

        $file = $this->client->download($token, $url, AttachmentTypes::MAX_FETCH_BYTES);
        $mime = $media['mime_type'] ?? null;

        return [
            'contents' => $file['contents'],
            'mime_type' => is_string($mime) && $mime !== '' ? trim(explode(';', $mime)[0]) : $file['mime_type'],
            'name' => null,
        ];
    }
}
