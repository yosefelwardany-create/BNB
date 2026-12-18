<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Services\ChannelMessageImporter;
use App\Domain\Guests\Models\Guest;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use App\Domain\WhatsApp\Services\WhatsAppTemplates;
use App\Domain\WhatsApp\Support\WhatsApp;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * A connected WhatsApp number with four sample conversations, for screenshots.
 *
 * Not part of DatabaseSeeder or DemoSeeder. Run it on its own:
 *
 *     php artisan db:seed --class=WhatsAppDemoSeeder
 *
 * It uses the oldest organization. For another one, pass its slug or id:
 *
 *     php artisan tinker --execute="(new Database\Seeders\WhatsAppDemoSeeder)->run('its-slug')"
 *
 * The four conversations: one inside the 24-hour window with a reply the agent
 * held for review and an internal note; one whose window has closed; one with
 * a photo; and one linked to a booking, answered by the agent.
 *
 * The connection's keys are made up (the token reads demo-not-a-real-token)
 * and nothing here talks to Meta. Rows are written directly rather than
 * through the webhook, so no agent reply, translation or classification is
 * started. The approved templates are a sample list kept in the cache for a
 * week, so the template picker opens without asking Meta (run this with the
 * web server's CACHE_STORE, so they land where it reads). Sending from the
 * demo, or checking the connection, does ask Meta, which refuses the made-up
 * token; run this again to put the demo back as it was.
 *
 * Run again, the demo number's conversations are replaced. An organization
 * with a WhatsApp number of its own is left alone.
 */
class WhatsAppDemoSeeder extends Seeder
{
    public const PHONE_NUMBER_ID = '100000000000001';

    public const BUSINESS_ACCOUNT_ID = '100000000000002';

    public const DISPLAY_PHONE_NUMBER = '+44 7700 900000';

    public const ACCESS_TOKEN = 'demo-not-a-real-token';

    private CarbonImmutable $now;

    private ?User $member = null;

    /** Whether the fourth conversation found a booking to link to. */
    private bool $linked = false;

    public function run(?string $organization = null): void
    {
        $tenancy = app(TenantContext::class);
        $found = $tenancy->withoutScope(fn (): ?Organization => $this->organization($organization));

        if ($found === null) {
            $this->command?->warn($organization === null
                ? 'No organization found, so the WhatsApp demo was not added.'
                : sprintf('No organization has the slug or id "%s", so the WhatsApp demo was not added.', $organization));

            return;
        }

        $this->now = CarbonImmutable::now();

        $account = $tenancy->runAs($found, function () use ($found): ?ChannelAccount {
            // Whose name the replies and the note carry: the earliest member.
            $this->member = $found->users()->orderBy('memberships.created_at')->first();

            return DB::transaction(fn (): ?ChannelAccount => $this->build($found));
        });

        if ($account === null) {
            $this->command?->warn(sprintf('%s has a WhatsApp number of its own, so the demo was not added.', $found->name));

            return;
        }

        // After the rows are in, so a cache that cannot be reached costs the
        // sample templates only.
        try {
            Cache::put(WhatsAppTemplates::cacheKey($account), $this->templates(), $this->now->addWeek());
        } catch (Throwable $exception) {
            $this->command?->warn(sprintf('The sample templates were not kept (%s), so the template picker will ask Meta for them.', $exception::class));
        }

        $this->command?->info(sprintf(
            'WhatsApp demo added to %s: a connected number with made-up keys and 4 conversations%s.',
            $found->name,
            $this->linked ? '' : ' (no booking with a guest was found to link the fourth to)',
        ));
    }

    private function organization(?string $key): ?Organization
    {
        if ($key !== null && trim($key) !== '') {
            return Organization::query()
                ->where('slug', trim($key))
                ->orWhere('id', trim($key))
                ->first();
        }

        return Organization::query()->orderBy('created_at')->orderBy('id')->first();
    }

    /** The demo number with its conversations, or null when the organization has a number of its own. */
    private function build(Organization $organization): ?ChannelAccount
    {
        $accounts = ChannelAccount::query()->forChannel(WhatsApp::CHANNEL)->get();
        $own = $accounts->first(fn (ChannelAccount $account): bool => $account->external_account_id !== self::PHONE_NUMBER_ID
            && $account->status !== ChannelAccount::STATUS_DISCONNECTED);

        if ($own !== null) {
            return null;
        }

        $account = $accounts->first(fn (ChannelAccount $account): bool => $account->external_account_id === self::PHONE_NUMBER_ID);

        if ($account !== null) {
            $this->clear($account);
        }

        $properties = Property::query()
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(2)
            ->get();
        $home = $properties->first();
        $other = $properties->get(1) ?? $home;

        $account = $this->connect($organization, $account ?? new ChannelAccount, $home);
        $stay = $this->stay($organization);

        $this->windowOpenWithHeldDraft($account, $home);
        $this->windowClosed($account, $home);
        $this->photo($account, $other);
        $this->booking($account, $stay, $home);

        $account->forceFill(['last_synced_at' => $this->now->subMinutes(35)])->save();
        $this->linked = $stay !== null;

        return $account;
    }

    /** The demo number's earlier conversations and their photos. */
    private function clear(ChannelAccount $account): void
    {
        $conversations = Conversation::query()->where('channel_account_id', $account->getKey())->pluck('id');

        if ($conversations->isEmpty()) {
            return;
        }

        MessageAttachment::query()
            ->whereIn('conversation_id', $conversations)
            ->whereNotNull('disk')
            ->whereNotNull('path')
            ->get()
            ->each(fn (MessageAttachment $file) => Storage::disk((string) $file->disk)
                ->delete(array_values(array_filter([$file->path, $file->thumbnail_path]))));

        // Their messages and files go with them.
        Conversation::query()->whereIn('id', $conversations)->delete();
    }

    private function connect(Organization $organization, ChannelAccount $account, ?Property $home): ChannelAccount
    {
        $account->forceFill([
            'organization_id' => $organization->getKey(),
            'channel' => WhatsApp::CHANNEL,
            'name' => 'WhatsApp '.self::DISPLAY_PHONE_NUMBER,
            'external_account_id' => self::PHONE_NUMBER_ID,
            // Made up. The two phrases are random, so nobody can sign a
            // webhook for the demo number with words read from this file.
            'credentials' => [
                'access_token' => self::ACCESS_TOKEN,
                'app_secret' => 'demo-'.Str::random(40),
                'verify_token' => 'demo-'.Str::random(20),
            ],
            'status' => ChannelAccount::STATUS_CONNECTED,
            'connected_at' => $this->now->subDays(3),
            'last_verified_at' => $this->now->subMinutes(10),
            'last_error' => null,
            'import_reservations' => false,
            'created_by_id' => $this->member?->getKey(),
            'settings' => [
                'business_account_id' => self::BUSINESS_ACCOUNT_ID,
                'default_property_id' => $home?->getKey(),
            ],
            'metadata' => [
                'display_phone_number' => self::DISPLAY_PHONE_NUMBER,
                'verified_name' => Str::limit((string) $organization->name, 120, ''),
                'quality_rating' => 'GREEN',
                'webhook_subscribed' => true,
                'webhook_verified_at' => $this->now->subDays(3)->addMinutes(4)->toIso8601String(),
                'demo' => true,
            ],
        ])->save();

        return $account;
    }

    /** A booking with a guest, coming or under way, else the latest one. */
    private function stay(Organization $organization): ?Reservation
    {
        $zone = is_string($organization->timezone) && in_array($organization->timezone, timezone_identifiers_list(), true)
            ? $organization->timezone
            : 'UTC';
        $today = CarbonImmutable::now($zone)->toDateString();

        return Reservation::query()
            ->with('guest')
            ->whereNotNull('guest_id')
            ->whereIn('status', [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value])
            ->whereDate('check_out_date', '>=', $today)
            ->orderBy('check_in_date')
            ->first()
            ?? Reservation::query()
                ->with('guest')
                ->whereNotNull('guest_id')
                ->whereIn('status', [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value, ReservationStatus::CheckedOut->value])
                ->orderByDesc('check_in_date')
                ->first();
    }

    /**
     * A new guest asking about a stay: answered once, then a second question
     * the agent drafted a reply to and held, and a colleague's note.
     */
    private function windowOpenWithHeldDraft(ChannelAccount $account, ?Property $home): void
    {
        $name = 'Hannah Clarke';
        $conversation = $this->conversation($account, '447700900123', $name, $home);

        $asked = $this->fromGuest($conversation, $this->now->subMinutes(160), $name, 'Hi! Is your apartment free next weekend, Friday to Sunday, for two adults and a baby?');
        $answered = $this->fromUs($conversation, $this->now->subMinutes(145), 'Hi Hannah, thanks for getting in touch. Yes, next weekend is free, and we can put a travel cot in the bedroom at no extra cost.');
        $latest = $this->fromGuest($conversation, $this->now->subMinutes(35), $name, 'Great, thank you! Is there parking nearby? And could we check in early, around 11am?');

        $reason = 'This property has not enabled sending booking change answers on their own.';
        $draft = 'Hi Hannah, there is a public car park a two-minute walk away. Check-in is from 3pm; we can confirm an earlier time the day before you arrive, once the cleaning is planned.';
        $heldAt = $this->now->subMinutes(34);

        $latest->forceFill(['metadata' => [...$latest->metadata ?? [], 'automatic_reply' => [
            'status' => 'held', 'detail' => $reason, 'reply_id' => null, 'updated_at' => $heldAt->toIso8601String(),
        ]]])->save();

        // Written after the reply above, as the agent would have: a draft
        // older than a reply to the guest is put away.
        $this->note($conversation, $heldAt, "Automatic reply held for review: {$reason}\n\nDraft:\n{$draft}", null, [
            'held_draft' => [
                'reply' => $draft,
                'reason' => $reason,
                'for_message_id' => $latest->getKey(),
                'provider' => null,
                'is_simulated' => false,
            ],
        ]);

        $this->note($conversation, $this->now->subMinutes(20), 'The cleaner finishes at 12 on Fridays, so 1pm is the earliest we can offer, not 11.', $this->member);

        $this->summarise($conversation, [$asked, $answered, $latest], notes: 2, unread: 1, lastAt: $this->now->subMinutes(20));
        $conversation->forceFill(['needs_human_at' => $heldAt, 'needs_human_reason' => $reason])->save();
    }

    /** A guest who last wrote two days ago: only a template can reach them now. */
    private function windowClosed(ChannelAccount $account, ?Property $home): void
    {
        $name = 'Marco Bianchi';
        $conversation = $this->conversation($account, '447700900456', $name, $home);

        $messages = [
            $this->fromGuest($conversation, $this->now->subMinutes(2 * 1440 + 300), $name, 'Hello, I think I left my phone charger in the bedroom, next to the bed. Could you check?'),
            $this->fromUs($conversation, $this->now->subMinutes(2 * 1440 + 280), 'Hi Marco, our cleaner found it. Would you like us to post it to you? Send us your address and we will tell you the cost.'),
            $this->fromGuest($conversation, $this->now->subMinutes(2 * 1440 + 180), $name, 'Yes please, I will send the address tomorrow. Thanks!'),
        ];

        $this->summarise($conversation, $messages, notes: 0, unread: 0, lastAt: $this->now->subMinutes(2 * 1440 + 180));
    }

    /** A guest's photo of a problem in the home. */
    private function photo(ChannelAccount $account, ?Property $property): void
    {
        $name = 'Aisha Rahman';
        $conversation = $this->conversation($account, '447700900321', $name, $property);

        $sent = $this->fromGuest($conversation, $this->now->subMinutes(75), $name, "Hi, the coffee machine shows a red light and won't turn on.", 'image');
        $this->attachPhoto($sent);

        $messages = [
            $sent,
            $this->fromUs($conversation, $this->now->subMinutes(65), 'Sorry about that, Aisha. Please switch it off at the wall for 10 seconds, then on again. If the light stays red, we will bring a replacement this afternoon.'),
            $this->fromGuest($conversation, $this->now->subMinutes(48), $name, 'Tried that, still red. We are out until 5pm, so any time before then is fine.'),
        ];

        $this->summarise($conversation, $messages, notes: 0, unread: 1, lastAt: $this->now->subMinutes(48));
    }

    /** A booked guest the agent answered on its own. */
    private function booking(ChannelAccount $account, ?Reservation $stay, ?Property $home): void
    {
        $guest = $stay?->guest;
        $name = $guest instanceof Guest && trim($guest->fullName()) !== '' ? $guest->fullName() : 'Daniel Okafor';
        $first = $guest instanceof Guest && trim((string) $guest->first_name) !== '' ? trim((string) $guest->first_name) : Str::before($name, ' ');

        $conversation = $this->conversation($account, '447700900654', $name, $stay?->property ?? $home, $stay);

        $today = $this->now->startOfDay();
        $arrives = $stay?->check_in_date;
        $leaves = $stay?->check_out_date;

        if ($stay !== null && $leaves !== null && $leaves->lessThan($today)) {
            $question = "Hi, it's {$first}. Thanks again for a lovely stay. Could you send us an invoice for the booking?";
            $answer = "Hi {$first}, thank you for staying with us. We will email the invoice to you today.";
            $byAgent = false;
        } elseif ($arrives !== null && $arrives->lessThanOrEqualTo($today)) {
            $question = "Hi, it's {$first}. We are settled in, thank you. Is there a hairdryer in the apartment?";
            $answer = "Hi {$first}, glad you have settled in. Yes, there is a hairdryer in the bedroom wardrobe.";
            $byAgent = true;
        } else {
            $day = $arrives?->format('l j F') ?? 'Friday';
            $question = "Hi, it's {$first}. We arrive on {$day} around 6pm. How do we get the keys?";
            $answer = "Hi {$first}, thanks for letting us know. Check-in is self check-in from 3pm, and we will send the door code and directions on the morning of {$day}.";
            $byAgent = true;
        }

        $asked = $this->fromGuest($conversation, $this->now->subMinutes(300), $name, $question);
        $answered = $byAgent
            ? $this->fromAgent($conversation, $this->now->subMinutes(299), $answer, $asked)
            : $this->fromUs($conversation, $this->now->subMinutes(290), $answer);
        $thanks = $this->fromGuest($conversation, $this->now->subMinutes(285), $name, 'Perfect, thank you!');

        $this->summarise($conversation, [$asked, $answered, $thanks], notes: 0, unread: 0, lastAt: $this->now->subMinutes(285));
    }

    private function conversation(ChannelAccount $account, string $waId, string $name, ?Property $property, ?Reservation $stay = null): Conversation
    {
        $metadata = [WhatsApp::METADATA => [
            'wa_id' => $waId,
            'phone' => '+'.$waId,
            'profile_name' => $name,
        ]];

        // No home known: a person chooses the room, as for a real number.
        if ($property === null) {
            $metadata[ChannelMessageImporter::NEEDS_ROOM] = [
                'reason' => 'No booking or default property matched this WhatsApp number, so which home and room the guest means is not known.',
                'channel_property_id' => null,
                'since' => $this->now->toIso8601String(),
            ];
        }

        $conversation = new Conversation;
        $conversation->forceFill([
            'organization_id' => $account->organization_id,
            'participant_type' => 'guest',
            'status' => Conversation::STATUS_OPEN,
            'channel' => WhatsApp::CHANNEL,
            'channel_account_id' => $account->getKey(),
            'external_thread_id' => $waId,
            'guest_id' => $stay?->guest_id,
            'reservation_id' => $stay?->getKey(),
            'property_id' => $property?->getKey(),
            'listing_id' => $stay?->listing_id,
            'subject' => $stay === null ? $name : null,
            'metadata' => $metadata,
        ])->save();

        return $conversation;
    }

    private function fromGuest(Conversation $conversation, CarbonImmutable $at, string $name, string $body, string $type = 'text'): Message
    {
        return $this->write($conversation, $at, [
            'direction' => Message::INBOUND,
            'author_type' => 'guest',
            'author_name' => $name,
            'body' => $body,
            'status' => 'delivered',
            'external_message_id' => $this->wamid(),
            'metadata' => [WhatsApp::METADATA => ['type' => $type]],
        ]);
    }

    /** A colleague's reply, delivered and read. */
    private function fromUs(Conversation $conversation, CarbonImmutable $at, string $body): Message
    {
        $wamid = $this->wamid();

        return $this->write($conversation, $at, [
            'direction' => Message::OUTBOUND,
            'author_type' => 'user',
            'user_id' => $this->member?->getKey(),
            'body' => $body,
            'status' => 'read',
            'delivered_at' => $at->addSeconds(5),
            'read_at' => $at->addMinutes(3),
            'external_message_id' => $wamid,
            'metadata' => ['delivery' => ['transport' => WhatsApp::TRANSPORT, 'live' => true, 'simulated' => false, 'external_id' => $wamid]],
        ]);
    }

    /** The agent's own reply, sent without review, and the receipt on the question. */
    private function fromAgent(Conversation $conversation, CarbonImmutable $at, string $body, Message $question): Message
    {
        $wamid = $this->wamid();

        $reply = $this->write($conversation, $at, [
            'direction' => Message::OUTBOUND,
            'author_type' => 'ai',
            'is_ai_generated' => true,
            'body' => $body,
            'status' => 'read',
            'delivered_at' => $at->addSeconds(5),
            'read_at' => $at->addMinutes(2),
            'external_message_id' => $wamid,
            'metadata' => [
                'automatic_reply_to' => $question->getKey(),
                'delivery' => ['transport' => WhatsApp::TRANSPORT, 'live' => true, 'simulated' => false, 'external_id' => $wamid],
            ],
        ]);

        $question->forceFill(['metadata' => [...$question->metadata ?? [], 'automatic_reply' => [
            'status' => 'sent', 'detail' => 'Automatic reply sent to the guest.', 'reply_id' => $reply->getKey(), 'updated_at' => $at->toIso8601String(),
        ]]])->save();

        return $reply;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function note(Conversation $conversation, CarbonImmutable $at, string $body, ?User $by, array $metadata = []): Message
    {
        return $this->write($conversation, $at, [
            'direction' => Message::INTERNAL,
            'transport' => 'internal',
            'author_type' => 'user',
            'user_id' => $by?->getKey(),
            'is_internal_note' => true,
            'body' => $body,
            'status' => 'sent',
            'sent_at' => null,
            'metadata' => $metadata === [] ? null : $metadata,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function write(Conversation $conversation, CarbonImmutable $at, array $attributes): Message
    {
        $message = new Message;
        $message->forceFill([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->getKey(),
            'channel' => WhatsApp::CHANNEL,
            'transport' => WhatsApp::TRANSPORT,
            'sent_at' => $at,
            'created_at' => $at,
            'updated_at' => $at,
            ...$attributes,
        ])->save();

        return $message;
    }

    /**
     * The thread's counters and times, as recording each message would have
     * left them.
     *
     * @param  list<Message>  $messages  the guest's and the replies, oldest first
     */
    private function summarise(Conversation $conversation, array $messages, int $notes, int $unread, CarbonImmutable $lastAt): void
    {
        $inbound = array_values(array_filter($messages, fn (Message $message): bool => $message->direction === Message::INBOUND));
        $outbound = array_values(array_filter($messages, fn (Message $message): bool => $message->direction === Message::OUTBOUND));
        $latest = $messages[array_key_last($messages)];
        $firstAsked = ($inbound[0] ?? null)?->created_at;
        $firstAnswered = ($outbound[0] ?? null)?->created_at;
        $lastCustomer = $inbound[array_key_last($inbound)]->created_at;

        $metadata = $conversation->metadata ?? [];
        $metadata[WhatsApp::METADATA]['last_customer_message_at'] = CarbonImmutable::instance($lastCustomer)->toIso8601String();

        $conversation->forceFill([
            'messages_count' => count($messages) + $notes,
            'unread_count' => $unread,
            'last_message_at' => $lastAt,
            'last_message_preview' => $latest->preview(250),
            'last_message_direction' => $latest->direction,
            'last_inbound_at' => $lastCustomer,
            'last_outbound_at' => $outbound === [] ? null : $outbound[array_key_last($outbound)]->created_at,
            'first_response_at' => $firstAnswered,
            'first_response_minutes' => $firstAsked !== null && $firstAnswered !== null
                ? (int) round(CarbonImmutable::instance($firstAsked)->diffInMinutes(CarbonImmutable::instance($firstAnswered), true))
                : null,
            'metadata' => $metadata,
            'created_at' => $inbound[0]->created_at,
        ])->save();
    }

    /** A drawn stand-in for the guest's photo, kept like any other file. */
    private function attachPhoto(Message $message): void
    {
        $bytes = $this->drawPhoto();
        $path = AttachmentStorage::newPath((string) $message->organization_id, (string) $message->conversation_id);
        $kept = $bytes !== null && AttachmentStorage::problem() === null && AttachmentStorage::disk()->put($path, $bytes);

        MessageAttachment::query()->create([
            'organization_id' => $message->organization_id,
            'conversation_id' => $message->conversation_id,
            'message_id' => $message->getKey(),
            'source' => MessageAttachment::SOURCE_CHANNEL,
            'kind' => MessageAttachment::KIND_IMAGE,
            'name' => 'photo.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => $bytes === null ? null : strlen($bytes),
            'position' => 0,
            'disk' => $kept ? AttachmentStorage::DISK : null,
            'path' => $kept ? $path : null,
            'fetched_at' => $kept ? $message->created_at : null,
            // No media id: the copy here is the only one, and nothing asks
            // Meta for it.
            'external_reference' => null,
            'external_message_id' => $message->external_message_id,
        ]);
    }

    /** A coffee machine with a red light, drawn, and labelled as a demo. */
    private function drawPhoto(): ?string
    {
        if (! function_exists('imagecreatetruecolor')) {
            return null;
        }

        $width = 960;
        $height = 720;
        $image = imagecreatetruecolor($width, $height);

        if ($image === false) {
            return null;
        }

        for ($y = 0; $y < $height; $y++) {
            $shade = $y / $height;
            $wall = imagecolorallocate($image, (int) (236 - $shade * 34), (int) (228 - $shade * 34), (int) (214 - $shade * 34));
            imageline($image, 0, $y, $width, $y, $wall === false ? 0 : $wall);
        }

        $colour = static fn (int $red, int $green, int $blue, int $alpha = 0): int => (int) imagecolorallocatealpha($image, $red, $green, $blue, $alpha);

        imagefilledrectangle($image, 0, 560, $width, $height, $colour(126, 92, 64));
        imagefilledrectangle($image, 320, 150, 640, 192, $colour(72, 77, 84));
        imagefilledrectangle($image, 330, 190, 630, 560, $colour(46, 50, 56));
        imagefilledrectangle($image, 380, 330, 580, 540, $colour(22, 24, 28));
        imagefilledrectangle($image, 440, 450, 520, 540, $colour(244, 243, 238));
        imagefilledellipse($image, 380, 250, 34, 34, $colour(150, 155, 160));
        imagefilledellipse($image, 432, 250, 34, 34, $colour(150, 155, 160));
        imagefilledellipse($image, 590, 250, 80, 80, $colour(255, 70, 70, 96));
        imagefilledellipse($image, 590, 250, 36, 36, $colour(228, 36, 36));
        imagestring($image, 3, 24, $height - 32, 'Demo photo - not a real guest photo', $colour(255, 255, 255));

        ob_start();
        imagejpeg($image, null, 82);
        $bytes = (string) ob_get_clean();

        return $bytes === '' ? null : $bytes;
    }

    private function wamid(): string
    {
        return 'wamid.DEMO'.Str::upper(Str::random(28));
    }

    /**
     * A sample of approved templates, in the shape the template list keeps.
     *
     * @return list<array{name: string, language: string, category: string, header: string|null, body: string, footer: string|null, placeholders: list<string>, named: bool}>
     */
    private function templates(): array
    {
        return [
            [
                'name' => 'booking_follow_up',
                'language' => 'en',
                'category' => 'UTILITY',
                'header' => null,
                'body' => 'Hi {{1}}, this is {{2}} following up on your message. Reply here and we will help you.',
                'footer' => null,
                'placeholders' => ['1', '2'],
                'named' => false,
            ],
            [
                'name' => 'check_in_details',
                'language' => 'en',
                'category' => 'UTILITY',
                'header' => 'Your check-in details',
                'body' => 'Hi {{1}}, check-in at {{2}} is from {{3}}. Reply to this message if you need anything before you arrive.',
                'footer' => null,
                'placeholders' => ['1', '2', '3'],
                'named' => false,
            ],
            [
                'name' => 'item_left_behind',
                'language' => 'en',
                'category' => 'UTILITY',
                'header' => null,
                'body' => 'Hi {{1}}, we found something you left behind after your stay. Reply to this message and we will arrange to send it to you.',
                'footer' => null,
                'placeholders' => ['1'],
                'named' => false,
            ],
        ];
    }
}
