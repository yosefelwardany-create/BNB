<?php

declare(strict_types=1);

namespace App\Domain\Channels\Services;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Guests\Support\GuestName;
use App\Domain\Integrations\DataObjects\ChannelMessagePayload;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Messaging\Services\MessageAttachments;
use App\Domain\Messaging\Support\AirbnbLink;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A guest's message on a channel, landing in this platform's inbox.
 *
 * Until now the inbox could only be filled by hand — somebody reading Airbnb in
 * one window and typing it into Habitat in another, which is why the platform
 * carries a `logged_by_hand` flag at all. A channel that can actually hand over
 * its threads changes what the inbox is: the response times become real, the
 * agent has history to read, and a dispute eleven months later has a record.
 *
 * ## What it is careful about
 *
 * **One message, once.** Threads are pulled on a schedule *and* pushed by
 * webhook, so the same message arrives twice as a matter of course. The
 * channel's own message id is what makes the second one a no-op; without it
 * every poll would duplicate the conversation.
 *
 * **Nothing is attributed to us that we did not send.** A thread contains the
 * host's side too, and importing that as though this platform sent it would
 * invent a sending history. Outbound messages are recorded with
 * `was_sent_by_us` false unless we can see our own id on them.
 *
 * **An unmapped listing is reported, not dropped.** A message for a listing
 * nobody mapped is a guest talking to a property this platform cannot name, and
 * the answer is to map it rather than to lose the message.
 */
class ChannelMessageImporter
{
    /**
     * Why messages were not written, since the tally was last reset.
     *
     * An import reported `seen: 8, recorded: 1` and there was no way to learn
     * what happened to the other seven. Already imported, empty body, a listing
     * nobody has mapped — every one of them leaves by the same door, returning
     * null, and from outside they are one number getting smaller.
     *
     * That matters because the three mean completely different things. Seven
     * already known is an incremental pull working exactly as intended; seven
     * dropped for want of a listing id is a guest talking to a property this
     * platform cannot name. A diagnosis cannot start until they are told apart.
     *
     * Reset by the caller before a run, the way the adapter's read issues are.
     *
     * @var array<string, int>
     */
    public array $declined = [];

    public function __construct(private readonly ConversationService $conversations) {}

    private function decline(string $reason): null
    {
        $this->declined[$reason] = ($this->declined[$reason] ?? 0) + 1;

        return null;
    }

