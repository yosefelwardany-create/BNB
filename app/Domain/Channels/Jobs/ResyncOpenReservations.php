<?php

declare(strict_types=1);

namespace App\Domain\Channels\Jobs;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Services\ReservationStatusSync;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Ask a connection's channel again about each of its open inquiries and
 * requests ({@see ReservationStatusSync::resync()}). Queued from the hourly
 * schedule and from the deploy, so neither waits on the channel.
 */
class ResyncOpenReservations implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $uniqueFor = 1800;

    public function __construct(public readonly string $accountId)
    {
        $this->onQueue(config('pms.queues.channels', 'channels'));
    }

    public function uniqueId(): string
    {
        return $this->accountId;
    }

    public function handle(TenantContext $tenancy, ReservationStatusSync $sync): void
    {
        $account = $tenancy->withoutScope(
            fn (): ?ChannelAccount => ChannelAccount::query()->withoutGlobalScope('organization')->find($this->accountId),
        );
        $organization = $account === null ? null : $tenancy->withoutScope(
            fn (): ?Organization => Organization::query()->find($account->organization_id),
        );

        if ($account === null || $organization === null || $account->status !== ChannelAccount::STATUS_CONNECTED) {
            return;
        }

        $tenancy->runAs($organization, fn (): array => $sync->resync($account));
    }
}
