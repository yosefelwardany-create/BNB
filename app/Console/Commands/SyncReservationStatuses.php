<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Channels\Jobs\ResyncOpenReservations;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Services\ReservationStatusSync;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Bring every open inquiry and request to book in line with its channel.
 *
 * First, with nothing asked of any channel, an open inquiry whose booking is
 * already here is closed and its conversation moved onto the booking: the
 * rows left as "Inquiry" for guests who had booked. Then, unless --local, each
 * connection's channel is asked again about its open inquiries still ahead:
 * queued with --queue, as the deploy and the hourly schedule run it, so
 * neither waits on a channel. Idempotent: run it as often as you like.
 */
class SyncReservationStatuses extends Command
{
    protected $signature = 'reservations:sync-statuses
        {--local : Only repair from what is stored here; ask no channel}
        {--queue : Ask the channels from the queue rather than now}
        {--account= : One channel connection only}';

    protected $description = 'Close inquiries that were booked and re-read open inquiries from their channels';

    public function handle(TenantContext $tenancy, ReservationStatusSync $sync): int
    {
        $accounts = $tenancy->withoutScope(fn () => ChannelAccount::query()
            ->withoutGlobalScope('organization')
            ->distribution()
            ->when($this->option('account'), fn ($query, $id) => $query->whereKey($id))
            ->get());

        $closed = 0;

        foreach ($accounts as $account) {
            $organization = $tenancy->withoutScope(
                fn (): ?Organization => Organization::query()->find($account->organization_id),
            );

            if ($organization === null) {
                continue;
            }

            $outcome = $tenancy->runAs($organization, fn (): array => $sync->reconcile($account));
            $closed += $outcome['closed'];

            if ($outcome['closed'] > 0) {
                $this->line(sprintf(' <fg=green>closed</> %d booked inquiry(ies) on %s', $outcome['closed'], $account->name));
            }

            if ($this->option('local') || $account->status !== ChannelAccount::STATUS_CONNECTED) {
                continue;
            }

            if ($this->option('queue')) {
                ResyncOpenReservations::dispatch((string) $account->getKey());

                continue;
            }

            $asked = $tenancy->runAs($organization, fn (): array => $sync->resync($account));
            $closed += $asked['closed'];
            $this->line(sprintf(
                ' %s: asked about %d open, %d booked, %d updated, %d failed',
                $account->name, $asked['asked'], $asked['booked'], $asked['updated'], $asked['failed'],
            ));
        }

        $this->components->info(sprintf('%d inquiry(ies) closed as booked.', $closed));

        return self::SUCCESS;
    }
}