    /**
     * Record one inbound or outbound channel message.
     *
     * Returns null when the message was already known, or when it belongs to a
     * listing nobody has mapped. Either way the reason is counted in
     * {@see self::$declined}, so a caller can say which.
     */
    public function record(
        ChannelAccount $account,
        ChannelMessagePayload $payload,
        bool $fromGuest = true,
        bool $dispatchEvent = true,
        bool $allowAutomaticReply = true,
    ): ?Message {
        if (trim($payload->body) === '') {
            return $this->decline('empty_body');
        }

        if ($payload->externalThreadId === null) {
            return $this->decline('no_thread_id');
        }

        return DB::transaction(function () use ($account, $payload, $fromGuest, $dispatchEvent, $allowAutomaticReply): ?Message {
            ChannelAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            /*
             * The channel's own id is the de-duplication key.
             *
             * Checked before anything is created, and inside the transaction,
             * because a poll and a webhook carrying the same message routinely
             * arrive at the same moment.
             */
            if ($payload->externalMessageId !== null) {
                $seen = Message::query()
                    ->where('external_message_id', $payload->externalMessageId)
                    ->whereHas('conversation', fn ($q) => $q->where('channel_account_id', $account->id))
                    ->exists();

                if ($seen) {
                    // The ordinary case, and the reason this tally exists: an
                    // incremental pull looks a day back, so it re-sees most of
                    // what it already holds. Seven of these is health.
                    return $this->decline('already_known');
                }

                // A file sent from here travels as its own channel message
                // and comes back on the next pull. It is already on the reply
                // that carried it, not a new message from the host.
                $kept = app(MessageAttachments::class);

                if ($kept->isSentFromHere($account, $payload->externalMessageId)) {
                    // ...and says where the channel keeps it, so it is read
                    // from there if this server's copy is ever lost.
                    $kept->rememberChannelCopy($account, $payload->externalMessageId, $payload->files);

                    return $this->decline('already_known');
                }
            }

            $conversation = $this->conversationFor($account, $payload);

            if ($conversation === null) {
                // Already counted, and more precisely, where the decision was
                // made. Counting again here would double every one of them.
                return null;
            }

            // A guest the booking or inquiry knew only as "Guest" takes the
            // name the channel calls them: their own name on their message, or
            // the conversation's title.
            if ($conversation->guest_id !== null) {
                $conversation->loadMissing('guest');
                GuestName::fill($conversation->guest, ($fromGuest ? $payload->senderName : null) ?? ($payload->attachments['guest_name'] ?? null));
            }

            if ($this->alreadyInHistory($conversation, $payload, $fromGuest)) {
                return $this->decline('in_earlier_history');
            }

            $sentAt = $payload->sentAt === null
                ? CarbonImmutable::now()
                : CarbonImmutable::instance($payload->sentAt);

            if ($fromGuest) {
                return $this->withFiles($this->conversations->recordInbound($conversation, [
                    'body' => $payload->body,
                    'channel' => $account->channel,
                    'author_name' => $payload->senderName,
                    'external_message_id' => $payload->externalMessageId,
                    'sent_at' => $sentAt,
                ], dispatchEvent: $dispatchEvent, allowAutomaticReply: $allowAutomaticReply && $payload->sentAt !== null), $payload);
            }

            /*
             * The host's own side of the thread.
             *
             * Recorded as delivered elsewhere rather than sent: this platform
             * did not send it, and the one thing the messaging layer refuses to
             * do is claim otherwise. It matters more here than it looks — a
             * reply typed into Airbnb by a colleague and imported as ours would
             * make the agent think it had already answered.
             */
            return $this->withFiles($this->conversations->recordDeliveredElsewhere($conversation, [
                'body' => $payload->body,
                'channel' => $account->channel,
                // `channel`, not the `manual` this method assumes: it did go
                // out through the channel, just not from here. "Somebody typed
                // it into Airbnb" and "somebody carried it by hand" are
                // different stories and the thread should tell the true one.
                'transport' => 'channel',
                'author_name' => $payload->senderName,
                'external_message_id' => $payload->externalMessageId,
                'sent_at' => $sentAt,
            ]), $payload);
        });
    }

    /**
     * The message's photos and files, recorded beside it: each the
     * channel's link, read through the connection when somebody opens it.
     */
    private function withFiles(Message $message, ChannelMessagePayload $payload): Message
    {
        if ($payload->files !== []) {
            app(MessageAttachments::class)->recordFromChannel($message, $payload->files);
        }

        return $message;
    }

    /**
     * The thread this message belongs to, opening one if it is new.
     */
    public function refreshImportedThreads(ChannelAccount $account, array $payloads): void
    {
        $sources = [];
        $otaThreads = [];
        foreach ($payloads as $payload) {
            if ($payload->externalThreadId !== null) {
                $sources[$payload->externalThreadId] = $payload->attachments['source_channel'] ?? null;
                if (is_string($payload->attachments['ota_thread_id'] ?? null)) {
                    $otaThreads[$payload->externalThreadId] = $payload->attachments['ota_thread_id'];
                }
            }
        }
        if ($sources === []) {
            return;
        }
        DB::transaction(function () use ($account, $sources, $otaThreads): void {
            ChannelAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $threads = Conversation::query()->where('channel_account_id', $account->id)
                ->whereIn('external_thread_id', array_keys($sources))->with(['messages', 'reservation'])->get();
            foreach ($threads as $thread) {
                $messages = $thread->messages->reject(fn ($message) => $message->is_internal_note);
                $latest = $messages->last();
                if ($latest === null) {
                    continue;
                }
                $inbound = $messages->where('direction', Message::INBOUND);
                $outbound = $messages->where('direction', Message::OUTBOUND);
                $time = fn ($message) => $message === null ? null : ($message->sent_at ?? $message->created_at);
                $firstInbound = $inbound->first();
                $firstReply = $firstInbound === null ? null : $outbound->first(fn ($message) => $time($message)->gte($time($firstInbound)));
                $metadata = $thread->metadata ?? [];
                if (is_string($sources[$thread->external_thread_id])) {
                    $metadata['source_channel'] = $sources[$thread->external_thread_id];
                }
                if (isset($otaThreads[$thread->external_thread_id])) {
                    $metadata['ota_thread_id'] = $otaThreads[$thread->external_thread_id];
                }
                // Where "Open on Airbnb" goes, kept so a list needs no lookup.
                $thread->metadata = $metadata;
                $link = AirbnbLink::compute($thread, $thread->reservation);
                if ($link !== null) {
                    $metadata[AirbnbLink::META] = ['kind' => $link['kind'], 'url' => $link['url']];
                }
                $thread->forceFill([
                    'metadata' => $metadata,
                    'last_message_at' => $time($latest),
                    'last_message_preview' => $latest->preview(250),
                    'last_message_direction' => $latest->direction,
                    'last_inbound_at' => $time($inbound->last()),
                    'last_outbound_at' => $time($outbound->last()),
                    'first_response_at' => $time($firstReply),
                    'first_response_minutes' => $firstReply === null ? null : max(0, (int) $time($firstInbound)->diffInMinutes($time($firstReply))),
                ])->save();
            }
        });
    }

