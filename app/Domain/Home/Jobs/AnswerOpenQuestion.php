<?php

declare(strict_types=1);

namespace App\Domain\Home\Jobs;

use App\Domain\Home\Models\HomeEntry;
use App\Domain\Home\Services\HomeOpenQuestions;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * One agent's answer to an open question on Home.
 *
 * On the AI queue, because it may call a model. Tried once: a second try
 * could propose the same thing twice, and asking again is one tap.
 */
class AnswerOpenQuestion implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public string $entryId, public string $organizationId)
    {
        $this->onQueue(config('pms.queues.ai', 'ai'));
    }

    public function handle(TenantContext $tenancy, HomeOpenQuestions $questions): void
    {
        $this->with($tenancy, fn (HomeEntry $entry) => $questions->answer($entry));
    }

    public function failed(?Throwable $e): void
    {
        $this->with(app(TenantContext::class), fn (HomeEntry $entry) => app(HomeOpenQuestions::class)->gaveUp($entry));
    }

    /** @param  callable(HomeEntry): void  $do */
    private function with(TenantContext $tenancy, callable $do): void
    {
        $organization = $tenancy->withoutScope(fn (): ?Organization => Organization::query()->find($this->organizationId));

        if ($organization === null) {
            return;
        }

        $tenancy->runAs($organization, function () use ($do): void {
            $entry = HomeEntry::query()->find($this->entryId);

            if ($entry !== null && $entry->status === HomeEntry::PENDING) {
                $do($entry);
            }
        });
    }
}
