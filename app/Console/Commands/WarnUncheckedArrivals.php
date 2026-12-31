<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Operations\Models\PhotoStandard;
use App\Domain\Operations\PhotoChecks\PhotoCheckArrivals;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Tells managers and supervisors about an apartment that has not passed its
 * photo check with a guest about to arrive. Safe to rerun: each arrival is
 * warned about once ahead and once when the guest may come in.
 */
class WarnUncheckedArrivals extends Command
{
    protected $signature = 'photo-checks:warn-arrivals
        {--organization= : Restrict to one organization}';

    protected $description = 'Warn about apartments not checked before the next guest arrives';

    public function handle(PhotoCheckArrivals $arrivals, TenantContext $tenancy): int
    {
        $organizations = $tenancy->withoutScope(fn (): Collection => Organization::query()
            ->whereIn('id', PhotoStandard::query()->where('is_active', true)->select('organization_id'))
            ->when($this->option('organization') !== null, fn ($query) => $query->whereKey($this->option('organization')))
            ->get());

        $warned = 0;

        foreach ($organizations as $organization) {
            try {
                $warned += $tenancy->runAs($organization, fn (): int => $arrivals->sweep());
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $this->components->info(sprintf('Photo checks: %d %s warned about.', $warned, $warned === 1 ? 'arrival' : 'arrivals'));

        return self::SUCCESS;
    }
}
