<?php

declare(strict_types=1);

namespace App\Domain\Channels\Jobs;

use App\Domain\Channels\Models\ChannelWebhookEvent;
use App\Domain\Channels\Services\AlterationRequests;
use App\Domain\Channels\Services\ChannelMessageImporter;
use App\Domain\Channels\Services\ReservationImporter;
use App\Domain\Channels\Services\ReservationStatusSync;
use App\Domain\Integrations\DataObjects\ChannelMessagePayload;
use App\Domain\Integrations\Providers\Channels\ChannexChannelAdapter;
use App\Domain\Integrations\Providers\Channels\HostexChannelAdapter;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Organization\Models\Organization;
use App\Domain\Reviews\Jobs\ImportChannelReviews;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns one recorded channel event into a booking, a message or a note.
 *
 * Off the request so the channel gets its 202 immediately: a sender treats a
 * slow response as a failure and retries, which would turn one booking into
 * several.
 *
 * Every path settles the event with what happened — including the paths that do
 * nothing. An event that arrives, is understood, and is correctly ignored must
 * say `ignored` rather than sit on `pending`, or the only way to tell "we have
 * not got to it" from "there was nothing to do" is to read this file.
 */
class ProcessChannelWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $eventId)
    {
        $this->onQueue(config('pms.queues.channels', 'channels'));
    }

    public function handle(
        TenantContext $tenancy,
        ReservationImporter $reservations,
        ChannelMessageImporter $messages,
        HostexChannelAdapter $hostex,
    ): void {
        $event = $tenancy->withoutScope(
            fn (): ?ChannelWebhookEvent => ChannelWebhookEvent::query()
                ->withoutGlobalScope('organization')
                ->with('channelAccount')
                ->find($this->eventId),
        );

        if ($event === null || $event->status !== ChannelWebhookEvent::PENDING) {
            // Already settled: this job ran twice, or a sweep got there first.
            // Doing the work again would duplicate a booking.
            return;
        }

        $organization = $tenancy->withoutScope(
            fn (): ?Organization => Organization::query()->find($event->organization_id),
        );

        if ($organization === null) {
            $event->settle(ChannelWebhookEvent::FAILED, 'The organization no longer exists.');

            return;
        }

        $tenancy->runAs($organization, function () use ($event, $reservations, $messages, $hostex): void {
            $account = $event->channelAccount;

            if ($account === null) {
                $event->settle(ChannelWebhookEvent::FAILED, 'The channel connection no longer exists.');

                return;
            }

            if ($account->channel === 'channex') {
                $this->channex($event, $reservations);
            } else {
                match (true) {
                    str_contains($event->type, 'reservation') => $this->reservation($event, $reservations, $hostex),
                    str_contains($event->type, 'message') => $this->message($event, $messages),
                    default => $event->settle(
                        ChannelWebhookEvent::IGNORED,
                        sprintf('Nothing in this platform reacts to "%s" yet.', $event->type),
                    ),
                };
            }

            // Every event re-checks the connection's open inquiries against
            // the bookings it holds, so one the guest booked is closed at
            // once. Local; never fails the event.
            try {
                app(ReservationStatusSync::class)->reconcile($account);
            } catch (Throwable $e) {
                Log::warning('Could not reconcile open inquiries after a webhook.', ['exception_type' => $e::class]);
            }
        });
    }

    /**
     * Channex says a booking arrived, changed or was cancelled: the
     * connection's bookings are read from its feed now, as the five-minute
     * import reads them, rather than from this message.
     *
     * Or a guest wrote, or a conversation was tied to its booking: the
     * connection's recent conversations are read now, as the import reads
     * them, so the message is in the inbox within seconds.
     */
    private function channex(ChannelWebhookEvent $event, ReservationImporter $reservations): void
    {
        if ($event->type === 'inquiry') {
            $this->channexInquiry($event, $reservations);

            return;
        }

        if ($event->type === 'reservation_request') {
            // A request to book is answered on Airbnb. Its booking, once
            // accepted, and its conversation are read now.
            $event->settle(ChannelWebhookEvent::PROCESSED, 'A guest asked to book; answer the request on Airbnb. The connection\'s bookings and conversations are being read from Channex.');

            PullChannelBookings::dispatch($event->channel_account_id)->delay(now()->addSeconds(2));
            PullChannelMessages::dispatch($event->channel_account_id)->delay(now()->addSeconds(10));

            return;
        }

        if ($event->type === 'review' || $event->type === 'updated_review') {
            // Read from Channex rather than from this message: one review
            // when the event names it, else the property, else the connection.
            $body = $event->payload ?? [];
            $review = is_array($body['payload'] ?? null) ? ($body['payload']['id'] ?? null) : null;
            $property = $body['property_id'] ?? null;

            $event->settle(ChannelWebhookEvent::PROCESSED, 'A review arrived or changed; it is being read from Channex.');

            ImportChannelReviews::dispatch(
                (string) $event->channel_account_id,
                is_string($review) && $review !== '' ? $review : null,
                is_string($property) && $property !== '' ? $property : null,
            )->delay(now()->addSeconds(2));

            return;
        }

        if ($event->type === 'alteration_request') {
            $this->channexAlteration($event);

            PullChannelMessages::dispatch($event->channel_account_id)->delay(now()->addSeconds(2));

            return;
        }

        if (str_starts_with($event->type, 'message')) {
            $event->settle(ChannelWebhookEvent::PROCESSED, 'The connection\'s new messages are being read from Channex.');

            PullChannelMessages::dispatch($event->channel_account_id)->delay(now()->addSeconds(2));

            return;
        }

        if (! str_starts_with($event->type, 'booking')) {
            $event->settle(
                ChannelWebhookEvent::IGNORED,
                sprintf('Nothing in this platform reacts to Channex\'s "%s" yet.', $event->type),
            );

            return;
        }

        $event->settle(ChannelWebhookEvent::PROCESSED, 'The connection\'s new bookings are being read from Channex.');

        PullChannelBookings::dispatch($event->channel_account_id)->delay(now()->addSeconds(2));
    }

    /**
     * A guest asked to change their booking: the request is recorded, pending,
     * for a person to accept or decline. Read from Channex's live feed when the
     * webhook does not say enough to tell which request or booking it is.
     * Nothing is answered here.
     */
    private function channexAlteration(ChannelWebhookEvent $event): void
    {
        $account = $event->channelAccount;
        $requests = app(AlterationRequests::class);

        try {
            $request = $requests->fromWebhook($account, $event->payload ?? []);

            if ($request === null) {
                $outcome = $requests->pull($account);

                $event->settle(ChannelWebhookEvent::PROCESSED, sprintf(
                    'A guest asked to change a booking; %d change request(s) read from Channex\'s live feed, %d new. The conversation is being read from Channex.',
                    $outcome['seen'],
                    $outcome['recorded'],
                ));

                return;
            }
        } catch (Throwable $e) {
            $event->settle(ChannelWebhookEvent::PROCESSED, 'A guest asked to change a booking, but the request could not be read from Channex ('.mb_substr($e->getMessage(), 0, 200).'); it will be read with the next bookings import. The conversation is being read from Channex.');

            return;
        }

        $event->settle(ChannelWebhookEvent::PROCESSED, $request->reservation_id === null
            ? 'A guest asked to change a booking that is not in Habitat yet; the request is recorded and waits for a person. The conversation is being read from Channex.'
            : 'A guest asked to change a booking; the request is recorded on the booking and waits for a person to accept or decline it. The conversation is being read from Channex.');
    }

    /**
     * An Airbnb inquiry: imported from the webhook itself, so it is in
     * Reservations within seconds, then its conversation is read. One whose
     * body cannot be read is fetched the way the pull fetches inquiries.
     */
    private function channexInquiry(ChannelWebhookEvent $event, ReservationImporter $reservations): void
    {
        $adapter = app(ChannelAdapterRegistry::class)->make('channex');
        $payload = $adapter instanceof ChannexChannelAdapter ? $adapter->inquiryFromWebhook($event->payload ?? []) : null;

        if ($payload === null) {
            $event->settle(ChannelWebhookEvent::PROCESSED, 'An inquiry arrived; the connection\'s inquiries and conversations are being read from Channex.');

            PullChannelBookings::dispatch($event->channel_account_id)->delay(now()->addSeconds(2));
            PullChannelMessages::dispatch($event->channel_account_id)->delay(now()->addSeconds(10));

            return;
        }

        $outcome = $reservations->importOne($event->channelAccount, $payload);

        $event->settle(
            $outcome['result'] === 'failed' ? ChannelWebhookEvent::FAILED : ChannelWebhookEvent::PROCESSED,
            $outcome['result'] === 'failed'
                ? 'The inquiry is for a room not linked to a home here. Link the room type, then pull.'
                : sprintf('Inquiry %s; its conversation is being read from Channex.', $outcome['result']),
        );

        PullChannelMessages::dispatch($event->channel_account_id)->delay(now()->addSeconds(2));
    }

    private function reservation(
        ChannelWebhookEvent $event,
        ReservationImporter $reservations,
        HostexChannelAdapter $hostex,
    ): void {
        $payload = $hostex->reservation($event->payload);

        if ($payload === null) {
            /*
             * Understood as a reservation event and unreadable as a
             * reservation. Failed rather than ignored, and the payload is on
             * the row: this is a booking we have been told about and do not
             * have, which is the one state somebody must find out about.
             */
            $event->settle(
                ChannelWebhookEvent::FAILED,
                'The reservation in this event could not be read. The payload is on this row.',
            );

            return;
        }

        $outcome = $reservations->importOne($event->channelAccount, $payload);

        $event->settle(
            $outcome['result'] === 'failed' ? ChannelWebhookEvent::FAILED : ChannelWebhookEvent::PROCESSED,
            sprintf('%s %s', $outcome['result'], $payload->externalReservationId),
        );
    }

    private function message(ChannelWebhookEvent $event, ChannelMessageImporter $messages): void
    {
        $data = $event->payload;

        $body = $this->text($data, ['message', 'body', 'content', 'text']);
        $thread = $this->text($data, ['conversation_id', 'thread_id']);

        if ($body === null || $thread === null) {
            $event->settle(
                ChannelWebhookEvent::FAILED,
                'This message event carried no body or no conversation to attach it to.',
            );

            return;
        }

        /*
         * Which way the message went.
         *
         * Read from the sender rather than assumed, because a thread carries
         * the host's side too. Importing one of ours as the guest's would have
         * the agent answering itself; importing it as sent by us would invent a
         * sending history. Anything unrecognised is treated as the guest's,
         * which is the direction that gets a person's attention rather than
         * one that quietly closes a thread.
         */
        $sender = mb_strtolower((string) ($this->text($data, ['sender_role', 'sender_type', 'direction']) ?? 'guest'));
        $fromGuest = ! in_array($sender, ['host', 'outbound', 'owner', 'manager'], true);

        $message = $messages->record(
            $event->channelAccount,
            new ChannelMessagePayload(
                body: $body,
                externalThreadId: $thread,
                externalMessageId: $this->text($data, ['id', 'message_id']),
                externalReservationId: $this->text($data, ['reservation_code', 'reservation_id']),
                senderName: $this->text($data, ['sender_name', 'guest_name']),
                sentAt: $this->when($data, ['created_at', 'sent_at', 'timestamp']),
                // The listing, so a thread with no booking behind it can still
                // be attached to the right property.
                attachments: array_filter([
                    'listing_id' => $this->text($data, ['property_id', 'listing_id']),
                ], static fn (mixed $value): bool => $value !== null),
            ),
            fromGuest: $fromGuest,
        );

        $event->settle(
            $message === null ? ChannelWebhookEvent::IGNORED : ChannelWebhookEvent::PROCESSED,
            $message === null
                ? 'Already recorded, or the listing is not mapped to a property here.'
                : sprintf('Recorded as message %s.', $message->getKey()),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     */
    private function text(array $data, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $data[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }

            if (is_int($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     */
    private function when(array $data, array $keys): ?DateTimeImmutable
    {
        $raw = $this->text($data, $keys);

        if ($raw === null) {
            return null;
        }

        try {
            return new DateTimeImmutable($raw);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A job that gave up still settles its event.
     *
     * Otherwise a payload this platform cannot read sits on `pending` forever,
     * which reads as a queue that has not caught up rather than a thing that
     * needs looking at.
     */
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
