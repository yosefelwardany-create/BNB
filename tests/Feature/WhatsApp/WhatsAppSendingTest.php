<?php

declare(strict_types=1);

namespace Tests\Feature\WhatsApp;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\WhatsApp\Support\WhatsApp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppSendingTest extends TestCase
{
    use BuildsWhatsApp, RefreshDatabase;

    /** A 1x1 PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private ChannelAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpWhatsApp();
        $this->account = $this->connectWhatsApp();
        $this->actingAsUser($this->admin, $this->organization);
    }

    public function test_a_reply_inside_the_window_goes_to_meta_as_a_text_message(): void
    {
        Http::fake([self::GRAPH.self::PHONE_NUMBER_ID.'/messages' => Http::response($this->accepted('wamid.OUT.TEXT'))]);
        $conversation = $this->whatsAppConversation($this->account);

        $response = $this->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', ['body' => 'Early check-in at 1pm is fine.'])
            ->assertCreated();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::GRAPH.self::PHONE_NUMBER_ID.'/messages'
            && $request->hasHeader('Authorization', 'Bearer '.self::ACCESS_TOKEN)
            && $request->data() === [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => self::WA_ID,
                'type' => 'text',
                'text' => ['preview_url' => false, 'body' => 'Early check-in at 1pm is fine.'],
            ]);

        $message = Message::query()->findOrFail($response->json('data.id'));
        $this->assertSame('whatsapp', $message->transport);
        $this->assertSame('sent', $message->status);
        $this->assertSame('wamid.OUT.TEXT', $message->external_message_id);
        $this->assertFalse($message->metadata['delivery']['simulated']);
        $this->assertNull($response->json('notice'));
    }

    public function test_free_text_outside_the_window_is_refused_and_nothing_is_sent(): void
    {
        $conversation = $this->whatsAppConversation($this->account, CarbonImmutable::now()->subHours(25));

        $response = $this->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', ['body' => 'Are you still coming?'])
            ->assertUnprocessable();

        $this->assertSame([
            'message' => WhatsApp::WINDOW_CLOSED_MESSAGE,
            'errors' => ['body' => [WhatsApp::WINDOW_CLOSED_MESSAGE]],
            'code' => 'whatsapp_window_closed',
        ], $response->json());
        Http::assertNothingSent();
        $this->assertSame(0, Message::query()->where('direction', Message::OUTBOUND)->count());

        // A note between colleagues is never held by the window.
        $this->postJson('/api/v1/conversations/'.$conversation->getKey().'/notes', ['body' => 'Call her instead.'])->assertCreated();
        Http::assertNothingSent();
    }

    public function test_a_held_draft_is_not_claimed_when_the_window_has_closed(): void
    {
        $conversation = $this->whatsAppConversation($this->account, CarbonImmutable::now()->subHours(30));
        $note = app(ConversationService::class)->addNote($conversation, "Automatic reply held for review: Needs review\n\nDraft:\nYes, parking is free.", [
            'held_draft' => ['reply' => 'Yes, parking is free.', 'reason' => 'Needs review', 'for_message_id' => null, 'provider' => 'scripted', 'is_simulated' => false],
        ]);

        $this->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', ['body' => 'Yes, parking is free.', 'held_draft_id' => $note->getKey()])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'whatsapp_window_closed');

        $this->assertArrayNotHasKey('claim', $note->fresh()->metadata['held_draft']);
        Http::assertNothingSent();
    }

    public function test_meta_refusing_for_the_window_is_said_in_the_windows_words(): void
    {
        Http::fake([self::GRAPH.self::PHONE_NUMBER_ID.'/messages' => Http::response(
            $this->graphError(131047, 'Re-engagement message', 'More than 24 hours have passed since the recipient last replied to the sender number.'),
            400,
        )]);
        $conversation = $this->whatsAppConversation($this->account);

        $response = $this->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', ['body' => 'Hello again'])->assertCreated();

        $message = Message::query()->findOrFail($response->json('data.id'));
        $this->assertSame('failed', $message->status);
        $this->assertSame(WhatsApp::WINDOW_CLOSED_MESSAGE, $message->failure_reason);
    }

    public function test_a_photo_from_the_composer_is_uploaded_to_meta_then_sent_by_its_id(): void
    {
        Http::fake([
            self::GRAPH.self::PHONE_NUMBER_ID.'/media' => Http::response(['id' => '1037543291543636']),
            self::GRAPH.self::PHONE_NUMBER_ID.'/messages' => Http::sequence()
                ->push($this->accepted('wamid.OUT.WORDS'))
                ->push($this->accepted('wamid.OUT.PHOTO')),
        ]);
        $conversation = $this->whatsAppConversation($this->account);

        $upload = $this->post('/api/v1/conversations/'.$conversation->getKey().'/attachments', [
            'file' => UploadedFile::fake()->createWithContent('entrance.png', (string) base64_decode(self::PNG)),
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', [
            'body' => 'This is the entrance.',
            'attachment_ids' => [$upload->json('data.id')],
        ])->assertCreated()->assertJsonPath('notice', null);

        Http::assertSent(fn (Request $request): bool => $request->url() === self::GRAPH.self::PHONE_NUMBER_ID.'/media'
            && $request->isMultipart()
            && $request->hasHeader('Authorization', 'Bearer '.self::ACCESS_TOKEN));
        Http::assertSent(fn (Request $request): bool => $request->url() === self::GRAPH.self::PHONE_NUMBER_ID.'/messages'
            && $request->data() === [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => self::WA_ID,
                'type' => 'image',
                'image' => ['id' => '1037543291543636'],
            ]);

        $file = MessageAttachment::query()->sole();
        $this->assertSame('1037543291543636', $file->external_id);
        $this->assertSame('wamid.OUT.PHOTO', $file->external_message_id);
        $this->assertNull($file->failure_reason);
    }

    public function test_a_template_goes_out_after_the_window_has_closed(): void
    {
        $this->fakeTemplates();
        $conversation = $this->whatsAppConversation($this->account, CarbonImmutable::now()->subDays(3));

        $response = $this->postJson('/api/v1/conversations/'.$conversation->getKey().'/whatsapp-template', [
            'name' => 'stay_follow_up',
            'language' => 'en_US',
            'parameters' => ['Ayse', 'Tuesday'],
        ])->assertCreated();

        $this->assertSame("Your stay\n\nHi Ayse, your room is ready from Tuesday. Reply here with any questions.\n\nSea View Stays", $response->json('data.body'));
        $this->assertSame(['name' => 'stay_follow_up', 'language' => 'en_US'], $response->json('data.metadata.whatsapp_template'));
        $this->assertSame('sent', $response->json('data.status'));

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::GRAPH.self::PHONE_NUMBER_ID.'/messages'
            && $request->data() === [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => self::WA_ID,
                'type' => 'template',
                'template' => [
                    'name' => 'stay_follow_up',
                    'language' => ['code' => 'en_US'],
                    'components' => [['type' => 'body', 'parameters' => [
                        ['type' => 'text', 'text' => 'Ayse'],
                        ['type' => 'text', 'text' => 'Tuesday'],
                    ]]],
                ],
            ]);

        $message = Message::query()->findOrFail($response->json('data.id'));
        $this->assertSame('wamid.OUT.TEMPLATE', $message->external_message_id);
        $this->assertSame(Message::OUTBOUND, $message->direction);
    }

    public function test_a_template_with_named_values_names_each_one(): void
    {
        $this->fakeTemplates();
        $conversation = $this->whatsAppConversation($this->account, CarbonImmutable::now()->subDays(3));

        $this->postJson('/api/v1/conversations/'.$conversation->getKey().'/whatsapp-template', [
            'name' => 'check_in_details',
            'language' => 'tr',
            'parameters' => ['Ayse', '15:00'],
        ])->assertCreated()->assertJsonPath('data.body', 'Merhaba Ayse, giris saati 15:00.');

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/messages')
            && ($request->data()['template']['components'][0]['parameters'] ?? null) === [
                ['type' => 'text', 'parameter_name' => 'guest', 'text' => 'Ayse'],
                ['type' => 'text', 'parameter_name' => 'time', 'text' => '15:00'],
            ]);
    }

    public function test_a_template_with_the_wrong_values_or_name_is_refused_and_nothing_is_sent(): void
    {
        $this->fakeTemplates();
        $conversation = $this->whatsAppConversation($this->account, CarbonImmutable::now()->subDays(3));
        $url = '/api/v1/conversations/'.$conversation->getKey().'/whatsapp-template';

        $this->postJson($url, ['name' => 'stay_follow_up', 'language' => 'en_US', 'parameters' => ['Ayse']])
            ->assertUnprocessable()->assertJsonValidationErrors(['parameters']);
        $this->postJson($url, ['name' => 'stay_follow_up', 'language' => 'en_US', 'parameters' => ['Ayse', '']])
            ->assertUnprocessable()->assertJsonValidationErrors(['parameters.1']);
        $this->postJson($url, ['name' => 'stay_follow_up', 'language' => 'en_US', 'parameters' => ["Ayse\nYilmaz", 'Tuesday']])
            ->assertUnprocessable()->assertJsonValidationErrors(['parameters.0']);
        $this->postJson($url, ['name' => 'not_approved_here', 'language' => 'en_US', 'parameters' => []])
            ->assertUnprocessable()->assertJsonValidationErrors(['name']);

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/messages'));
        $this->assertSame(0, Message::query()->where('direction', Message::OUTBOUND)->count());
    }

    public function test_templates_are_only_for_whatsapp_conversations(): void
    {
        $airbnb = Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'participant_type' => 'guest',
            'status' => Conversation::STATUS_OPEN,
            'channel' => 'airbnb',
            'external_thread_id' => 'airbnb-thread-9',
        ]);

        $this->postJson('/api/v1/conversations/'.$airbnb->getKey().'/whatsapp-template', ['name' => 'stay_follow_up', 'language' => 'en_US', 'parameters' => ['Ayse', 'Tuesday']])
            ->assertUnprocessable()->assertJsonValidationErrors(['name']);

        Http::assertNothingSent();
    }

    public function test_the_template_list_keeps_the_approved_templates_the_composer_can_fill_in(): void
    {
        $this->fakeTemplates();

        $response = $this->getJson('/api/v1/whatsapp/templates')->assertOk();

        $this->assertSame([
            [
                'name' => 'check_in_details',
                'language' => 'tr',
                'category' => 'UTILITY',
                'header' => null,
                'body' => 'Merhaba {{guest}}, giris saati {{time}}.',
                'footer' => null,
                'parameters' => 2,
            ],
            [
                'name' => 'stay_follow_up',
                'language' => 'en_US',
                'category' => 'UTILITY',
                'header' => 'Your stay',
                'body' => 'Hi {{1}}, your room is ready from {{2}}. Reply here with any questions.',
                'footer' => 'Sea View Stays',
                'parameters' => 2,
            ],
        ], $response->json('data'));

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::GRAPH.self::BUSINESS_ACCOUNT_ID.'/message_templates?')
            && str_contains($request->url(), 'status=APPROVED')
            && $request->hasHeader('Authorization', 'Bearer '.self::ACCESS_TOKEN));

        // Kept briefly: a second look does not ask Meta again.
        $this->getJson('/api/v1/whatsapp/templates')->assertOk();
        Http::assertSentCount(1);
    }

    public function test_templates_need_a_connected_number(): void
    {
        $this->account->forceFill(['status' => ChannelAccount::STATUS_DISCONNECTED, 'credentials' => null])->save();

        $this->getJson('/api/v1/whatsapp/templates')->assertStatus(409)->assertExactJson(['message' => 'WhatsApp is not connected.']);
        Http::assertNothingSent();
    }

    public function test_a_scheduled_message_due_after_the_window_closed_is_not_sent(): void
    {
        $conversation = $this->whatsAppConversation($this->account);
        $scheduled = ScheduledMessage::query()->create([
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $conversation->getKey(),
            'created_by_id' => $this->admin->getKey(),
            'body' => 'Your cleaner arrives at 10.',
            'send_at' => now()->addDay(),
        ]);

        $this->travel(25)->hours();
        $this->artisan('messages:send-scheduled')->assertSuccessful();

        $this->actingForOrganization($this->organization);
        $scheduled->refresh();
        $this->assertSame(ScheduledMessage::STATUS_FAILED, $scheduled->status);
        $this->assertSame('Not sent: the 24-hour WhatsApp window had closed. Send an approved template instead.', $scheduled->failure_reason);
        Http::assertNothingSent();
        $this->assertSame(0, Message::query()->where('direction', Message::OUTBOUND)->count());
    }

    public function test_a_scheduled_message_due_inside_the_window_goes_through_whatsapp(): void
    {
        Http::fake([self::GRAPH.self::PHONE_NUMBER_ID.'/messages' => Http::response($this->accepted('wamid.OUT.LATER'))]);
        $conversation = $this->whatsAppConversation($this->account);
        $scheduled = ScheduledMessage::query()->create([
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $conversation->getKey(),
            'created_by_id' => $this->admin->getKey(),
            'body' => 'Your cleaner arrives at 10.',
            'send_at' => now()->addHours(2),
        ]);

        $this->travel(3)->hours();
        $this->artisan('messages:send-scheduled')->assertSuccessful();

        $this->actingForOrganization($this->organization);
        $this->assertSame(ScheduledMessage::STATUS_SENT, $scheduled->fresh()->status);
        Http::assertSent(fn (Request $request): bool => ($request->data()['text']['body'] ?? null) === 'Your cleaner arrives at 10.');
    }

    private function fakeTemplates(): void
    {
        Http::fake([
            self::GRAPH.self::BUSINESS_ACCOUNT_ID.'/message_templates*' => Http::response([
                'data' => [
                    [
                        'name' => 'stay_follow_up',
                        'language' => 'en_US',
                        'status' => 'APPROVED',
                        'category' => 'UTILITY',
                        'id' => '1',
                        'components' => [
                            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Your stay'],
                            ['type' => 'BODY', 'text' => 'Hi {{1}}, your room is ready from {{2}}. Reply here with any questions.'],
                            ['type' => 'FOOTER', 'text' => 'Sea View Stays'],
                            ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Thanks']]],
                        ],
                    ],
                    [
                        'name' => 'check_in_details',
                        'language' => 'tr',
                        'status' => 'APPROVED',
                        'category' => 'UTILITY',
                        'id' => '2',
                        'components' => [
                            ['type' => 'BODY', 'text' => 'Merhaba {{guest}}, giris saati {{time}}.'],
                        ],
                    ],
                    // A picture in the header: not something the composer can send.
                    [
                        'name' => 'summer_offer',
                        'language' => 'en_US',
                        'status' => 'APPROVED',
                        'category' => 'MARKETING',
                        'id' => '3',
                        'components' => [
                            ['type' => 'HEADER', 'format' => 'IMAGE'],
                            ['type' => 'BODY', 'text' => 'Summer is here.'],
                        ],
                    ],
                    // Not approved yet.
                    [
                        'name' => 'draft_template',
                        'language' => 'en_US',
                        'status' => 'PENDING',
                        'category' => 'UTILITY',
                        'id' => '4',
                        'components' => [['type' => 'BODY', 'text' => 'Soon.']],
                    ],
                ],
                'paging' => ['cursors' => ['before' => 'b', 'after' => 'a']],
            ]),
            self::GRAPH.self::PHONE_NUMBER_ID.'/messages' => Http::response($this->accepted('wamid.OUT.TEMPLATE')),
        ]);
    }
}
