<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Messaging\Services\TemplateRenderer;
use App\Domain\Organization\Models\Organization;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\WhatsApp\Services\WhatsAppWindow;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends the messages staff queued for a time that has now come.
 *
 * Every minute, from the scheduler. Each goes through
 * {@see ConversationService::send()}, the path a reply typed in the inbox
 * takes, as the person who wrote it — and only if that person may still send
 * to that thread: somebody who has left, or lost the permission, does not keep
 * speaking for the company through a message they queued last week.
 *
 * Each is claimed before it is sent, so two runs cannot send one twice, and
 * one that cannot be sent is marked with the reason instead of retried: a
 * guest told the same thing twice is worse than a message somebody resends.
 */
class SendScheduledMessages extends Command
{
    protected $signature = 'messages:send-scheduled';

    protected $description = 'Send messages staff queued for a time that has now come';

    public function handle(TenantContext $tenancy, ConversationService $conversations, AccessControl $access): int
    {
        $this->failInterrupted($tenancy);

        $due = $tenancy->withoutScope(fn () => ScheduledMessage::query()->due()->orderBy('send_at')->limit(200)->get());
        $sent = 0;
        $failed = 0;

        foreach ($due as $scheduled) {
            $claimed = $tenancy->withoutScope(fn (): int => ScheduledMessage::query()
                ->whereKey($scheduled->getKey())
                ->where('status', ScheduledMessage::STATUS_PENDING)
                ->update(['status' => ScheduledMessage::STATUS_SENDING, 'updated_at' => now()]));

            if ($claimed === 0) {
                continue; // Cancelled, or taken by another run, a moment ago.
            }

            $organization = Organization::query()->find($scheduled->organization_id);

            if ($organization === null) {
                $this->markFailed($tenancy, $scheduled, 'The account this message belonged to no longer exists.');
                $failed++;

                continue;
            }

            try {
                $outcome = $tenancy->runAs($organization, function () use ($scheduled, $conversations, $access): ?string {
                    $conversation = Conversation::query()->find($scheduled->conversation_id);
                    $author = User::query()->find($scheduled->created_by_id);
                    $refusal = $this->stayRefusal($scheduled)
                        ?? $this->unfilledRefusal($scheduled)
                        ?? $this->refusal($author, $conversation, $access)
                        // A WhatsApp thread whose 24-hour window closed before
                        // this was due takes only an approved template.
                        ?? app(WhatsAppWindow::class)->scheduledRefusal($conversation);

                    if ($refusal !== null) {
                        return $refusal;
                    }

                    $message = $conversations->send($conversation, [
                        'body' => $scheduled->body,
                        'author_type' => 'user',
                        'user_id' => $author->getKey(),
                        'metadata' => ['scheduled_message_id' => $scheduled->getKey()]
                            // Scheduled in the guest's language: what the person wrote.
                            + (is_array($scheduled->translation) ? ['sent_translation' => $scheduled->translation] : []),
                        ...(is_array($scheduled->translation) && is_string($scheduled->translation['target_language'] ?? null)
                            ? ['language' => $scheduled->translation['target_language']] : []),
                    ]);

                    $scheduled->forceFill([
                        'status' => ScheduledMessage::STATUS_SENT,
                        'message_id' => $message->getKey(),
                        'sent_at' => now(),
                    ])->save();

                    return null;
                });
            } catch (Throwable $e) {
                Log::error('A scheduled message could not be sent.', [
                    'scheduled_message_id' => $scheduled->getKey(),
                    'exception_type' => $e::class,
                    'error' => $e->getMessage(),
                ]);
                $outcome = 'It could not be sent: '.Str::limit($e->getMessage(), 300).' Check the thread before sending it again.';
            }

            if ($outcome === null) {
                $sent++;
            } else {
                $this->markFailed($tenancy, $scheduled, $outcome);
                $failed++;
            }
        }

        $this->info(sprintf('Sent %d scheduled message(s); %d could not be sent.', $sent, $failed));

        return self::SUCCESS;
    }

    /**
     * Why this person may not send this now, or null when they may.
     */
    private function refusal(?User $author, ?Conversation $conversation, AccessControl $access): ?string
    {
        if ($conversation === null) {
            return 'The conversation it belonged to no longer exists.';
        }

        if ($author === null || ! $author->isActive()) {
            return 'The person who queued it no longer has an active login, so it was not sent in their name.';
        }

        $access->flushMemo();

        if (! $access->allows($author, 'messages.send', $conversation->organization_id)
            || ! Gate::forUser($author)->allows('send', $conversation)) {
            return 'The person who queued it may no longer send messages to this guest, so it was not sent.';
        }

        return null;
    }

    /**
     * A message about a stay that is no longer happening is not sent, even
     * if the booking changed a moment before its time.
     */
    private function stayRefusal(ScheduledMessage $scheduled): ?string
    {
        if ($scheduled->reservation_id === null) {
            return null;
        }

        $reservation = Reservation::query()->find($scheduled->reservation_id);
        $status = $reservation?->status instanceof ReservationStatus ? $reservation->status : null;

        return in_array($status, [ReservationStatus::Cancelled, ReservationStatus::NoShow], true)
            ? 'Not sent: the booking was cancelled.'
            : null;
    }

    /**
     * A message still carrying a variable that could not be filled — a door
     * code withheld for this booking, parking nobody wrote down — is not sent
     * with the hole in it. It is marked with what is missing, for a person to
     * finish in the thread.
     */
    private function unfilledRefusal(ScheduledMessage $scheduled): ?string
    {
        $unfilled = TemplateRenderer::unfilledIn((string) $scheduled->body);

        if ($unfilled === []) {
            return null;
        }

        return sprintf(
            'Not sent: %s could not be filled in for this guest. Finish the message in the thread and send it yourself.',
            implode(', ', array_map(static fn (string $name): string => '{{ '.$name.' }}', $unfilled)),
        );
    }

    private function markFailed(TenantContext $tenancy, ScheduledMessage $scheduled, string $reason): void
    {
        $tenancy->withoutScope(fn () => ScheduledMessage::query()->whereKey($scheduled->getKey())->update([
            'status' => ScheduledMessage::STATUS_FAILED,
            'failure_reason' => Str::limit($reason, 490),
            'updated_at' => now(),
        ]));
    }

    /**
     * One left "sending" by a run that stopped part-way. Whether it reached
     * the guest is unknown, so it is never sent again on its own: it is
     * marked, for a person to check.
     */
    private function failInterrupted(TenantContext $tenancy): void
    {
        $tenancy->withoutScope(fn () => ScheduledMessage::query()
            ->where('status', ScheduledMessage::STATUS_SENDING)
            ->where('updated_at', '<', now()->subMinutes(15))
            ->update([
                'status' => ScheduledMessage::STATUS_FAILED,
                'failure_reason' => 'Sending was interrupted. Check the thread before sending it again; it may have gone.',
                'updated_at' => now(),
            ]));
    }
}
