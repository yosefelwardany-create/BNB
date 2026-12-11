<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\MessageTranslations;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Translates older guest messages, for whoever wants their history in the
 * account's language without opening each thread.
 *
 * Opt-in and never scheduled. The inbox translates new guest messages as
 * they land and a thread's recent ones when it is opened; this is the rest,
 * and every message it translates is a request to a model, so it asks for an
 * account and a window and stops at a limit. `--dry-run` counts without
 * asking anything. Safe to run again: a message already answered for the
 * account's language is skipped. Writes only `metadata.translation` on guest
 * messages; sends nothing, flags nothing, notifies nobody.
 */
class TranslateGuestMessages extends Command
{
    protected $signature = 'messages:translate
        {--organization= : The account (its id); required}
        {--days=30 : Only guest messages from the last this many days}
        {--limit=200 : Translate at most this many messages}
        {--dry-run : Count what would be translated, and translate nothing}';

    protected $description = 'Translate older guest messages into the account\'s language (opt-in, costs model calls)';

    public function handle(TenantContext $tenancy, MessageTranslations $translations): int
    {
        $id = $this->option('organization');
        $organization = is_string($id) && $id !== ''
            ? $tenancy->withoutScope(fn (): ?Organization => Organization::query()->find($id))
            : null;

        if ($organization === null) {
            $this->error('Name the account with --organization=<id>. This command is never run for every account at once.');

            return self::FAILURE;
        }

        $days = max(1, (int) $this->option('days'));
        $limit = max(1, (int) $this->option('limit'));
        $dry = (bool) $this->option('dry-run');

        return $tenancy->runAs($organization, function () use ($translations, $organization, $days, $limit, $dry): int {
            $target = $translations->target($organization);

            if ($target === null) {
                $this->warn('This account does not translate guest messages (Settings, Translation).');

                return self::SUCCESS;
            }

            if (! $dry && ! $translations->available()) {
                $this->warn('Translation unavailable: '.$translations->unavailableReason());

                return self::FAILURE;
            }

            $due = 0;
            $counts = ['translated' => 0, 'same_language' => 0, 'failed' => 0, 'skipped' => 0];

            Message::query()
                ->where('direction', Message::INBOUND)
                ->where('is_internal_note', false)
                ->where('author_type', 'guest')
                ->where('created_at', '>=', now()->subDays($days))
                // Newest first: ids are ULIDs, which sort by when they were made.
                ->lazyByIdDesc(200)
                ->each(function (Message $message) use ($translations, $target, $limit, $dry, &$due, &$counts): bool {
                    if (! $translations->needs($message, $target, retryFailed: true)) {
                        return true;
                    }

                    $due++;

                    if (! $dry) {
                        $status = $translations->translate($message);
                        $counts[$status ?? 'skipped']++;
                    }

                    return $due < $limit;
                });

            if ($dry) {
                $this->info(sprintf('%d guest message(s) would be translated into %s.', $due, $target));
            } else {
                $this->info(sprintf(
                    'Translated %d; %d already in %s; %d could not be translated; %d skipped.',
                    $counts['translated'], $counts['same_language'], $target, $counts['failed'], $counts['skipped'],
                ));
            }

            return self::SUCCESS;
        });
    }
}
