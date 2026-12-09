<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Jobs;

use App\Domain\Organization\Models\Organization;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Services\ReviewAutoReplies;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Let the bot look at one new review: draft a reply, then post it or queue
 * it for a person ({@see ReviewAutoReplies::handle()}).
 *
 * On the AI queue, because drafting calls a model. Tried once: the review
 * is claimed before anything is drafted, so a retry would find it claimed
 * and do nothing, and a reply is never posted twice by a retry.
 */
class ConsiderReviewReply implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public string $reviewId, public string $organizationId)
    {
        $this->onQueue(config('pms.queues.ai', 'ai'));
    }

    public function handle(TenantContext $tenancy, ReviewAutoReplies $replies): void
    {
        $organization = $tenancy->withoutScope(fn (): ?Organization => Organization::query()->find($this->organizationId));

        if ($organization === null) {
            return;
        }

        $tenancy->runAs($organization, function () use ($replies): void {
            $review = Review::query()->find($this->reviewId);

            if ($review !== null) {
                $replies->handle($review);
            }
        });
    }
}