    private function conversationFor(ChannelAccount $account, ChannelMessagePayload $payload): ?Conversation
    {
        $existing = Conversation::query()
            ->where('channel_account_id', $account->getKey())
            ->where('external_thread_id', $payload->externalThreadId)
            ->first();

        if ($existing !== null) {
            $existing = $this->placeIfWaiting($existing, $account, $payload);

            // Every message re-checks the thread's booking: one the channel
            // now names, while the thread is still filed under the inquiry it
            // began as, takes the thread over. Never fails the message.
            try {
                app(ReservationStatusSync::class)->onMessage($account, $existing, $payload->externalReservationId);
                $existing->refresh();
            } catch (\Throwable $e) {
                Log::warning('Could not re-check a thread\'s booking status.', [
                    'conversation_id' => $existing->getKey(),
                    'exception_type' => $e::class,
                ]);
            }

            return $existing;
        }

        // The booking is the best anchor there is: it carries the property, the
        // guest and the dates, so a thread attached to one needs nothing
        // inferred.
        $mapping = $this->mappingFor($account, $payload);
        $candidates = $payload->externalReservationId === null
            ? collect()
            : Reservation::query()
                ->where('channel_account_id', $account->getKey())
                ->where(fn ($q) => $q->where('external_reservation_id', $payload->externalReservationId)
                    ->when($account->channel === 'hostex', fn ($q) => $q->orWhere('hostex_reservation_code', $payload->externalReservationId)))
                ->when($mapping?->property_id !== null, fn ($q) => $q->where('property_id', $mapping->property_id))
                ->with(['property', 'listing', 'guest'])
                ->limit(2)->get();
        $reservation = $candidates->count() === 1 ? $candidates->first() : $this->inquiryOfThread($account, $payload);

        if ($reservation !== null) {
            return $this->takeOver($this->conversations->forReservation($reservation, [
                'channel' => $account->channel,
                'channel_account_id' => $account->getKey(),
                'external_thread_id' => $payload->externalThreadId,
            ]), $account, $payload);
        }

        $mapping = $this->mappingFor($account, $payload);

        if ($mapping === null && ($property = $this->propertyOfThread($account, $payload)) !== null) {
            return $this->conversations->open([
                'organization_id' => $account->organization_id,
                'property_id' => $property,
                'listing_id' => null,
                'participant_type' => 'guest',
                'channel' => $account->channel,
                'channel_account_id' => $account->getKey(),
                'external_thread_id' => $payload->externalThreadId,
                'subject' => ($payload->attachments['guest_name'] ?? null) ?: 'Guest',
                'metadata' => [self::NEEDS_ROOM => [
                    'reason' => 'Which room this conversation is about could not be worked out from the channel.',
                    'channel_property_id' => $payload->attachments['channel_property_id'],
                    'since' => now()->toIso8601String(),
                ]],
            ]);
        }

        if ($mapping === null) {
            // A guest is talking to a property this platform cannot name. Worth
            // a line in the log, because the fix is a mapping somebody has to
            // make and nothing else will prompt them.
            Log::warning('A channel message arrived for a listing nobody has mapped.', [
                'channel' => $account->channel,
                'external_thread_id' => $payload->externalThreadId,
                'external_reservation_id' => $payload->externalReservationId,
            ]);

            // Named apart from the rest: this one has a fix somebody can make
            // — map the listing — and the others do not.
            return $this->decline('unmapped_listing');
        }

        return $this->conversations->open([
            'organization_id' => $account->organization_id,
            'property_id' => $mapping->property_id ?? $mapping->listing?->property_id,
            'listing_id' => $mapping->listing_id,
            'participant_type' => 'guest',
            'channel' => $account->channel,
            'channel_account_id' => $account->getKey(),
            'external_thread_id' => $payload->externalThreadId,
            'subject' => ($payload->attachments['guest_name'] ?? null) ?: $mapping->external_name,
        ]);
    }

