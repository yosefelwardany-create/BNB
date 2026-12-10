<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Services\ConversationClassifier;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Files existing threads under the inbox's topics.
 *
 * New guest messages are classified as they arrive; this fills in the threads
 * that were already there, and any that were missed. Safe to run again: a
 * thread already classified since its last guest message is skipped unless
 * --force is given, and classifying only ever writes the thread's own topic
 * columns. It sends nothing, flags nothing for a person, notifies nobody.
 *
 * A thread filed before the inbox kept the words behind each topic gets them
 * here too, without being filed again: the word rules are read first, which
 * costs nothing, and only a topic the AI filed goes back to the AI for its
 * words (never with --no-ai). Once looked at, it is not looked at again.
 */
class ClassifyThreads extends Command
{
    protected $signature = 'messages:classify-threads
        {--organization= : Only this account (its id)}
        {--force : Classify again even if nothing new was written}
        {--no-ai : Word rules only, even when an AI provider is live}';

    protected $description = 'File existing conversations under the inbox topics (money claim, complaint, ...)';

    public function handle(TenantContext $tenancy, ConversationClassifier $classifier): int
    {
        $organizations = $tenancy->withoutScope(fn () => Organization::query()
            ->when($this->option('organization'), fn ($query, $id) => $query->whereKey($id))
            ->orderBy('id')
            ->get());

        $done = 0;
        $filed = 0;
        $marked = 0;

        foreach ($organizations as $organization) {
            $tenancy->runAs($organization, function () use ($classifier, &$done, &$filed, &$marked): void {
                Conversation::query()
                    ->with('reservation')
                    ->when(! $this->option('force'), fn ($query) => $query->where(fn ($due) => $due
                        ->whereNull('classified_at')
                        ->orWhereColumn('classified_at', '<', 'last_inbound_at')
                        // Filed before the words behind its topics were kept.
                        ->orWhere(fn ($unmarked) => $unmarked
                            ->whereNull('topic_evidence')
                            ->whereRaw("jsonb_array_length(coalesce(topics, '[]'::jsonb)) > 0"))))
                    ->chunkById(200, function ($conversations) use ($classifier, &$done, &$filed, &$marked): void {
                        foreach ($conversations as $conversation) {
                            if ($this->onlyUnmarked($conversation)) {
                                $classifier->recordEvidence($conversation, useAi: ! $this->option('no-ai'));
                                $marked++;

                                continue;
                            }

                            $classifier->classify($conversation, useAi: ! $this->option('no-ai'));
                            $done++;
                            $filed += $conversation->topics === [] ? 0 : 1;
                        }
                    });
            });
        }

        $this->info(sprintf('Classified %d threads; %d filed under at least one topic.', $done, $filed));
        $this->info(sprintf('Marked the words behind the topics of %d threads filed earlier.', $marked));

        return self::SUCCESS;
    }

    /** Filed, and filed since its last guest message, but without its words. */
    private function onlyUnmarked(Conversation $conversation): bool
    {
        return ! $this->option('force')
            && $conversation->classified_at !== null
            && ($conversation->last_inbound_at === null || $conversation->classified_at->greaterThanOrEqualTo($conversation->last_inbound_at))
            && $conversation->topic_evidence === null;
    }
}
