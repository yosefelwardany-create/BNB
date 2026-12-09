<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Jobs;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Organization\Models\Organization;
use App\Domain\Reviews\Services\ChannelReviewImporter;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Bring a connection's reviews in now, rather than at the next hourly pull.
 *
 * For a channel saying a review arrived or changed (Channex's `review` and
 * `updated_review` webhooks). With a review id only that review is read; with
 * a property id only that Channex property's reviews; with neither, the whole
 * connection. Importing is idempotent on the channel's review id, so a
 * webhook and the hourly pull meeting on the same review store it once.
 *
 * From a Channex webhook body:
 *
 *     ImportChannelReviews::dispatch(
 *         $account->getKey(),
 *         $body['payload']['id'] ?? null,     // the review
 *         $body['property_id'] ?? null,       // the Channex property
 *     );
 */
class ImportChannelReviews implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(
        public readonly string $channelAccountId,
        public readonly ?string $externalReviewId = null,
        public readonly ?string $externalPropertyId = null,
    ) {
        $this->onQueue(config('pms.queues.channels', 'channels'));
    }

    public function handle(TenantContext $tenancy, ChannelReviewImporter $importer): void
    {
        $account = $tenancy->withoutScope(
            fn (): ?ChannelAccount => ChannelAccount::query()->withoutGlobalScope('organization')->find($this->channelAccountId),
        );
        $organization = $account === null ? null : $tenancy->withoutScope(
            fn (): ?Organization => Organization::query()->find($account->organization_id),
        );

        if ($account === null || $organization === null || ! $account->isConnected()) {
            return;
        }

        $tenancy->runAs($organization, fn (): array => $importer->importNow(
            $account,
            $this->externalReviewId,
            $this->externalPropertyId,
        ));
    }
}
