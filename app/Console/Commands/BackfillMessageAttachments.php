<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\MessageAttachments;
use App\Domain\Messaging\Support\AttachmentLines;
use Illuminate\Console\Command;

/**
 * Record older Channex messages' attachment lines as attachment rows.
 *
 * Optional, and never run by anything else. The inbox already shows those
 * lines as files without it ({@see AttachmentLines}); this only gives each
 * file a row now rather than when somebody first opens it. Nothing is
 * fetched from Channex and no message's words change. `--dry-run` counts.
 */
class BackfillMessageAttachments extends Command
{
    protected $signature = 'messages:backfill-attachments
        {--organization= : Only this organisation\'s messages}
        {--dry-run : Count what would be recorded, record nothing}';

    protected $description = 'Record the attachment lines of earlier channel messages as attachment rows (opt-in)';

    public function handle(MessageAttachments $attachments): int
    {
        $messages = Message::query()
            ->withoutGlobalScopes()
            ->whereIn('channel', AttachmentLines::CHANNELS)
            ->where('is_internal_note', false)
            ->where('body', 'like', '%'.AttachmentLines::PREFIX.'http%')
            ->when($this->option('organization'), fn ($query, $organization) => $query->where('organization_id', $organization))
            ->with(['files' => fn ($query) => $query->withoutGlobalScopes()]);

        $found = 0;
        $recorded = 0;

        $messages->orderBy('id')->chunkById(200, function ($chunk) use ($attachments, &$found, &$recorded): void {
            foreach ($chunk as $message) {
                $links = AttachmentLines::split((string) $message->body)['links'];
                $missing = array_values(array_diff($links, $message->files->pluck('external_reference')->all()));
                $found += count($missing);

                if ($missing === [] || $this->option('dry-run')) {
                    continue;
                }

                $attachments->recordFromChannel($message, array_map(
                    static fn (string $link): array => ['reference' => $link],
                    $links,
                ));
                $recorded += count($missing);
            }
        });

        $this->info($this->option('dry-run')
            ? sprintf('%d attachment lines have no row yet. Nothing was recorded (dry run).', $found)
            : sprintf('Recorded %d attachments from earlier messages.', $recorded));

        return self::SUCCESS;
    }
}
