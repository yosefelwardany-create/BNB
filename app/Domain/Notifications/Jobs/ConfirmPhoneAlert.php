<?php

declare(strict_types=1);

namespace App\Domain\Notifications\Jobs;

use App\Domain\Notifications\Services\PhoneAlerts;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Asks whether Apple or Google took an alert, and forgets phones without the app. */
class ConfirmPhoneAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** @param array<string, string> $receipts receipt id => phone id */
    public function __construct(
        public readonly array $receipts,
        public readonly string $organizationId,
    ) {}

    public function handle(TenantContext $tenancy, PhoneAlerts $alerts): void
    {
        $organization = $tenancy->withoutScope(fn (): ?Organization => Organization::query()->find($this->organizationId));

        if ($organization !== null) {
            $tenancy->runAs($organization, fn () => $alerts->confirm($this->receipts));
        }
    }
}
