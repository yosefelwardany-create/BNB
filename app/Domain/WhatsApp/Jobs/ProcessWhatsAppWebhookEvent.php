<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Jobs;

use App\Domain\Channels\Models\ChannelWebhookEvent;
use App\Domain\Organization\Models\Organization;
use App\Domain\WhatsApp\Services\WhatsAppInbound;
use App\Domain\WhatsApp\Support\WhatsApp;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Turns one recorded WhatsApp webhook into messages and delivery reports.
 *
 * Off the request, as the channel webhooks are, so Meta gets its answer at
 * once. Every path settles the event with what happened, the paths that do
 * nothing included.
 */
class ProcessWhatsAppWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $eventId)
    {
        $this->onQueue(config('pms.queues.channels', 'channels'));
    }

    public function handle(TenantContext $tenancy, WhatsAppInbound $inbound): void
    {
        $event = $tenancy->withoutScope(
            fn (): ?ChannelWebhookEvent => ChannelWebhookEvent::query()
                ->withoutGlobalScope('organization')
                ->with('channelAccount')
                ->find($this->eventId),
        );

        if ($event === null || $event->status !== ChannelWebhookEvent::PENDING) {
            return;
        }

        $organization = $tenancy->withoutScope(
            fn (): ?Organization => Organization::query()->find($event->organization_id),
        );

        if ($organization === null) {
            $event->settle(ChannelWebhookEvent::FAILED, 'The organization no longer exists.');

            return;
        }

        $tenancy->runAs($organization, function () use ($event, $inbound): void {
            $account = $event->channelAccount;

            if ($account === null || $account->channel !== WhatsApp::CHANNEL) {
                $event->settle(ChannelWebhookEvent::FAILED, 'The WhatsApp connection no longer exists.');

                return;
            }

            $tally = $inbound->process($account, is_array($event->payload) ? $event->payload : []);
            $done = $tally['messages'] + $tally['statuses'];

            $event->settle(
                $done > 0 ? ChannelWebhookEvent::PROCESSED : ChannelWebhookEvent::IGNORED,
                sprintf(
                    '%d message(s) recorded, %d already known, %d delivery report(s), %d item(s) with nothing to do.',
                    $tally['messages'],
                    $tally['duplicates'],
                    $tally['statuses'],
                    $tally['ignored'],
                ),
            );
        });
    }

    /** A job that gave up still settles its event, so it does not sit on pending. */
    public function failed(?Throwable $exception): void
    {
        ChannelWebhookEvent::query()
            ->withoutGlobalScope('organization')
            ->whereKey($this->eventId)
            ->where('status', ChannelWebhookEvent::PENDING)
            ->update([
                'status' => ChannelWebhookEvent::FAILED,
                'outcome' => mb_substr($exception?->getMessage() ?? 'The job failed.', 0, 2000),
                'processed_at' => now(),
            ]);
    }
}
