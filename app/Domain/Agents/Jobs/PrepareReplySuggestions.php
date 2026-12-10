<?php

declare(strict_types=1);

namespace App\Domain\Agents\Jobs;

use App\Domain\Agents\Services\ReplySuggestions;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Asks the property's agent for three replies to one guest message, off the
 * web request.
 *
 * The service claims the message's row before calling the model, and the row
 * is unique per message, so a hand-off flagged twice or a job delivered twice
 * asks once: the second finds the row taken and stops. A failure is stored on
 * the row with its reason rather than retried — a person is already looking
 * at this thread and can ask again.
 */
class PrepareReplySuggestions implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(
        public readonly string $messageId,
        public readonly string $organizationId,
        public readonly string $trigger,
    ) {
        $this->onQueue(config('pms.queues.ai', 'ai'));
    }

    public function handle(TenantContext $tenancy, ReplySuggestions $suggestions): void
    {
        $organization = $tenancy->withoutScope(
            fn (): ?Organization => Organization::query()->find($this->organizationId),
        );

        if ($organization === null) {
            return;
        }

        $tenancy->runAs($organization, fn () => $suggestions->prepare($this->messageId, $this->trigger));
    }
}
