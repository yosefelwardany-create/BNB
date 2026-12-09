<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Accounting\Services\ExchangeRateFetcher;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fetches each account's daily exchange rates from its chosen source.
 *
 * Twice a day from the scheduler, after both sources publish: the Bank of
 * Canada around 16:30 Toronto time, the ECB around 16:00 Frankfurt time. The
 * second run is a retry, not a second rate: the fetch is idempotent, so a run
 * that finds the same publication date changes nothing, and a run after a
 * failure picks the day up.
 *
 * An account on manual rates is skipped. A suspended or cancelled account
 * still gets its rates: they cost nothing, and the account is readable again
 * the day it is reinstated. One account's failure never stops the next; what
 * went wrong is recorded on that account (Settings > Currencies shows it), and
 * every rate already stored is kept.
 */
class FetchExchangeRates extends Command
{
    protected $signature = 'currencies:fetch-rates
        {--organization= : Restrict to one organization}';

    protected $description = 'Fetch the day’s exchange rates for every account from its chosen source';

    public function handle(ExchangeRateFetcher $fetcher, TenantContext $tenancy): int
    {
        $organizations = $tenancy->withoutScope(function (): Collection {
            $query = Organization::query()->orderBy('created_at');

            if ($this->option('organization') !== null) {
                $query->whereKey($this->option('organization'));
            }

            return $query->get();
        });

        $recorded = 0;
        $failed = 0;

        foreach ($organizations as $organization) {
            try {
                $outcome = $fetcher->fetch($organization);
            } catch (Throwable $e) {
                // A fault of ours rather than the source's. Logged without the
                // request, and the next account still runs.
                Log::error('Exchange rates could not be fetched for an account.', [
                    'organization_id' => $organization->getKey(),
                    'exception_type' => $e::class,
                    'error' => Str::limit($e->getMessage(), 300),
                ]);
                $failed++;

                continue;
            }

            $recorded += count($outcome->recorded);
            $failed += $outcome->failed() ? 1 : 0;

            $this->line(sprintf('%s: %s', $organization->name, $outcome->summary()));
        }

        $this->components->info(sprintf(
            'Exchange rates: %d recorded; %d account(s) had something that could not be fetched.',
            $recorded,
            $failed,
        ));

        return self::SUCCESS;
    }
}
