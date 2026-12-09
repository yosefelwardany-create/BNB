<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Guests\Support\GuestName;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\ThreadTitle;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Give guests known only as "Guest" the name their channel conversation uses.
 *
 * Thread titles need nothing from this: a thread whose subject is the
 * platform's own "Booking HB-…" label already shows the guest's name. What it
 * fixes is a guest the import created with no name (an Airbnb inquiry whose
 * live-feed event named nobody), whose thread would otherwise read
 * "Guest · HB-…". The name comes from the thread's title as the channel gave
 * it, else from the guest's own latest message. Only placeholders are
 * replaced, so running it again changes nothing.
 */
class FixGuestNames extends Command
{
    protected $signature = 'messages:fix-guest-names
        {--organization= : Only this account (its id)}
        {--dry-run : Count what would change, change nothing}';

    protected $description = 'Name guests stored as "Guest" from their channel conversation';

    public function handle(TenantContext $tenancy): int
    {
        $organizations = $tenancy->withoutScope(fn () => Organization::query()
            ->when($this->option('organization'), fn ($query, $id) => $query->whereKey($id))
            ->orderBy('id')
            ->get());

        $labelled = 0;
        $named = 0;
        $unnamed = 0;
        $dryRun = (bool) $this->option('dry-run');

        foreach ($organizations as $organization) {
            $tenancy->runAs($organization, function () use ($dryRun, &$labelled, &$named, &$unnamed): void {
                Conversation::query()
                    ->where('participant_type', 'guest')
                    ->with('guest')
                    ->chunkById(200, function ($conversations) use ($dryRun, &$labelled, &$named, &$unnamed): void {
                        foreach ($conversations as $conversation) {
                            $labelled += ThreadTitle::isBookingLabel($conversation->subject) ? 1 : 0;
                            $guest = $conversation->guest;

                            if ($guest === null || ! GuestName::isPlaceholder($guest->display_name)) {
                                continue;
                            }

                            $name = GuestName::usable($conversation->subject)
                                ?? GuestName::usable(Message::query()
                                    ->where('conversation_id', $conversation->getKey())
                                    ->where('direction', Message::INBOUND)
                                    ->whereNotNull('author_name')
                                    ->latest('id')
                                    ->value('author_name'));

                            if ($name === null) {
                                $unnamed++;

                                continue;
                            }

                            if ($dryRun || GuestName::fill($guest, $name)) {
                                $named++;
                            }
                        }
                    });
            });
        }

        $this->info(sprintf(
            '%d threads carry the "Booking HB-…" subject and now show the guest\'s name. %s %d guests known only as "Guest"; %d have no name anywhere and show as "Guest · code".',
            $labelled,
            $dryRun ? 'Would name' : 'Named',
            $named,
            $unnamed,
        ));

        return self::SUCCESS;
    }
}
