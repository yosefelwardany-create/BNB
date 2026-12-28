<?php

declare(strict_types=1);

namespace App\Domain\Operations\Jobs;

use App\Domain\Operations\PhotoChecks\PhotoChecks;
use App\Domain\Operations\PhotoChecks\PhotoComparer;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Compares one live photo with its angle's reference photo, off the web
 * request.
 *
 * Tried once. A failure is kept on the photo with its reason, where the
 * supervisor sees it and can ask again; it never counts as a pass.
 */
class ComparePhotoShot implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(
        public readonly string $shotId,
        public readonly string $organizationId,
    ) {
        $this->onQueue(config('pms.queues.ai', 'ai'));
        $this->afterCommit();
    }

    public function handle(TenantContext $tenancy, PhotoComparer $comparer): void
    {
        $this->inOrganization($tenancy, fn () => $comparer->compare($this->shotId));
    }

    /** Killed or timed out: say so on the photo rather than leave it "checking". */
    public function failed(?Throwable $exception): void
    {
        $this->inOrganization(app(TenantContext::class), fn () => app(PhotoChecks::class)->couldNotCheck($this->shotId, 'The check did not finish.'));
    }

    private function inOrganization(TenantContext $tenancy, callable $work): void
    {
        $organization = $tenancy->withoutScope(fn (): ?Organization => Organization::query()->find($this->organizationId));

        if ($organization !== null) {
            $tenancy->runAs($organization, $work);
        }
    }
}
