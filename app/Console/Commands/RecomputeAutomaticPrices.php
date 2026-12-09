<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\AutomaticPricing;
use App\Domain\Properties\Models\Property;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * The daily recompute, at each property's own midnight.
 *
 * Scheduled every fifteen minutes and filtered here, because a portfolio
 * spans timezones and "midnight" is a different instant for each property.
 * A property is due when its local date is later than the date of its last
 * midnight run, which means its midnight has passed since then (a run missed
 * while the scheduler was down is made up at the next tick).
 *
 * Idempotent within the day: the run claims the property's local date with
 * one conditional update before it computes anything, so a second tick, an
 * overlapping run or a second server cannot run the same property twice that
 * day. Only properties whose mode is Automatic are even considered; Off and
 * Suggest only are never written to.
 */
class RecomputeAutomaticPrices extends Command
{
    protected $signature = 'pricing:recompute-automatic {--organization= : Restrict to one organization}';

    protected $description = 'Recompute automatic prices for properties whose local midnight has passed';

    public function handle(AutomaticPricing $pricing, TenantContext $tenancy): int
    {
        /** @var Collection<string, Collection<int, PropertyPricing>> $due */
        $due = $tenancy->withoutScope(fn (): Collection => PropertyPricing::query()
            ->acrossOrganizations()
            ->where('mode', PropertyPricing::MODE_AUTOMATIC)
            ->when($this->option('organization') !== null, fn ($q) => $q->where('organization_id', $this->option('organization')))
            ->get()
            ->groupBy('organization_id'));

        $ran = 0;
        $waiting = 0;

        foreach ($due as $organizationId => $settings) {
            $organization = $tenancy->withoutScope(fn (): ?Organization => Organization::query()->find($organizationId));

            if ($organization === null) {
                continue;
            }

            $tenancy->runAs($organization, function () use ($settings, $pricing, &$ran, &$waiting): void {
                foreach ($settings as $row) {
                    $property = Property::query()->find($row->property_id);

                    if ($property === null) {
                        continue;
                    }

                    $today = $pricing->localToday($property)->toDateString();

                    $claimed = PropertyPricing::query()
                        ->whereKey($row->getKey())
                        ->where('mode', PropertyPricing::MODE_AUTOMATIC)
                        ->where(fn ($q) => $q->whereNull('last_midnight_run_on')->orWhere('last_midnight_run_on', '<', $today))
                        ->update(['last_midnight_run_on' => $today]);

                    if ($claimed !== 1) {
                        $waiting++;

                        continue;
                    }

                    $pricing->apply($property, AutomaticPricing::TRIGGER_MIDNIGHT);
                    $ran++;
                }
            });
        }

        $this->components->info(sprintf(
            'Automatic pricing: %d property(ies) recomputed after their local midnight, %d already done today.',
            $ran,
            $waiting,
        ));

        return self::SUCCESS;
    }
}
