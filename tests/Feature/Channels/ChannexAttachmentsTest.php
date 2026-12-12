<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Channels\Services\ChannelPuller;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Photos and files on Channex's message threads, both ways.
 *
 * Channex documents a message's `attachments` as links under its API, read
 * with the connection's key, and a reply's file as an upload
 * (`POST /attachments` with the file in base64, its name and type) whose id
 * is then sent into the thread as a message of its own: Channex ignores the
 * file when a message has words too. Every request here goes to a stand-in
 * host; nothing reaches Channex or a guest.
 */
class ChannexAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://channex.example.test/api/v1';

    private const PROPERTY = '716305c4-561a-4561-a187-7f5b8aeb5920';

    private const ROOM_TYPE = '994d1375-dbbd-4072-8724-b2ab32ce781b';

    private const BOOKING = '4d8240fd-d709-454b-a866-08bca2a5a909';

    private const THREAD = '20d1b08c-190e-4068-a77d-4a909a21835d';

    private Organization $organization;

    private ChannelAccount $account;

    private Listing $listing;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        config(['pms.channels.channex.base_url' => self::BASE]);
        Storage::fake(AttachmentStorage::DISK);

        $this->organization = $this->createOrganization(['base_currency' => 'GBP']);
        $property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'currency' => 'GBP']);
        $this->listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'GBP',
        ]);
        $this->staff = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);

        $this->account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'channex',
            'name' => 'Channex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'test-key-not-real'],
            'import_reservations' => true,
            'sync_messages' => true,
        ]);

        ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $this->account->getKey(),
            'listing_id' => $this->listing->getKey(),
            'property_id' => $this->listing->property_id,
            'external_listing_id' => self::ROOM_TYPE,
            'is_active' => true,
            'metadata' => ['channex' => ['property_id' => self::PROPERTY]],
        ]);

        Http::preventStrayRequests();
    }

    // ------------------------------------------------------------------
    // A guest's files, as the pull brings them
    // ------------------------------------------------------------------

    public function test_a_guests_photo_is_recorded_as_a_file_and_shown_as_one(): void
    {
        $this->fakeChannex(messages: [
            $this->message('m-1', 'Here is my passport.', 'guest', now()->subHours(2), [
                ['url' => '/attachments/1c2d3e4f/passport.jpg', 'file_name' => 'passport.jpg', 'file_type' => 'image/jpeg'],
            ]),
            // A photo alone, with no words: still a message.
            $this->message('m-2', '', 'guest', now()->subHour(), ['/attachments/5a6b7c8d']),
        ]);

        $this->app->make(ChannelPuller::class)->pull($this->account);

        $conversation = Conversation::query()->where('external_thread_id', self::THREAD)->firstOrFail();
        $messages = $conversation->messages()->orderBy('sent_at')->get();
        $this->assertCount(2, $messages);

        // The words keep their lines, as before: search, the classifier and
        // the agent read them.
        $this->assertSame("Here is my passport.\nAttachment: ".self::BASE.'/attachments/1c2d3e4f/passport.jpg', $messages[0]->body);
        $this->assertSame('Attachment: '.self::BASE.'/attachments/5a6b7c8d', $messages[1]->body);

        $files = MessageAttachment::query()->orderBy('created_at')->orderBy('position')->get();
        $this->assertCount(2, $files);
        $this->assertSame(MessageAttachment::SOURCE_CHANNEL, $files[0]->source);
        $this->assertSame('passport.jpg', $files[0]->name);
        $this->assertSame('image/jpeg', $files[0]->mime_type);
        $this->assertSame('image', $files[0]->kind);
        $this->assertSame(self::BASE.'/attachments/1c2d3e4f/passport.jpg', $files[0]->external_reference);
        $this->assertNull($files[0]->path, 'Read only when somebody opens it.');
        $this->assertSame('unknown', $files[1]->kind);

        $response = $this->actingAsUser($this->staff, $this->organization)
            ->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.messages.0.body', 'Here is my passport.')
            ->assertJsonPath('data.messages.0.attachments.0.id', $files[0]->getKey())
            ->assertJsonPath('data.messages.0.attachments.0.kind', 'image')
            ->assertJsonPath('data.messages.0.attachments.0.name', 'passport.jpg')
            ->assertJsonPath('data.messages.1.body', '')
            ->assertJsonCount(1, 'data.messages.1.attachments')
            ->assertJsonPath('data.attachments_support.reply.allowed', true)
            ->assertJsonPath('data.attachments_support.reply.types', ['image/jpeg', 'image/png', 'application/pdf']);

        $this->assertStringNotContainsString('channex.example.test', (string) $response->getContent());
        $this->assertStringNotContainsString('test-key-not-real', (string) $response->getContent());

        $this->actingAsUser($this->staff, $this->organization)
            ->getJson('/api/v1/conversations')
            ->assertOk()
            // The last message is a file whose link says nothing of what it is.
            ->assertJsonPath('data.0.last_message_preview', 'Attachment');

        // Pulled again: nothing twice, files included.
        $this->app->make(ChannelPuller::class)->pull($this->account->fresh());
        $this->assertSame(2, Message::query()->count());
        $this->assertSame(2, MessageAttachment::query()->count());
    }

    // ------------------------------------------------------------------
    // Staff's files, sent into the thread
    // ------------------------------------------------------------------

    public function test_a_reply_with_a_photo_uploads_it_then_sends_the_words_and_the_photo(): void
    {
        $conversation = $this->pulledConversation();
        $photo = $this->jpeg();
        $file = $this->attach($conversation, 'door-code.jpg', $photo);
        $this->fakeSending();

        $this->actingAsUser($this->staff, $this->organization)
            ->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', [
                'body' => 'The door code is on this photo.',
                'attachment_ids' => [$file],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'delivered')
            ->assertJsonPath('data.attachments.0.name', 'door-code.jpg')
            ->assertJsonPath('data.attachments.0.source', 'upload');

        $posts = $this->posts();
        $this->assertCount(3, $posts);

        // The file first, so a refusal stops the reply before the guest reads
        // anything of it.
        $this->assertSame(self::BASE.'/attachments', $posts[0]->url());
        $this->assertSame(['attachment' => [
            'file' => base64_encode($photo),
            'file_name' => 'door-code.jpg',
            'file_type' => 'image/jpeg',
        ]], $posts[0]->data());
        $this->assertSame('test-key-not-real', $posts[0]->header('user-api-key')[0] ?? null);

        // Then the words, then the file as a message of its own.
        $this->assertSame(self::BASE.'/message_threads/'.self::THREAD.'/messages', $posts[1]->url());
        $this->assertSame(['message' => ['message' => 'The door code is on this photo.']], $posts[1]->data());
        $this->assertSame(self::BASE.'/message_threads/'.self::THREAD.'/messages', $posts[2]->url());
        $this->assertSame(['message' => ['attachment_id' => 'att-1']], $posts[2]->data());

        $row = MessageAttachment::query()->findOrFail($file);
        $this->assertSame('att-1', $row->external_id);
        $this->assertSame('sent-2', $row->external_message_id);
        $this->assertNull($row->failure_reason);

        $message = Message::query()->where('direction', Message::OUTBOUND)->latest('created_at')->firstOrFail();
        $this->assertSame('sent-1', $message->external_message_id);
        $this->assertSame('The door code is on this photo.', $message->body);
    }

    public function test_the_photo_coming_back_on_the_next_pull_is_known_as_the_one_sent(): void
    {
        $conversation = $this->pulledConversation();
        $file = $this->attach($conversation, 'door-code.jpg', $this->jpeg());
        $this->fakeSending();

        $this->actingAsUser($this->staff, $this->organization)
            ->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', [
                'body' => 'The door code is on this photo.',
                'attachment_ids' => [$file],
            ])->assertCreated();

        $before = Message::query()->count();

        // Channex's thread now holds the guest's message, the words and the
        // photo, each its own message.
        $this->fakeChannex(messages: [
            $this->message('m-1', 'Can we check in early?', 'guest', now()->subHours(2)),
            $this->message('sent-1', 'The door code is on this photo.', 'property', now()->subMinute()),
            $this->message('sent-2', '', 'property', now()->subMinute(), ['/attachments/att-1']),
        ]);
        $this->app->make(ChannelPuller::class)->pull($this->account->fresh());

        $this->assertSame($before, Message::query()->count());
        $this->assertSame(1, MessageAttachment::query()->count());
    }

    public function test_a_sent_photo_keeps_channexs_copy_and_is_read_from_it_once_the_servers_disk_lost_it(): void
    {
        $conversation = $this->pulledConversation();
        $photo = $this->jpeg();
        $file = $this->attach($conversation, 'door-code.jpg', $photo);
        $this->fakeSending();

        $this->actingAsUser($this->staff, $this->organization)
            ->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', [
                'body' => 'The door code is on this photo.',
                'attachment_ids' => [$file],
            ])->assertCreated();

        $this->fakeChannex(messages: [
            $this->message('m-1', 'Can we check in early?', 'guest', now()->subHours(2)),
            $this->message('sent-1', 'The door code is on this photo.', 'property', now()->subMinute()),
            $this->message('sent-2', '', 'property', now()->subMinute(), ['/attachments/att-1']),
        ]);
        $this->app->make(ChannelPuller::class)->pull($this->account->fresh());

        // The pull that brings the photo back says where Channex keeps it.
        $row = MessageAttachment::query()->findOrFail($file);
        $this->assertSame(self::BASE.'/attachments/att-1', $row->external_reference);
        $this->assertSame(1, MessageAttachment::query()->count());

        // A deploy replaces the server's own disk; the photo is read from Channex.
        Storage::disk(AttachmentStorage::DISK)->delete((string) $row->path);
        $this->swapHttp();
        Http::preventStrayRequests();
        Http::fake([self::BASE.'/attachments/att-1' => Http::response($photo, 200, ['Content-Type' => 'image/jpeg'])]);

        $response = $this->actingAsUser($this->staff, $this->organization)
            ->get('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$file);

        $response->assertOk();
        $this->assertSame($photo, $response->streamedContent());
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE.'/attachments/att-1'
            && $request->header('user-api-key') === ['test-key-not-real']);
        Storage::disk(AttachmentStorage::DISK)->assertExists((string) $row->fresh()->path);
    }

    public function test_a_photo_alone_is_sent_without_an_empty_message_before_it(): void
    {
        $conversation = $this->pulledConversation();
        $file = $this->attach($conversation, 'parking.png', $this->png());
        $this->fakeSending();

        $this->actingAsUser($this->staff, $this->organization)
            ->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', ['attachment_ids' => [$file]])
            ->assertCreated()
            ->assertJsonPath('data.body', '')
            ->assertJsonPath('data.attachments.0.kind', 'image');

        $posts = $this->posts();
        $this->assertCount(2, $posts);
        $this->assertSame('image/png', $posts[0]->data()['attachment']['file_type'] ?? null);
        $this->assertSame(['message' => ['attachment_id' => 'att-1']], $posts[1]->data());

        $message = Message::query()->where('direction', Message::OUTBOUND)->latest('created_at')->firstOrFail();
        $this->assertSame('sent-1', $message->external_message_id);
    }

    public function test_an_office_document_is_refused_for_channex_before_anything_is_sent(): void
    {
        $conversation = $this->pulledConversation();
        $file = $this->attach($conversation, 'house-rules.docx', $this->docx());
        $this->fakeSending();

        $this->actingAsUser($this->staff, $this->organization)
            ->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', [
                'body' => 'The house rules.',
                'attachment_ids' => [$file],
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.attachment_ids.0', "This conversation's channel carries photos (JPEG or PNG) and PDFs only, so house-rules.docx cannot be sent to the guest. Remove it, or attach it to an internal note.");

        $this->assertSame([], $this->posts());
        $this->assertTrue(MessageAttachment::query()->findOrFail($file)->isPending());
    }

    public function test_without_the_messages_app_the_upload_is_refused_and_nothing_reaches_the_guest(): void
    {
        $conversation = $this->pulledConversation();
        $file = $this->attach($conversation, 'menu.pdf', $this->pdf());
        $this->fakeSending(upload: Http::response(['errors' => ['code' => 'forbidden', 'title' => 'Forbidden']], 403));

        $response = $this->actingAsUser($this->staff, $this->organization)
            ->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', [
                'body' => 'The menu.',
                'attachment_ids' => [$file],
            ]);

        $response->assertJsonPath('data.status', 'failed');
        $this->assertStringContainsString('menu.pdf could not be uploaded to Channex, so nothing was sent.', (string) $response->json('data.failure_reason'));
        $this->assertStringContainsString('Messages app', (string) $response->json('data.failure_reason'));

        // Only the upload was tried: no words reached the thread.
        $posts = $this->posts();
        $this->assertCount(1, $posts);
        $this->assertSame(self::BASE.'/attachments', $posts[0]->url());
    }

    public function test_a_file_that_fails_after_the_words_went_says_so_on_the_file(): void
    {
        $conversation = $this->pulledConversation();
        $file = $this->attach($conversation, 'menu.pdf', $this->pdf());
        $this->fakeSending(fileMessage: Http::response(['errors' => ['code' => 'validation_error', 'title' => 'Unprocessable']], 422));

        $response = $this->actingAsUser($this->staff, $this->organization)
            ->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', [
                'body' => 'The menu.',
                'attachment_ids' => [$file],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'delivered');

        $this->assertStringStartsWith('The message was sent, but menu.pdf did not reach the guest:', (string) $response->json('notice'));
        $this->assertStringStartsWith('Channex did not send this file:', (string) $response->json('data.attachments.0.failure_reason'));
    }

    // ------------------------------------------------------------------

    /** A conversation brought in by a pull, with the guest's first message. */
    private function pulledConversation(): Conversation
    {
        $this->fakeChannex();
        $this->app->make(ChannelPuller::class)->pull($this->account);

        return Conversation::query()->where('external_thread_id', self::THREAD)->firstOrFail();
    }

    /** A file attached in the composer, waiting for the send: its id. */
    private function attach(Conversation $conversation, string $name, string $contents): string
    {
        return (string) $this->actingAsUser($this->staff, $this->organization)
            ->post('/api/v1/conversations/'.$conversation->getKey().'/attachments', [
                'file' => UploadedFile::fake()->createWithContent($name, $contents),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');
    }

    /**
     * Channex taking a reply: the upload answers with an id, and each
     * message into the thread with the next id.
     */
    private function fakeSending(mixed $upload = null, mixed $fileMessage = null): void
    {
        $sent = 0;

        $this->swapHttp();
        Http::preventStrayRequests();
        Http::fake([
            self::BASE.'/attachments' => $upload ?? Http::response(['data' => ['type' => 'attachment', 'id' => 'att-1']]),
            self::BASE.'/message_threads/'.self::THREAD.'/messages' => function (Request $request) use (&$sent, $fileMessage) {
                if ($fileMessage !== null && isset($request->data()['message']['attachment_id'])) {
                    return $fileMessage;
                }

                $sent++;

                return Http::response(['data' => [
                    'type' => 'message',
                    'id' => 'sent-'.$sent,
                    'attributes' => ['message' => $request->data()['message']['message'] ?? null, 'sender' => 'property', 'attachments' => []],
                ]]);
            },
        ]);
    }

    /**
     * The POSTs Channex received, in order.
     *
     * @return list<Request>
     */
    private function posts(): array
    {
        return Http::recorded()
            ->map(fn (array $pair): Request => $pair[0])
            ->filter(fn (Request $request): bool => $request->method() === 'POST')
            ->values()
            ->all();
    }

    /** A fresh HTTP fake, so what a pull asked for is not counted. */
    private function swapHttp(): void
    {
        Http::swap(new Factory($this->app->make('events')));
    }

    /**
     * A pull's worth of Channex: the booking, the thread and its messages.
     *
     * @param  list<array<string, mixed>>|null  $messages
     */
    private function fakeChannex(?array $messages = null): void
    {
        $empty = Http::response($this->page([]));
        $messages ??= [$this->message('m-1', 'Can we check in early?', 'guest', now()->subHours(2))];

        $this->swapHttp();
        Http::preventStrayRequests();
        Http::fake([
            '*/message_threads/'.self::THREAD.'/messages*' => Http::response($this->page($messages)),
            '*/message_threads*' => Http::response($this->page([[
                'type' => 'message_thread',
                'id' => self::THREAD,
                'attributes' => [
                    'title' => 'Marta Example',
                    'is_closed' => false,
                    'provider' => 'BookingCom',
                    'message_count' => count($messages),
                    'last_message_received_at' => now()->subMinute()->format('Y-m-d\TH:i:s.u'),
                ],
                'relationships' => [
                    'booking' => ['data' => ['id' => self::BOOKING, 'type' => 'booking']],
                    'property' => ['data' => ['id' => self::PROPERTY, 'type' => 'property']],
                ],
            ]])),
            '*/api/v1/booking_revisions?*' => Http::response($this->page([[
                'type' => 'booking_revision',
                'id' => 'rev-1',
                'attributes' => [
                    'id' => 'rev-1',
                    'booking_id' => self::BOOKING,
                    'ota_reservation_code' => 'BDC-1',
                    'rooms' => [['room_type_id' => self::ROOM_TYPE]],
                ],
            ]])),
            '*/live_feed*' => Http::response(['data' => [], 'meta' => ['total' => 0]]),
            '*/booking_revisions/feed*' => Http::response($this->page([[
                'type' => 'booking_revision',
                'id' => 'rev-1',
                'attributes' => [
                    'id' => 'rev-1',
                    'booking_id' => self::BOOKING,
                    'property_id' => self::PROPERTY,
                    'ota_reservation_code' => 'BDC-1',
                    'status' => 'new',
                    'arrival_date' => now()->addDays(10)->toDateString(),
                    'departure_date' => now()->addDays(12)->toDateString(),
                    'amount' => '200.00',
                    'currency' => 'GBP',
                    'customer' => ['name' => 'Marta', 'surname' => 'Example'],
                    'rooms' => [['room_type_id' => self::ROOM_TYPE]],
                ],
            ]])),
            '*/ack' => Http::response(['meta' => ['message' => 'Success']]),
            '*/properties*' => $empty,
            '*/room_types*' => $empty,
            '*/rate_plans*' => $empty,
            '*/restrictions*' => Http::response(['data' => []]),
            '*/reviews*' => Http::response(['data' => [], 'meta' => ['total' => 0]]),
        ]);
    }

    /**
     * @param  list<mixed>  $attachments
     * @return array<string, mixed>
     */
    private function message(string $id, string $text, string $sender, \DateTimeInterface $at, array $attachments = []): array
    {
        return [
            'type' => 'message',
            'id' => $id,
            'attributes' => [
                'message' => $text,
                'attachments' => $attachments,
                'sender' => $sender,
                'inserted_at' => $at->format('Y-m-d\TH:i:s.u'),
                'updated_at' => $at->format('Y-m-d\TH:i:s.u'),
            ],
            'relationships' => ['message_thread' => ['data' => ['id' => self::THREAD, 'type' => 'message_thread']]],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function page(array $rows): array
    {
        return ['data' => $rows, 'meta' => ['total' => count($rows), 'limit' => 100, 'page' => 1]];
    }

    private function pdf(): string
    {
        return "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(8, 8);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(8, 8);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** A Word document: a zip holding the parts Word writes. */
    private function docx(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'docx');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>House rules</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $contents = (string) file_get_contents($path);
        @unlink($path);

        return $contents;
    }
}
