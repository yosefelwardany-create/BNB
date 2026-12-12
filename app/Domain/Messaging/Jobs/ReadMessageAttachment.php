<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Jobs;

use App\Domain\Messaging\Services\AttachmentReadings;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Reads one photo or file on a message with the AI, off the web request.
 *
 * Queued when a guest's or the team's file arrives after go-live, or when a
 * person asks for it to be read again. The service claims the attachment's
 * reading row before anything is fetched or asked, and the row is unique per
 * attachment, so a file recorded twice, or a job delivered twice, is read
 * once. A failure is kept on the row with its reason, not retried: the thread
 * shows it, and a person can ask again.
 */
class ReadMessageAttachment implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(
        public readonly string $attachmentId,
        public readonly string $organizationId,
        public readonly bool $manual = false,
    ) {
        $this->onQueue(config('pms.queues.ai', 'ai'));
    }

    public function handle(TenantContext $tenancy, AttachmentReadings $readings): void
    {
        $organization = $tenancy->withoutScope(
            fn (): ?Organization => Organization::query()->find($this->organizationId),
        );

        if ($organization === null) {
            return;
        }

        $tenancy->runAs($organization, fn () => $readings->read($this->attachmentId, $this->manual));
    }
}