    /**
     * A booking's conversation, carried on by the connection it now comes through.
     *
     * A booking moved from one channel manager to another keeps the
     * conversation the first one brought in. Left as the first one's, the new
     * thread's messages were filed into it but never recognised there, so each
     * pull filed them again, and a reply went out through a channel manager
     * that was no longer connected. It becomes this connection's thread; what
     * it already held is remembered, so the history the new thread repeats is
     * not written twice.
     */
    private function takeOver(Conversation $conversation, ChannelAccount $account, ChannelMessagePayload $payload): Conversation
    {
        if ($conversation->channel_account_id === null || $conversation->channel_account_id === $account->getKey()) {
            return $conversation;
        }

        $latest = $conversation->messages()->reorder()
            ->selectRaw('MAX(COALESCE(sent_at, created_at)) as at')
            ->value('at');

        $conversation->forceFill([
            'channel' => $account->channel,
            'channel_account_id' => $account->getKey(),
            'external_thread_id' => $payload->externalThreadId,
            'metadata' => array_merge($conversation->metadata ?? [], [
                'moved_from' => [
                    'channel' => $conversation->channel,
                    'channel_account_id' => $conversation->channel_account_id,
                    'external_thread_id' => $conversation->external_thread_id,
                    'history_until' => $latest === null ? null : CarbonImmutable::parse($latest)->toIso8601String(),
                    'at' => now()->toIso8601String(),
                ],
            ]),
        ])->save();

        return $conversation;
    }

    /**
     * Whether a taken-over conversation already holds this message.
     *
     * The new thread repeats its whole history under its own ids. Anything
     * sent before the conversation was taken over is already in it; so is the
     * same words from the same side a few minutes either way, since two
     * channel managers seldom stamp one message with the same second.
     */
    private function alreadyInHistory(Conversation $conversation, ChannelMessagePayload $payload, bool $fromGuest): bool
    {
        $until = $conversation->metadata['moved_from']['history_until'] ?? null;

        if (! is_string($until) || $payload->sentAt === null) {
            return false;
        }

        $sentAt = CarbonImmutable::instance($payload->sentAt);
        $until = CarbonImmutable::parse($until);

        if ($sentAt->lessThanOrEqualTo($until)) {
            return true;
        }

        return $sentAt->lessThanOrEqualTo($until->addMinutes(10))
            && $conversation->messages()
                ->where('direction', $fromGuest ? Message::INBOUND : Message::OUTBOUND)
                ->where('body', $payload->body)
                ->exists();
    }

    /**
     * Where a conversation that could not be put on a room says so.
     *
     * Read by the inbox (a "Choose the room" line on the thread) and by the
     * import, which hands the thread to a person instead of the bot: the bot
     * would be answering about a room it cannot name.
     */
    public const NEEDS_ROOM = 'needs_room';

