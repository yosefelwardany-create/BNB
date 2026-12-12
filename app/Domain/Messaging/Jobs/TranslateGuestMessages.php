<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Jobs;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\MessageTranslations;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Translates guest messages into the account's language, off the request.
 *
 * Queued after a guest message is saved, and when a thread is opened for its
 * recent messages that have none yet. Newest first, so the message somebody
 * is about to read is the first one done. The same set queued twice while the
 * first is waiting runs once; and each message is translated at most once
 * per language however many jobs name it ({@see MessageTranslations::translate()}).
 *
 * One attempt. A message whose translation fails says so on the message,
 * and is asked for again the next time its thread is opened after a while —
 * retrying in a loop here would only spend more on a model that is down.
 */
class TranslateGuestMessages implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $uniqueFor = 120;

    /**
     * @param  list<string>  $messageIds
     */
    public function __construct(
        public readonly string $organizationId,
        public readonly string $conversationId,
        public readonly array $messageIds,
    ) {
        $this->onQueue(config('pms.queues.default', 'default'));
    }

    public function uniqueId(): string
    {
        $ids = $this->messageIds;
        sort($ids);

        return $this->conversationId.':'.sha1(implode(',', $ids));
    }

    public function handle(TenantContext $tenancy, MessageTranslations $translations): void
    {
        $organization = $tenancy->withoutScope(
            fn (): ?Organization => Organization::query()->find($this->organizationId),
        );

        if ($organization === null || $this->messageIds === []) {
            return;
        }

        $tenancy->runAs($organization, function () use ($translations): void {
            // Read once for its per-chat choice, not once per message.
            $conversation = Conversation::query()->find($this->conversationId);

            if ($conversation === null) {
                return;
            }

            $messages = Message::query()
                ->where('conversation_id', $this->conversationId)
                ->whereKey($this->messageIds)
                ->orderByDesc('created_at')
                ->get();

            foreach ($messages as $message) {
                $translations->translate($message, $conversation);
            }
        });
    }
}
