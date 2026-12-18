<?php

declare(strict_types=1);

namespace Tests\Feature\WhatsApp;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelWebhookEvent;
use App\Domain\Channels\Services\ChannelMessageImporter;
use App\Domain\Guests\Models\Guest;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\WhatsApp\Support\WhatsApp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class WhatsAppWebhookTest extends TestCase
{
    use BuildsWhatsApp, RefreshDatabase;

    /** A 1x1 PNG, so the stored file is a real picture. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private ChannelAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpWhatsApp();
        $this->account = $this->connectWhatsApp();
    }

    public function test_meta_verification_gets_the_challenge_back_as_plain_text(): void
    {
        $response = $this->get('/webhooks/whatsapp/'.$this->account->getKey().'?hub.mode=subscribe&hub.verify_token='.self::VERIFY_TOKEN.'&hub.challenge=1158201444');

        $response->assertOk();
        $this->assertSame('1158201444', $response->getContent());
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));

        $this->actingForOrganization($this->organization);
        $this->assertNotNull($this->account->fresh()->metadata['webhook_verified_at'] ?? null);
    }

    public function test_verification_with_the_wrong_token_is_refused(): void
    {
        $this->get('/webhooks/whatsapp/'.$this->account->getKey().'?hub.mode=subscribe&hub.verify_token=a-guess&hub.challenge=1158201444')
            ->assertForbidden();

        $this->get('/webhooks/whatsapp/'.$this->account->getKey().'?hub.mode=subscribe&hub.challenge=1158201444')
            ->assertForbidden();

        $this->get('/webhooks/whatsapp/'.Str::ulid().'?hub.mode=subscribe&hub.verify_token='.self::VERIFY_TOKEN.'&hub.challenge=1')
            ->assertForbidden();

        $this->actingForOrganization($this->organization);
        $this->assertNull($this->account->fresh()->metadata['webhook_verified_at'] ?? null);
    }

    public function test_an_event_without_a_signature_is_refused_and_not_recorded(): void
    {
        $this->webhook($this->account, $this->messagesEvent([$this->text('Hello')]), secret: null)
            ->assertForbidden();

        $this->assertSame(0, ChannelWebhookEvent::query()->count());
        $this->assertSame(0, Conversation::query()->count());
    }

    public function test_an_event_signed_with_another_secret_is_refused(): void
    {
        $this->webhook($this->account, $this->messagesEvent([$this->text('Hello')]), secret: 'not-the-app-secret')
            ->assertForbidden();

        $this->assertSame(0, ChannelWebhookEvent::query()->count());
        $this->assertSame(0, Message::query()->count());
    }

    public function test_a_signed_message_opens_the_conversation_and_records_the_message_once(): void
    {
        $event = $this->messagesEvent([$this->text('Hi, is early check-in possible?', 'wamid.IN.1')]);

        $this->webhook($this->account, $event)->assertOk()->assertJson(['status' => 'accepted']);
        // Meta delivering the same event again.
        $this->webhook($this->account, $event)->assertOk()->assertJson(['status' => 'duplicate']);

        // And the same message inside a different delivery.
        $again = $this->messagesEvent([$this->text('Hi, is early check-in possible?', 'wamid.IN.1')]);
        $again['entry'][0]['changes'][0]['value']['statuses'] = [];
        $this->webhook($this->account, $again)->assertOk()->assertJson(['status' => 'accepted']);

        $conversation = Conversation::query()->sole();
        $this->assertSame('whatsapp', $conversation->channel);
        $this->assertSame(self::WA_ID, $conversation->external_thread_id);
        $this->assertSame($this->account->getKey(), $conversation->channel_account_id);
        $this->assertSame('Ayse Yilmaz', $conversation->metadata['whatsapp']['profile_name']);
        $this->assertSame('+'.self::WA_ID, $conversation->metadata['whatsapp']['phone']);
        $this->assertSame(1, $conversation->unread_count);

        $message = Message::query()->sole();
        $this->assertSame('Hi, is early check-in possible?', $message->body);
        $this->assertSame(Message::INBOUND, $message->direction);
        $this->assertSame('whatsapp', $message->transport);
        $this->assertSame('wamid.IN.1', $message->external_message_id);

        // Two deliveries recorded (the identical one was not); the second
        // found its message already known.
        $this->assertSame(2, ChannelWebhookEvent::query()->count());
        $this->assertSame(1, ChannelWebhookEvent::query()->where('status', ChannelWebhookEvent::PROCESSED)->count());
        $this->assertStringContainsString('1 already known', (string) ChannelWebhookEvent::query()->where('status', ChannelWebhookEvent::IGNORED)->value('outcome'));
    }

    public function test_the_sender_is_linked_to_their_guest_and_booking_by_phone(): void
    {
        $guest = Guest::query()->create([
            'organization_id' => $this->organization->getKey(),
            'first_name' => 'Ayse',
            'last_name' => 'Yilmaz',
            'phone' => '+90 555 123 45 67',
        ]);
        $reservation = $this->reservation($guest, CarbonImmutable::today()->addDays(3), CarbonImmutable::today()->addDays(6));

        $this->webhook($this->account, $this->messagesEvent([$this->text('What is the door code?')]))->assertOk();

        $conversation = Conversation::query()->sole();
        $this->assertSame($guest->getKey(), $conversation->guest_id);
        $this->assertSame($reservation->getKey(), $conversation->reservation_id);
        $this->assertSame($this->property->getKey(), $conversation->property_id);
        $this->assertSame($this->listing->getKey(), $conversation->listing_id);
        $this->assertArrayNotHasKey(ChannelMessageImporter::NEEDS_ROOM, $conversation->metadata);
        $this->assertSame('Ayse Yilmaz', Message::query()->sole()->author_name);
    }

    public function test_a_sender_nothing_matches_waits_for_a_room_when_there_is_no_default_property(): void
    {
        $this->webhook($this->account, $this->messagesEvent([$this->text('Do you have rooms in May?')], from: '447700900123', name: 'Sam'))->assertOk();

        $conversation = Conversation::query()->sole();
        $this->assertNull($conversation->property_id);
        $this->assertNull($conversation->guest_id);
        $this->assertNull($conversation->reservation_id);
        $this->assertArrayHasKey(ChannelMessageImporter::NEEDS_ROOM, $conversation->metadata);
        // Handed to a person: the bot does not answer until a room is chosen.
        $this->assertNotNull($conversation->needs_human_at);
        $this->assertSame('Sam', $conversation->subject);
    }

    public function test_the_default_property_takes_a_sender_nothing_matches(): void
    {
        $this->account->forceFill(['settings' => ['business_account_id' => self::BUSINESS_ACCOUNT_ID, 'default_property_id' => $this->property->getKey()]])->save();

        $this->webhook($this->account, $this->messagesEvent([$this->text('Do you have rooms in May?')], from: '447700900123', name: 'Sam'))->assertOk();

        $conversation = Conversation::query()->sole();
        $this->assertSame($this->property->getKey(), $conversation->property_id);
        $this->assertNull($conversation->listing_id);
        $this->assertArrayNotHasKey(ChannelMessageImporter::NEEDS_ROOM, $conversation->metadata);
        $this->assertNull($conversation->needs_human_at);
    }

    public function test_events_for_another_number_are_ignored(): void
    {
        $this->webhook($this->account, $this->messagesEvent([$this->text('Hello')], phoneNumberId: '999999999999'))->assertOk();

        $this->assertSame(0, Conversation::query()->count());
        $this->assertSame(ChannelWebhookEvent::IGNORED, ChannelWebhookEvent::query()->sole()->status);
    }

    public function test_delivery_reports_move_our_message_forward_and_never_back(): void
    {
        $conversation = $this->whatsAppConversation($this->account);
        $message = $this->outbound($conversation, 'wamid.OUT.1');

        $this->webhook($this->account, $this->statusesEvent([['id' => 'wamid.OUT.1', 'status' => 'delivered']]))->assertOk();
        $this->assertSame('delivered', $message->fresh()->status);
        $this->assertNotNull($message->fresh()->delivered_at);

        $this->webhook($this->account, $this->statusesEvent([['id' => 'wamid.OUT.1', 'status' => 'read']]))->assertOk();
        $this->assertSame('read', $message->fresh()->status);
        $this->assertNotNull($message->fresh()->read_at);

        // A late "sent" report does not move it back.
        $this->webhook($this->account, $this->statusesEvent([['id' => 'wamid.OUT.1', 'status' => 'sent', 'conversation' => ['id' => 'c1']]]))->assertOk();
        $this->assertSame('read', $message->fresh()->status);
    }

    public function test_a_failed_delivery_keeps_metas_reason_and_the_window_refusal_reads_as_the_window(): void
    {
        $conversation = $this->whatsAppConversation($this->account);
        $undeliverable = $this->outbound($conversation, 'wamid.OUT.2');
        $late = $this->outbound($conversation, 'wamid.OUT.3');

        $this->webhook($this->account, $this->statusesEvent([
            ['id' => 'wamid.OUT.2', 'status' => 'failed', 'errors' => [['code' => 131026, 'title' => 'Message undeliverable', 'error_data' => ['details' => 'The number is not on WhatsApp.']]]],
            ['id' => 'wamid.OUT.3', 'status' => 'failed', 'errors' => [['code' => 131047, 'title' => 'Re-engagement message']]],
        ]))->assertOk();

        $this->assertSame('failed', $undeliverable->fresh()->status);
        $this->assertSame('WhatsApp could not deliver it: Message undeliverable. The number is not on WhatsApp.', $undeliverable->fresh()->failure_reason);
        $this->assertSame('failed', $late->fresh()->status);
        $this->assertSame(WhatsApp::WINDOW_CLOSED_MESSAGE, $late->fresh()->failure_reason);

        // Failed stays failed.
        $this->webhook($this->account, $this->statusesEvent([['id' => 'wamid.OUT.2', 'status' => 'delivered']]))->assertOk();
        $this->assertSame('failed', $undeliverable->fresh()->status);
    }

    public function test_an_inbound_photo_is_downloaded_from_meta_and_kept_as_an_attachment(): void
    {
        Http::fake([
            self::GRAPH.'4490709327384033' => Http::response([
                'messaging_product' => 'whatsapp',
                'url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=4490709327384033&ext=1&hash=abc',
                'mime_type' => 'image/png',
                'file_size' => 68,
                'id' => '4490709327384033',
            ]),
            'https://lookaside.fbsbx.com/*' => Http::response(base64_decode(self::PNG), 200, ['Content-Type' => 'image/png']),
        ]);

        $this->webhook($this->account, $this->messagesEvent([[
            'id' => 'wamid.IN.PHOTO',
            'timestamp' => (string) CarbonImmutable::now()->getTimestamp(),
            'type' => 'image',
            'image' => ['caption' => 'The key box is empty', 'mime_type' => 'image/png', 'sha256' => 'abc', 'id' => '4490709327384033'],
        ]]))->assertOk();

        $message = Message::query()->sole();
        $this->assertSame('The key box is empty', $message->body);

        $file = MessageAttachment::query()->sole();
        $this->assertSame($message->getKey(), $file->message_id);
        $this->assertSame('4490709327384033', $file->external_reference);
        $this->assertSame('photo.png', $file->name);
        $this->assertTrue($file->isStored());
        $this->assertSame(base64_decode(self::PNG), AttachmentStorage::disk()->get((string) $file->path));

        // The file's address is asked for with the token, and the bytes are
        // read with it, from Meta's own host only.
        Http::assertSent(fn (Request $request): bool => $request->url() === self::GRAPH.'4490709327384033'
            && $request->hasHeader('Authorization', 'Bearer '.self::ACCESS_TOKEN));
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://lookaside.fbsbx.com/')
            && $request->hasHeader('Authorization', 'Bearer '.self::ACCESS_TOKEN));
    }

    public function test_a_disconnected_number_takes_no_events(): void
    {
        $this->account->forceFill(['status' => ChannelAccount::STATUS_DISCONNECTED, 'credentials' => null])->save();

        $this->webhook($this->account, $this->messagesEvent([$this->text('Hello')]))->assertForbidden();

        $this->assertSame(0, ChannelWebhookEvent::query()->count());
    }

    private function outbound(Conversation $conversation, string $wamid): Message
    {
        return Message::query()->create([
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $conversation->getKey(),
            'direction' => Message::OUTBOUND,
            'transport' => 'whatsapp',
            'channel' => 'whatsapp',
            'body' => 'See you tomorrow.',
            'author_type' => 'user',
            'status' => 'sent',
            'sent_at' => now(),
            'external_message_id' => $wamid,
        ]);
    }

    private function reservation(Guest $guest, CarbonImmutable $from, CarbonImmutable $to): Reservation
    {
        return Reservation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'guest_id' => $guest->getKey(),
            'confirmation_code' => 'WA-'.Str::upper(Str::random(8)),
            'source' => 'airbnb',
            'status' => 'confirmed',
            'check_in_date' => $from->toDateString(),
            'check_out_date' => $to->toDateString(),
            'nights' => (int) $from->diffInDays($to),
            'adults' => 2,
            'currency' => 'USD',
        ]);
    }
}
