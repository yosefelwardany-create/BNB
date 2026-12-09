<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Jobs;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Services\ConversationClassifier;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Files one thread under the inbox's topics, off the web request.
 *
 * Queued whenever a guest writes, from the channel import as much as from the
 * app, so a burst of messages in one thread is classified once: the job is
 * unique per thread for a minute, and a thread already classified since its
 * last guest message is left alone.
 */
class ClassifyConversation implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $uniqueFor = 60;

    public function __construct(
        public readonly string $conversationId,
        public readonly string $organizationId,
    ) {
        $this->onQueue(config('pms.queues.default', 'default'));
    }

    public function uniqueId(): string
    {
        return $this->conversationId;
    }

    public function handle(TenantContext $tenancy, ConversationClassifier $classifier): void
    {
        $organization = $tenancy->withoutScope(
            fn (): ?Organization => Organization::query()->find($this->organizationId),
        );

        if ($organization === null) {
            return;
        }

        $tenancy->runAs($organization, function () use ($classifier): void {
            $conversation = Conversation::query()->with('reservation')->find($this->conversationId);

            if ($conversation === null) {
                return;
            }

            $current = $conversation->classified_at !== null
                && ($conversation->last_inbound_at === null || $conversation->classified_at->greaterThanOrEqualTo($conversation->last_inbound_at));

            if (! $current) {
                $classifier->classify($conversation);
            }
        });
    }
}
