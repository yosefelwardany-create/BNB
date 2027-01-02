<?php

declare(strict_types=1);

namespace App\Domain\Notifications\Jobs;

use App\Domain\Notifications\Models\Notification;
use App\Domain\Notifications\Services\PhoneAlerts;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Shows one notification on its person's phones; the bell already has it. */
class SendPhoneAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Expo has the receipts ready by then, and keeps them for a day. */
    private const RECEIPT_MINUTES = 15;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [15, 60];

    /** @param array<string, string|null> $data */
    public function __construct(
        public readonly string $notificationId,
        public readonly string $organizationId,
        public readonly array $data,
    ) {
        $this->afterCommit();
    }

    public function handle(TenantContext $tenancy, PhoneAlerts $alerts): void
    {
        $organization = $tenancy->withoutScope(fn (): ?Organization => Organization::query()->find($this->organizationId));

        if ($organization === null) {
            return;
        }

        $receipts = $tenancy->runAs($organization, function () use ($alerts): array {
            $notification = Notification::query()->find($this->notificationId);

            return $notification === null ? [] : $alerts->send($notification, $this->data);
        });

        if ($receipts !== []) {
            ConfirmPhoneAlert::dispatch($receipts, $this->organizationId)->delay(now()->addMinutes(self::RECEIPT_MINUTES));
        }
    }
}
