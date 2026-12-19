<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Services;

use App\Domain\Agents\Models\ReplySuggestion;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Services\ChannelMessageImporter;
use App\Domain\Channels\Support\GoLive;
use App\Domain\Guests\Models\Guest;
use App\Domain\Guests\Support\GuestName;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Messaging\Services\Handoffs;
use App\Domain\Messaging\Services\MessageAttachments;
use App\Domain\Messaging\Services\RoomlessConversations;
use App\Domain\Messaging\Support\AttachmentLines;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\WhatsApp\Jobs\DownloadWhatsAppMedia;
use App\Domain\WhatsApp\Support\WhatsApp;
use App\Domain\WhatsApp\Support\WhatsAppPhone;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a WhatsApp webhook brought: customers' messages and the delivery
 * reports for ours.
 *
 * A message is filed on the conversation for the sender's number (the
 * channel `whatsapp`, the thread id their `wa_id`), opened on first contact
 * and tied to the guest with that phone number and to their current or next
 * booking; else to the connection's default property; else it waits, without
 * a property, for a person to choose the room (the bot does not answer until
 * then). It is recorded with the inbox's own recorder, so unread counts,
 * translation, topics, readings of its files and the agent's automatic reply
 * all follow as for a channel guest's message. Meta's message id (`wamid`)
 * is the de-duplication key: a webhook delivered twice records it once.
 *
 * A delivery report moves our message forward (sent, delivered, read) and
 * never back; a failure keeps Meta's reason on it.
 */
class WhatsAppInbound
{
    /** How far each report takes a message; a report never moves it back. */
    private const PROGRESS = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    /** Not something to answer: a reaction, a sticker, or what WhatsApp cannot show. */
    private const NOT_ANSWERED = ['reaction', 'sticker', 'unsupported', 'unknown', 'order'];

