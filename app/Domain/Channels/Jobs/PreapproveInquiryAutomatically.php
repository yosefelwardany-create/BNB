<?php

declare(strict_types=1);

namespace App\Domain\Channels\Jobs;

use App\Domain\Channels\Services\InquiryAnswers;
use App\Domain\Channels\Services\InquiryAutoApproval;
use App\Domain\Organization\Models\Organization;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Let the property's agent look at one new Airbnb inquiry: pre-approve it,
 * or leave it for a person with why ({@see InquiryAutoApproval::handle()}).
 *
 * Under the inquiry's answer lock, so it never sends while a person is
 * answering the same inquiry; it waits and looks again instead. The inquiry
 * is claimed before anything is sent, so a retry or a second copy of this
 * job finds it claimed and does nothing.
 */
class PreapproveInquiryAutomatically implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 120;

    public function __construct(public string $reservationId, public string $organizationId)
    {
        $this->onQueue(config('pms.queues.default', 'default'));
    }

    public function handle(TenantContext $tenancy, InquiryAutoApproval $approval, InquiryAnswers $answers): void
    {
        $organization = $tenancy->withoutScope(fn (): ?Organization => Organization::query()->find($this->organizationId));

        if ($organization === null) {
            return;
        }

        $tenancy->runAs($organization, function () use ($approval, $answers): void {
            $reservation = Reservation::query()->find($this->reservationId);

            if ($reservation === null) {
                return;
            }

            $lock = $answers->lock($reservation, 110);

            if (! $lock->get()) {
                // Somebody is answering it now; look again once they are done.
                $this->release(30);

                return;
            }

            try {
                $approval->handle($reservation);
            } finally {
                $lock->release();
            }
        });
    }
}
