<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Jobs;

use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\Services\AutomaticPricing;
use App\Domain\Properties\Models\Property;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Recompute one property's automatic prices, off the request that asked.
 *
 * Queued after a booking or a cancellation, so the guest's reservation never
 * waits on 180 nights of pricing. Unique per property until it starts: the
 * created-then-confirmed pair a booking raises, or a burst of imported
 * bookings, becomes one recompute that sees all of them.
 *
 * {@see AutomaticPricing::apply()} re-reads the mode itself, so a property
 * switched off while this waited is left alone.
 */
class RecomputeAutomaticPricing implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly string $organizationId,
        public readonly string $propertyId,
        public readonly string $trigger = AutomaticPricing::TRIGGER_BOOKING,
    ) {}

    public function uniqueId(): string
    {
        return $this->propertyId;
    }

    public function handle(AutomaticPricing $pricing, TenantContext $tenancy): void
    {
        $organization = $tenancy->withoutScope(fn (): ?Organization => Organization::query()->find($this->organizationId));

        if ($organization === null) {
            return;
        }

        $tenancy->runAs($organization, function () use ($pricing): void {
            $property = Property::query()->find($this->propertyId);

            if ($property !== null) {
                $pricing->apply($property, $this->trigger);
            }
        });
    }
}