    public function __construct(
        private readonly ConversationService $conversations,
        private readonly TenantContext $tenancy,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  the webhook's body, as Meta sent it
     * @return array{messages: int, duplicates: int, statuses: int, ignored: int}
     */
    public function process(ChannelAccount $account, array $payload): array
    {
        $tally = ['messages' => 0, 'duplicates' => 0, 'statuses' => 0, 'ignored' => 0];

        foreach ($this->list($payload['entry'] ?? null) as $entry) {
            foreach ($this->list($entry['changes'] ?? null) as $change) {
                $value = $change['value'] ?? null;

                if (($change['field'] ?? null) !== 'messages' || ! is_array($value)) {
                    $tally['ignored']++;

                    continue;
                }

                // Meant for this number only: an app serving several numbers
                // must not file one number's customers under another's.
                $number = $value['metadata']['phone_number_id'] ?? null;

                if ($number !== null && (string) $number !== (string) $account->external_account_id) {
                    $tally['ignored']++;

                    continue;
                }

                $names = [];

                foreach ($this->list($value['contacts'] ?? null) as $contact) {
                    $id = WhatsAppPhone::digits(is_scalar($contact['wa_id'] ?? null) ? (string) $contact['wa_id'] : null);
                    $name = $contact['profile']['name'] ?? null;

                    if ($id !== null && is_string($name) && trim($name) !== '') {
                        $names[$id] = Str::limit(trim($name), 120, '');
                    }
                }

                foreach ($this->list($value['messages'] ?? null) as $message) {
                    $tally[$this->message($account, $message, $names)]++;
                }

                foreach ($this->list($value['statuses'] ?? null) as $status) {
                    $tally[$this->status($status)]++;
                }
            }
        }

        return $tally;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $names  profile names by wa_id
     * @return 'messages'|'duplicates'|'ignored'
     */
    private function message(ChannelAccount $account, array $data, array $names): string
    {
        $wamid = is_string($data['id'] ?? null) ? $data['id'] : '';
        $from = WhatsAppPhone::digits(is_scalar($data['from'] ?? null) ? (string) $data['from'] : null);
        $type = is_string($data['type'] ?? null) ? $data['type'] : 'unknown';

        if ($wamid === '' || $from === null) {
            return 'ignored';
        }

        $read = $this->read($type, $data);

        if ($read === null) {
            return 'ignored';
        }

        [$body, $files] = $read;
        $sentAt = is_numeric($data['timestamp'] ?? null)
            ? CarbonImmutable::createFromTimestamp((int) $data['timestamp'])
            : CarbonImmutable::now();
        $profile = $names[$from] ?? null;

        $recorded = DB::transaction(function () use ($account, $wamid, $from, $type, $body, $files, $sentAt, $profile, $data): ?array {
            // One webhook at a time per number: two deliveries of the same
            // first message must make one conversation and one message.
            ChannelAccount::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();

            if (Message::query()->where('channel', WhatsApp::CHANNEL)->where('external_message_id', $wamid)->exists()) {
                return null;
            }

            $conversation = $this->conversationFor($account, $from, $profile);
            $this->remember($conversation, $from, $profile, $type === 'reaction' ? null : $sentAt);

            $waiting = isset($conversation->metadata[ChannelMessageImporter::NEEDS_ROOM]);
            $answerable = ! in_array($type, self::NOT_ANSWERED, true);

            $message = $this->conversations->recordInbound($conversation, [
                'body' => $body,
                'transport' => WhatsApp::TRANSPORT,
                'channel' => WhatsApp::CHANNEL,
                'author_name' => $conversation->guest?->fullName() ?? $profile ?? '+'.$from,
                'external_message_id' => $wamid,
                'sent_at' => $sentAt,
                'metadata' => [WhatsApp::METADATA => array_filter([
                    'type' => $type,
                    // The message this one answers, when the customer used
                    // WhatsApp's reply.
                    'context_id' => is_string($data['context']['id'] ?? null) ? $data['context']['id'] : null,
                ])],
            ], allowAutomaticReply: $answerable && ! $waiting && $sentAt->greaterThanOrEqualTo(GoLive::at()));

            if ($files !== []) {
                app(MessageAttachments::class)->recordFromChannel($message, $files);
                $this->previewFiles($conversation, $message);
            }

            return [$message, $conversation, $waiting && $answerable];
        });

        if ($recorded === null) {
            return 'duplicates';
        }

        [$message, $conversation, $handOver] = $recorded;

        // The file now, while Meta's link for it still works.
        foreach ($message->files()->get() as $file) {
            DownloadWhatsAppMedia::dispatch((string) $file->getKey(), (string) $file->organization_id);
        }

        // No home known for this number: a person chooses the room.
        if ($handOver) {
            app(RoomlessConversations::class)->handOver($conversation);
        }

        return 'messages';
    }

    /**
     * The words to record and the files to keep, or null for something that
     * is not a message (a reaction taken back, a system notice).
     *
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: list<array{reference: string, name: string, mime_type: ?string}>}|null
     */
    private function read(string $type, array $data): ?array
    {
        $part = is_array($data[$type] ?? null) ? $data[$type] : [];

        return match ($type) {
            'text' => [(string) ($part['body'] ?? ''), []],
            'image', 'video', 'audio', 'document', 'sticker' => $this->media($type, $part),
            'location' => [$this->location($part), []],
            'contacts' => [$this->contacts($data['contacts'] ?? []), []],
            'button' => [(string) ($part['text'] ?? $part['payload'] ?? ''), []],
            'interactive' => [$this->interactive($part), []],
            'reaction' => $this->reaction($part),
            'order' => ['Sent an order from the catalog.', []],
            'system', 'request_welcome', 'ephemeral' => null,
            default => [sprintf('Sent something WhatsApp cannot show here (%s).', Str::limit($type, 40, '')), []],
        };
    }

    /**
     * @param  array<string, mixed>  $part
     * @return array{0: string, 1: list<array{reference: string, name: string, mime_type: ?string}>}
     */
    private function media(string $type, array $part): array
    {
        $id = is_scalar($part['id'] ?? null) ? (string) $part['id'] : '';
        $mime = is_string($part['mime_type'] ?? null) ? mb_strtolower(trim(explode(';', $part['mime_type'])[0])) : null;
        $caption = is_string($part['caption'] ?? null) ? $part['caption'] : '';

        if ($id === '') {
            return [$caption, []];
        }

        $extension = match ($mime) {
            'image/jpeg' => '.jpg',
            'image/png' => '.png',
            'image/webp' => '.webp',
            'video/mp4' => '.mp4',
            'video/3gpp' => '.3gp',
            'audio/ogg' => '.ogg',
            'audio/mpeg' => '.mp3',
            'audio/mp4' => '.m4a',
            'audio/aac' => '.aac',
            'audio/amr' => '.amr',
            'application/pdf' => '.pdf',
            default => '',
        };

        $name = match ($type) {
            'document' => is_string($part['filename'] ?? null) && trim($part['filename']) !== '' ? trim($part['filename']) : 'document'.$extension,
            'image' => 'photo'.$extension,
            'audio' => (($part['voice'] ?? false) === true ? 'voice-message' : 'audio').$extension,
            'sticker' => 'sticker'.($extension === '' ? '.webp' : $extension),
            default => 'video'.$extension,
        };

        return [$caption, [['reference' => $id, 'name' => $name, 'mime_type' => $mime]]];
    }

    /**
     * @param  array<string, mixed>  $part
     */
    private function location(array $part): string
    {
        $place = implode(', ', array_filter([
            is_string($part['name'] ?? null) ? trim($part['name']) : null,
            is_string($part['address'] ?? null) ? trim($part['address']) : null,
        ]));
        $line = $place === '' ? 'Shared a location.' : 'Shared a location: '.$place;

        if (is_numeric($part['latitude'] ?? null) && is_numeric($part['longitude'] ?? null)) {
            $line .= "\n".sprintf('https://www.google.com/maps?q=%s,%s', $part['latitude'], $part['longitude']);
        }

        return $line;
    }

    private function contacts(mixed $contacts): string
    {
        $lines = [];

        foreach ($this->list($contacts) as $contact) {
            $name = $contact['name']['formatted_name'] ?? null;
            $phones = array_filter(array_map(
                static fn (mixed $phone): ?string => is_array($phone) && is_string($phone['phone'] ?? null) ? $phone['phone'] : null,
                is_array($contact['phones'] ?? null) ? $contact['phones'] : [],
            ));

            $lines[] = 'Shared a contact: '.implode(', ', array_filter([is_string($name) ? $name : null, ...$phones]));
        }

        return $lines === [] ? 'Shared a contact.' : implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $part
     */
    private function interactive(array $part): string
    {
        $reply = $part['button_reply'] ?? $part['list_reply'] ?? null;

        if (is_array($reply)) {
            return implode("\n", array_filter([
                is_string($reply['title'] ?? null) ? $reply['title'] : null,
                is_string($reply['description'] ?? null) ? $reply['description'] : null,
            ])) ?: 'Chose an option.';
        }

        $form = $part['nfm_reply']['body'] ?? null;

        return is_string($form) && trim($form) !== '' ? $form : 'Answered a form.';
    }

    /**
     * A reaction, as a line in the thread. A reaction taken back is nothing.
     *
     * @param  array<string, mixed>  $part
     * @return array{0: string, 1: list<never>}|null
     */
    private function reaction(array $part): ?array
    {
        $emoji = is_string($part['emoji'] ?? null) ? trim($part['emoji']) : '';

        if ($emoji === '') {
            return null;
        }

        $to = is_string($part['message_id'] ?? null) && $part['message_id'] !== ''
            ? Message::query()->where('channel', WhatsApp::CHANNEL)->where('external_message_id', $part['message_id'])->first()
            : null;

        return [$to === null
            ? sprintf('Reacted %s to a message.', $emoji)
            : sprintf('Reacted %s to "%s"', $emoji, Str::limit(trim($to->preview(200)), 80, '...')), []];
    }

    /**
     * The conversation for this number on this connection, opened on first
     * contact.
     */
    private function conversationFor(ChannelAccount $account, string $from, ?string $profile): Conversation
    {
        $existing = Conversation::query()
            ->where('channel', WhatsApp::CHANNEL)
            ->where('channel_account_id', $account->getKey())
            ->where('external_thread_id', $from)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        [$guest, $reservation] = $this->match($from);
        $propertyId = $reservation?->property_id ?? $this->defaultProperty($account);
        $metadata = [WhatsApp::METADATA => ['wa_id' => $from, 'phone' => '+'.$from, 'profile_name' => $profile]];

        if ($propertyId === null) {
            $metadata[ChannelMessageImporter::NEEDS_ROOM] = [
                'reason' => 'No booking or default property matched this WhatsApp number, so which home and room the guest means is not known.',
                'channel_property_id' => null,
                'since' => CarbonImmutable::now()->toIso8601String(),
            ];
        }

        // A guest the booking knew only as "Guest" takes their WhatsApp name.
        if ($guest !== null && $profile !== null) {
            GuestName::fill($guest, $profile);
        }

        return $this->conversations->open([
            'participant_type' => 'guest',
            'status' => Conversation::STATUS_OPEN,
            'channel' => WhatsApp::CHANNEL,
            'channel_account_id' => $account->getKey(),
            'external_thread_id' => $from,
            'guest_id' => $guest?->getKey(),
            'reservation_id' => $reservation?->getKey(),
            'property_id' => $propertyId,
            'listing_id' => $reservation?->listing_id,
            'subject' => $guest === null ? ($profile ?? '+'.$from) : null,
            'metadata' => $metadata,
        ]);
    }

    /**
     * The number and the customer's WhatsApp name on the conversation, and
     * when they last wrote (which opens the 24-hour window).
     */
    private function remember(Conversation $conversation, string $from, ?string $profile, ?CarbonImmutable $wrote): void
    {
        $metadata = $conversation->metadata ?? [];
        $whatsapp = is_array($metadata[WhatsApp::METADATA] ?? null) ? $metadata[WhatsApp::METADATA] : [];
        $whatsapp['wa_id'] = $from;
        $whatsapp['phone'] = '+'.$from;
        $whatsapp['profile_name'] = $profile ?? ($whatsapp['profile_name'] ?? null);

        if ($wrote !== null) {
            $previous = is_string($whatsapp['last_customer_message_at'] ?? null) ? CarbonImmutable::parse($whatsapp['last_customer_message_at']) : null;

            // Redelivered late, an older message does not shorten the window.
            if ($previous === null || $wrote->greaterThan($previous)) {
                $whatsapp['last_customer_message_at'] = $wrote->toIso8601String();
            }
        }

        $metadata[WhatsApp::METADATA] = $whatsapp;

        if ($metadata !== $conversation->metadata) {
            $conversation->forceFill(['metadata' => $metadata])->save();
        }
    }

    /**
     * The guest with this number, and their current or next stay. Several
     * guests with the number: the one with a stay coming, else the latest.
     *
     * @return array{0: Guest|null, 1: Reservation|null}
     */
    private function match(string $digits): array
    {
        $guests = Guest::query()->where('phone_normalised', Guest::normalisePhone($digits))->limit(10)->get();

        // Written without the country code, or with a leading 0.
        if ($guests->isEmpty() && strlen($digits) >= 10) {
            $tail = '%'.substr($digits, -9);
            $guests = Guest::query()
                ->where(fn ($query) => $query
                    ->where('phone_normalised', 'like', $tail)
                    ->orWhereRaw("regexp_replace(coalesce(secondary_phone, ''), '[^0-9]', '', 'g') like ?", [$tail]))
                ->limit(10)
                ->get();
        }

        if ($guests->isEmpty()) {
            return [null, null];
        }

        $zone = $this->tenancy->organization()?->timezone;
        $today = CarbonImmutable::now(is_string($zone) && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'UTC')->toDateString();

        $stay = Reservation::query()
            ->whereIn('guest_id', $guests->modelKeys())
            ->whereIn('status', [ReservationStatus::Tentative->value, ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value])
            ->whereDate('check_out_date', '>=', $today)
            ->orderBy('check_in_date')
            ->first();

        $guest = $stay === null
            ? $guests->sortByDesc('updated_at')->first()
            : $guests->firstWhere('id', $stay->guest_id);

        return [$guest, $stay];
    }

    private function defaultProperty(ChannelAccount $account): ?string
    {
        $id = $account->settings['default_property_id'] ?? null;

        return is_string($id) && $id !== '' && Property::query()->whereKey($id)->exists() ? $id : null;
    }

    /**
     * A message that is only a photo or a file reads "Photo" or "File:
     * name.pdf" in the list, rather than nothing.
     */
    private function previewFiles(Conversation $conversation, Message $message): void
    {
        if (trim($message->body) !== '') {
            return;
        }

        $label = AttachmentLines::label($message->files()->get()
            ->map(static fn (MessageAttachment $file): array => [$file->kind, $file->name])
            ->values()
            ->all());

        if ($label !== '') {
            $conversation->forceFill(['last_message_preview' => Str::limit($label, 250, '')])->save();
        }
    }

    /**
     * A delivery report for one of our messages.
     *
     * @param  array<string, mixed>  $data
     * @return 'statuses'|'ignored'
     */
    private function status(array $data): string
    {
        $wamid = is_string($data['id'] ?? null) ? $data['id'] : '';
        $status = is_string($data['status'] ?? null) ? $data['status'] : '';

        if ($wamid === '' || $status === '') {
            return 'ignored';
        }

        $at = is_numeric($data['timestamp'] ?? null) ? CarbonImmutable::createFromTimestamp((int) $data['timestamp']) : CarbonImmutable::now();
        $message = Message::query()
            ->where('channel', WhatsApp::CHANNEL)
            ->where('direction', Message::OUTBOUND)
            ->where('external_message_id', $wamid)
            ->first();

        if ($message === null) {
            // A photo or file we sent travels as a message of its own.
            $file = MessageAttachment::query()->where('external_message_id', $wamid)->first();

            if ($file !== null && $status === 'failed') {
                $file->forceFill(['failure_reason' => $this->failure($data)])->save();

                return 'statuses';
            }

            return $file === null ? 'ignored' : 'statuses';
        }

        if ($status === 'failed') {
            if ($message->status !== 'failed') {
                $reason = $this->failure($data);
                $message->forceFill(['status' => 'failed', 'failed_at' => $at, 'failure_reason' => $reason])->save();
                $this->tellAboutAgentReply($message, $reason);
            }

            return 'statuses';
        }

        if (! isset(self::PROGRESS[$status]) || $message->status === 'failed'
            || self::PROGRESS[$status] <= (self::PROGRESS[$message->status] ?? 0)) {
            return isset(self::PROGRESS[$status]) ? 'statuses' : 'ignored';
        }

        $message->forceFill(array_filter([
            'status' => $status,
            'delivered_at' => $status === 'sent' ? null : ($message->delivered_at ?? $at),
            'read_at' => $status === 'read' ? ($message->read_at ?? $at) : null,
        ], static fn (mixed $value): bool => $value !== null))->save();

        return 'statuses';
    }

    /**
     * Meta's reason, as a sentence. Its "re-engagement" refusal is the
     * closed window, said in the composer's own words.
     *
     * @param  array<string, mixed>  $data
     */
    private function failure(array $data): string
    {
        $error = $this->list($data['errors'] ?? null)[0] ?? [];

        if ((int) ($error['code'] ?? 0) === 131047) {
            return WhatsApp::WINDOW_CLOSED_MESSAGE;
        }

        $title = is_string($error['title'] ?? null) ? trim($error['title']) : (is_string($error['message'] ?? null) ? trim($error['message']) : '');
        $details = is_string($error['error_data']['details'] ?? null) ? trim($error['error_data']['details']) : '';
        $words = $details !== '' && ! str_contains($title, $details) ? rtrim($title, '.').'. '.$details : $title;

        return Str::limit('WhatsApp could not deliver it: '.($words === '' ? 'no reason given.' : $words), 250, '...');
    }

    /**
     * The agent's automatic reply was taken and then not delivered: the
     * guest is waiting again, so a person is asked to answer.
     */
    private function tellAboutAgentReply(Message $reply, string $reason): void
    {
        $answering = $reply->metadata['automatic_reply_to'] ?? null;

        if (! is_string($answering) || $reply->conversation === null) {
            return;
        }

        app(Handoffs::class)->flag(
            $reply->conversation,
            'The agent\'s reply did not reach the guest. '.$reason,
            Message::query()->whereKey($answering)->first(),
            ReplySuggestion::TRIGGER_FAILED,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