    /**
     * A conversation waiting for its room, put on it once the channel names
     * it: a later pull that could read the inquiry, or the booking it became.
     * Anything else is returned as it is.
     */
    private function placeIfWaiting(Conversation $conversation, ChannelAccount $account, ChannelMessagePayload $payload): Conversation
    {
        if (! isset($conversation->metadata[self::NEEDS_ROOM])) {
            return $conversation;
        }

        $mapping = $this->mappingFor($account, $payload);
        $reservation = $payload->externalReservationId === null ? null : Reservation::query()
            ->where('channel_account_id', $account->getKey())
            ->where('external_reservation_id', $payload->externalReservationId)
            ->first();
        $reservation ??= $this->inquiryOfThread($account, $payload);
        $listing = $reservation?->listing_id ?? $mapping?->listing_id;

        if ($listing === null) {
            return $conversation;
        }

        self::placeOnRoom($conversation, $listing, $reservation);

        return $conversation;
    }

    /**
     * Put a conversation that was waiting for its room on one: by the
     * channel naming it later, or by a person choosing it.
     */
    public static function placeOnRoom(Conversation $conversation, string $listingId, ?Reservation $reservation = null): void
    {
        $metadata = $conversation->metadata ?? [];
        $waiting = $metadata[self::NEEDS_ROOM] ?? null;
        unset($metadata[self::NEEDS_ROOM]);

        if (is_array($waiting)) {
            $metadata['room_placed'] = ['at' => now()->toIso8601String(), 'was' => $waiting['reason'] ?? null];
        }

        $conversation->forceFill(array_filter([
            'listing_id' => $listingId,
            'reservation_id' => $conversation->reservation_id ?? $reservation?->getKey(),
            'guest_id' => $conversation->guest_id ?? $reservation?->guest_id,
            'metadata' => $metadata,
        ], static fn (mixed $value): bool => $value !== null))->save();
    }

    /**
     * The Airbnb inquiry that names this thread as its chat, when the thread
     * itself did not say which inquiry it began with.
     */
    private function inquiryOfThread(ChannelAccount $account, ChannelMessagePayload $payload): ?Reservation
    {
        if ($payload->externalThreadId === null) {
            return null;
        }

        $found = Reservation::query()
            ->where('channel_account_id', $account->getKey())
            ->where('source_metadata->message_thread_id', $payload->externalThreadId)
            ->with(['property', 'listing', 'guest'])
            ->limit(2)
            ->get();

        return $found->count() === 1 ? $found->first() : null;
    }

    /**
     * The property here that a thread with no room belongs to: the channel
     * names its own property, and every room linked from that property is on
     * the same one here. Null when it is not linked, or linked to several.
     */
    private function propertyOfThread(ChannelAccount $account, ChannelMessagePayload $payload): ?string
    {
        $channelProperty = $payload->attachments['channel_property_id'] ?? null;

        if (($payload->attachments['needs_mapping'] ?? null) === null || ! is_string($channelProperty) || $channelProperty === '') {
            return null;
        }

        $properties = ChannelListing::query()
            ->with('listing')
            ->where('channel_account_id', $account->getKey())
            ->whereNotNull('listing_id')
            ->get()
            ->filter(fn (ChannelListing $mapping): bool => ($mapping->metadata[$account->channel]['property_id'] ?? null) === $channelProperty)
            ->map(fn (ChannelListing $mapping): ?string => $mapping->property_id ?? $mapping->listing?->property_id)
            ->filter()
            ->unique()
            ->values();

        return $properties->count() === 1 ? (string) $properties->first() : null;
    }

    /**
     * Which of our listings this thread is about.
     *
     * Only ever by an explicit mapping. Guessing from a thread's own fields
     * would put a guest's message against the wrong property, and the whole
     * point of the mapping table is that somebody decided this.
     */
    private function mappingFor(ChannelAccount $account, ChannelMessagePayload $payload): ?ChannelListing
    {
        $listingId = $payload->attachments['listing_id']
            ?? $payload->attachments['property_id']
            ?? null;

        if (! is_string($listingId) || trim($listingId) === '') {
            return null;
        }

        return ChannelListing::query()
            ->with('listing')
            ->where('channel_account_id', $account->getKey())
            ->where('external_listing_id', trim($listingId))
            ->whereNotNull('listing_id')
            ->first();
    }
}
