<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Messaging\Services\MessageAttachments;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Remove files attached in a composer and never sent.
 *
 * A person attaches a guest's passport to a reply, thinks better of it and
 * closes the tab: the file was already kept, waiting for the send. After a
 * day nobody is coming back for it, so it goes, file and row. Anything sent
 * with a message stays with the message.
 */
class PruneAttachmentUploads extends Command
{
    protected $signature = 'messages:prune-attachment-uploads
        {--hours=24 : Keep uploads newer than this many hours}';

    protected $description = 'Delete files attached in the inbox composer and never sent';

    public function handle(MessageAttachments $attachments): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $removed = $attachments->prune(CarbonImmutable::now()->subHours($hours));

        $this->info(sprintf('Removed %d unsent %s.', $removed, $removed === 1 ? 'upload' : 'uploads'));

        return self::SUCCESS;
    }
}
