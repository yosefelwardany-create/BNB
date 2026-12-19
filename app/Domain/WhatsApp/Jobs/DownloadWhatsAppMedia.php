<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Jobs;

use App\Domain\Messaging\Exceptions\AttachmentUnavailable;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Services\MessageAttachments;
use App\Domain\Messaging\Support\AttachmentEntry;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Keeps a WhatsApp customer's photo or file here as it arrives.
 *
 * Meta gives a message only a media id; the file behind it is read with the
 * number's token and stored like every other attachment
 * ({@see MessageAttachments::open()}), so it opens in the thread without
 * Meta, and after Meta's 30 days. Nothing happens to one already kept. A
 * file that cannot be read now is tried again shortly; one that cannot be
 * read at all stays on the message, and is read again when somebody opens it.
 */
class DownloadWhatsAppMedia implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(
        public readonly string $attachmentId,
        public readonly string $organizationId,
    ) {
        $this->onQueue(config('pms.queues.channels', 'channels'));
    }

    public function handle(TenantContext $tenancy, MessageAttachments $attachments): void
    {
        $organization = $tenancy->withoutScope(
            fn (): ?Organization => Organization::query()->find($this->organizationId),
        );

        if ($organization === null) {
            return;
        }

        $tenancy->runAs($organization, function () use ($attachments): void {
            $row = MessageAttachment::query()->with('conversation')->find($this->attachmentId);

            if ($row === null || $row->conversation === null || $row->isStored()) {
                return;
            }

            try {
                $attachments->open($row->conversation, AttachmentEntry::fromRow($row));
            } catch (AttachmentUnavailable $unavailable) {
                if ($unavailable->retryable && $this->attempts() < $this->tries) {
                    $this->release($this->backoff[$this->attempts() - 1] ?? 120);

                    return;
                }

                Log::info('A WhatsApp file could not be kept here yet.', [
                    'message_attachment_id' => $this->attachmentId,
                    'reason' => $unavailable->getMessage(),
                ]);
            }
        });
    }
}
