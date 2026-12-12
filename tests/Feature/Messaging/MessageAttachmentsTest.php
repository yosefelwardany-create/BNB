<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Guests\Models\Guest;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Photos and files in the inbox: a guest's, read through the channel and
 * shown as files rather than links, and staff's own, attached to a reply or
 * a note.
 *
 * Guests send passports and payment screenshots, so the thing protected
 * throughout is that a file is only ever read through the inbox's endpoint,
 * by somebody who may open the conversation: never by a link of its own, and
 * never with the channel's link or key in the browser. Nothing here reaches
 * a guest or Channex; the channel's server is a stand-in host.
 */
class MessageAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://channex.example.test/api/v1';

    private const THREAD = 'a0b1c2d3-0000-4000-8000-000000000001';

    private Organization $organization;

    private Property $property;

    private Listing $listing;

    private User $staff;

    private ChannelAccount $account;

    private ConversationService $conversations;

    protected function setUp(): void
    {
        parent::setUp();

        config(['pms.channels.channex.base_url' => self::BASE]);
        Storage::fake(AttachmentStorage::DISK);
        Http::preventStrayRequests();

        $this->organization = $this->createOrganization(['base_currency' => 'GBP']);
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'currency' => 'GBP']);
        $this->listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'currency' => 'GBP',
        ]);
        $this->staff = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->conversations = $this->app->make(ConversationService::class);

        $this->account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'channex',
            'name' => 'Channex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'test-key-not-real'],
            'sync_messages' => true,
        ]);

        ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $this->account->getKey(),
            'listing_id' => $this->listing->getKey(),
            'property_id' => $this->property->getKey(),
            'external_listing_id' => 'room-type-1',
            'is_active' => true,
            'metadata' => ['channex' => ['property_id' => 'channex-property-1']],
        ]);
    }

    // ------------------------------------------------------------------
    // A guest's files, from messages imported before rows existed
    // ------------------------------------------------------------------

    public function test_a_channex_messages_attachment_lines_are_shown_as_files_and_the_words_without_them(): void
    {
        $conversation = $this->channexConversation();
        $message = $this->guestWrites($conversation, "Here is my passport.\nAttachment: ".self::BASE."/attachments/passport.jpg\nAttachment: ".self::BASE.'/attachments/0f9e8d7c');

        $response = $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())->assertOk();

        $response->assertJsonPath('data.messages.0.body', 'Here is my passport.')
            ->assertJsonCount(2, 'data.messages.0.attachments')
            ->assertJsonPath('data.messages.0.attachments.0.id', $message->getKey().'-0')
            ->assertJsonPath('data.messages.0.attachments.0.kind', 'image')
            ->assertJsonPath('data.messages.0.attachments.0.name', 'passport.jpg')
            ->assertJsonPath('data.messages.0.attachments.0.href', 'conversations/'.$conversation->getKey().'/attachments/'.$message->getKey().'-0')
            ->assertJsonPath('data.messages.0.attachments.0.thumbnail_href', 'conversations/'.$conversation->getKey().'/attachments/'.$message->getKey().'-0?variant=thumb')
            // A link that says nothing about what it is: shown once opened.
            ->assertJsonPath('data.messages.0.attachments.1.kind', 'unknown')
            ->assertJsonPath('data.messages.0.attachments.1.name', 'Attachment');

        // The channel's link is never in what a browser is given.
        $this->assertStringNotContainsString('channex.example.test', (string) $response->getContent());
        $this->assertStringNotContainsString('Attachment: ', (string) $response->getContent());

        // And nothing stored changed.
        $this->assertStringContainsString('Attachment: '.self::BASE.'/attachments/passport.jpg', (string) $message->fresh()->body);
        $this->assertSame(0, MessageAttachment::query()->count());
    }

    public function test_the_conversation_list_says_photo_or_file_instead_of_the_link(): void
    {
        $conversation = $this->channexConversation();
        $this->guestWrites($conversation, 'Here is my passport.'."\nAttachment: ".self::BASE.'/attachments/passport.jpg');

        $this->asStaff()->getJson('/api/v1/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.last_message_preview', 'Here is my passport. · Photo');

        // A preview stored before this, its link cut short by the preview's length.
        $conversation->forceFill(['last_message_preview' => "Thanks!\nAttachment: ".self::BASE.'/attachments/menu.pdf'."\nAttachment: https://channex.example.test/api/v1/attachm..."])->save();

        $this->asStaff()->getJson('/api/v1/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.last_message_preview', 'Thanks! · File: menu.pdf, Attachment');
    }

    public function test_a_guest_who_types_attachment_in_a_sentence_keeps_their_words(): void
    {
        $conversation = $this->channexConversation();
        $this->guestWrites($conversation, "Attachment: https://example.com/x.jpg is what I meant\nthanks");

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.messages.0.body', "Attachment: https://example.com/x.jpg is what I meant\nthanks")
            ->assertJsonCount(0, 'data.messages.0.attachments');
    }

    public function test_opening_a_guests_file_reads_it_through_the_connection_once_and_keeps_a_private_copy(): void
    {
        $conversation = $this->channexConversation();
        $message = $this->guestWrites($conversation, "Payment done\nAttachment: ".self::BASE.'/attachments/receipt.jpg');
        $jpeg = $this->jpeg();

        Http::fake([self::BASE.'/attachments/receipt.jpg' => Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg'])]);

        $response = $this->asStaff()->get('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$message->getKey().'-0');

        $response->assertOk();
        $this->assertSame($jpeg, $response->streamedContent());
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('inline; filename=receipt.jpg', (string) $response->headers->get('Content-Disposition'));

        // Read with the connection's key, which the browser never saw.
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE.'/attachments/receipt.jpg'
            && $request->header('user-api-key') === ['test-key-not-real']);

        // Kept privately, under a random key, and listed as the kept file.
        $row = MessageAttachment::query()->sole();
        $this->assertSame(AttachmentStorage::DISK, $row->disk);
        $this->assertStringNotContainsString('receipt', (string) $row->path);
        Storage::disk(AttachmentStorage::DISK)->assertExists((string) $row->path);

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertJsonPath('data.messages.0.attachments.0.id', $row->getKey())
            ->assertJsonPath('data.messages.0.attachments.0.size', strlen($jpeg))
            ->assertJsonCount(1, 'data.messages.0.attachments');

        // Opened again, by its old address or its new one: Channex is not asked twice.
        $this->asStaff()->get('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$message->getKey().'-0')->assertOk();
        $this->asStaff()->get('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$row->getKey().'?download=1')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=receipt.jpg');
        Http::assertSentCount(1);
    }

    public function test_a_guests_file_lost_with_the_servers_disk_is_read_again_from_the_channel(): void
    {
        $conversation = $this->channexConversation();
        $message = $this->guestWrites($conversation, "Payment done\nAttachment: ".self::BASE.'/attachments/receipt.jpg');
        $jpeg = $this->jpeg();

        Http::fake([self::BASE.'/attachments/receipt.jpg' => Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg'])]);

        $this->asStaff()->get('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$message->getKey().'-0')->assertOk();
        $row = MessageAttachment::query()->sole();
        $lost = (string) $row->path;

        // A deploy replaces the server's own disk: the kept copy is gone.
        Storage::disk(AttachmentStorage::DISK)->delete($lost);

        $response = $this->asStaff()->get('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$row->getKey());

        $response->assertOk();
        $this->assertSame($jpeg, $response->streamedContent());
        Http::assertSentCount(2);

        // Kept again, and asked for once more only when lost again.
        $row->refresh();
        $this->assertNotNull($row->path);
        Storage::disk(AttachmentStorage::DISK)->assertExists((string) $row->path);
        $this->asStaff()->get('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$row->getKey())->assertOk();
        Http::assertSentCount(2);
    }

    public function test_a_notes_file_lost_with_the_servers_disk_says_why_instead_of_failing_quietly(): void
    {
        $conversation = $this->channexConversation();
        $file = $this->uploaded($conversation, 'key-safe.png', $this->png());
        $this->asStaff()->postJson('/api/v1/conversations/'.$conversation->getKey().'/notes', ['attachment_ids' => [$file->getKey()]])->assertCreated();

        Storage::disk(AttachmentStorage::DISK)->delete((string) $file->fresh()->path);

        $this->asStaff()->get('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$file->getKey())
            ->assertStatus(410)
            ->assertJsonPath('message', 'This file was kept on the server\'s own disk, and a deploy has since replaced it. Set up the private file bucket (ATTACHMENTS_DISK) so files outlast deploys.');

        Http::assertNothingSent();
    }

    public function test_a_waiting_file_lost_with_the_servers_disk_is_refused_before_anything_is_sent(): void
    {
        $conversation = $this->channexConversation();
        $file = $this->uploaded($conversation, 'menu.pdf', $this->pdf());

        Storage::disk(AttachmentStorage::DISK)->delete((string) $file->path);

        $this->asStaff()->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', [
            'body' => 'Here is the menu.',
            'attachment_ids' => [$file->getKey()],
        ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.attachment_ids.0', 'menu.pdf was lost when the server was replaced by a deploy, so nothing was sent. Attach it again.');

        Http::assertNothingSent();
        $this->assertNull($file->fresh()->message_id);
    }

    public function test_a_file_whose_link_said_nothing_is_shown_for_what_it_is_once_read(): void
    {
        $conversation = $this->channexConversation();
        $message = $this->guestWrites($conversation, 'Attachment: '.self::BASE.'/attachments/0f9e8d7c');

        Http::fake([self::BASE.'/attachments/0f9e8d7c' => Http::response("%PDF-1.4\n%fake but enough to be read as a PDF\n", 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="house-rules.pdf"',
        ])]);

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$message->getKey().'-0/details')
            ->assertOk()
            ->assertJsonPath('data.kind', 'file')
            ->assertJsonPath('data.name', 'house-rules.pdf')
            ->assertJsonPath('data.mime_type', 'application/pdf');
    }

    public function test_a_link_not_on_the_connections_own_server_is_never_opened(): void
    {
        $conversation = $this->channexConversation();
        $message = $this->guestWrites($conversation, "Look\nAttachment: http://169.254.169.254/latest/meta-data.jpg");
        Http::fake();

        $this->asStaff()->get('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$message->getKey().'-0')
            ->assertNotFound()
            ->assertJsonPath('message', 'This file is on the channel and cannot be opened from here. Open it on the channel itself.');

        Http::assertNothingSent();
    }

    public function test_channex_data_is_never_served_as_a_file(): void
    {
        // A guest's words ending in a line that names an API list, not a file.
        $conversation = $this->channexConversation();
        $message = $this->guestWrites($conversation, "hi\nAttachment: ".self::BASE.'/booking_revisions');

        Http::fake([self::BASE.'/booking_revisions' => Http::response(['data' => [['id' => 'rev-1']], 'meta' => []], 200)]);

        $this->asStaff()->get('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$message->getKey().'-0')
            ->assertNotFound()
            ->assertJsonPath('message', 'Channex answered this link with data, not a file, so it is not shown.');
    }

    public function test_a_redirect_away_from_channex_is_followed_without_the_key(): void
    {
        $conversation = $this->channexConversation();
        $message = $this->guestWrites($conversation, 'Attachment: '.self::BASE.'/attachments/photo.png');

        Http::fake([
            self::BASE.'/attachments/photo.png' => Http::response('', 302, ['Location' => 'https://files.example.test/signed/photo.png?sig=abc']),
            'https://files.example.test/*' => Http::response($this->png(), 200, ['Content-Type' => 'image/png']),
        ]);

        $this->asStaff()->get('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$message->getKey().'-0')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://files.example.test/')
            && $request->header('user-api-key') === []);
    }

    // ------------------------------------------------------------------
    // Who may open a file
    // ------------------------------------------------------------------

    public function test_another_organisation_cannot_find_the_file(): void
    {
        $conversation = $this->channexConversation();
        $file = $this->uploaded($conversation);

        $other = $this->createOrganization();
        $stranger = $this->createUser($other, [RoleRegistry::ORGANIZATION_ADMIN]);

        $this->actingAsUser($stranger, $other)
            ->get('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$file->getKey())
            ->assertNotFound();
    }

    public function test_a_member_restricted_to_other_properties_cannot_open_the_file(): void
    {
        $conversation = $this->channexConversation();
        $file = $this->uploaded($conversation);

        $other = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'currency' => 'GBP']);
        $member = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $membership = $member->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($other->getKey());

        $this->actingAsUser($member, $this->organization)
            ->get('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$file->getKey())
            ->assertForbidden();
    }

    public function test_somebody_who_cannot_read_the_inbox_cannot_open_the_file(): void
    {
        $conversation = $this->channexConversation();
        $file = $this->uploaded($conversation);

        $cleaner = $this->createUser($this->organization, [RoleRegistry::CLEANER]);

        $this->actingAsUser($cleaner, $this->organization)
            ->get('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$file->getKey())
            ->assertForbidden();
    }

    public function test_a_file_on_another_conversation_is_not_found_through_this_one(): void
    {
        $conversation = $this->channexConversation();
        $file = $this->uploaded($conversation);
        $elsewhere = $this->conversations->open(['property_id' => $this->property->getKey(), 'participant_type' => 'guest', 'subject' => 'Other']);

        $this->asStaff()->get('/api/v1/conversations/'.$elsewhere->getKey().'/attachments/'.$file->getKey())->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Staff's uploads
    // ------------------------------------------------------------------

    public function test_a_photo_is_kept_privately_and_waits_for_the_send(): void
    {
        $conversation = $this->channexConversation();

        $response = $this->asStaff()->post('/api/v1/conversations/'.$conversation->getKey().'/attachments', [
            'file' => UploadedFile::fake()->createWithContent('Arrival map.jpg', $this->jpeg()),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('data.kind', 'image')
            ->assertJsonPath('data.name', 'Arrival map.jpg')
            ->assertJsonPath('data.mime_type', 'image/jpeg')
            ->assertJsonPath('data.message_id', null)
            ->assertJsonPath('data.source', 'upload');

        $row = MessageAttachment::query()->sole();
        $this->assertTrue($row->isPending());
        $this->assertSame($this->staff->getKey(), $row->uploaded_by_id);
        $this->assertStringStartsWith('organizations/'.$this->organization->getKey().'/conversations/'.$conversation->getKey().'/', (string) $row->path);
        Storage::disk(AttachmentStorage::DISK)->assertExists((string) $row->path);
        $this->assertStringNotContainsString('http', (string) $response->getContent());
    }

    public function test_an_upload_over_ten_megabytes_is_refused_with_the_limit(): void
    {
        $conversation = $this->channexConversation();

        $this->asStaff()->post('/api/v1/conversations/'.$conversation->getKey().'/attachments', [
            'file' => UploadedFile::fake()->create('scan.pdf', 11 * 1024, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'Files can be up to 10 MB each.');

        $this->assertSame(0, MessageAttachment::query()->count());
    }

    public function test_a_file_that_is_not_what_its_name_says_or_not_allowed_is_refused(): void
    {
        $conversation = $this->channexConversation();

        foreach ([
            UploadedFile::fake()->createWithContent('invoice.pdf', '<html><script>alert(1)</script></html>'),
            UploadedFile::fake()->createWithContent('setup.exe', "MZ\x90\x00\x03\x00\x00\x00"),
            UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
        ] as $file) {
            $this->asStaff()->post('/api/v1/conversations/'.$conversation->getKey().'/attachments', ['file' => $file], ['Accept' => 'application/json'])
                ->assertUnprocessable()
                ->assertJsonPath('errors.file.0', $file->getClientOriginalName().' is not a file that can be attached. Attach photos (JPEG, PNG, GIF, WebP, HEIC), PDFs or office documents.');
        }

        $this->assertSame(0, MessageAttachment::query()->count());
    }

    public function test_no_more_than_five_files_wait_for_one_message(): void
    {
        $conversation = $this->channexConversation();

        for ($i = 1; $i <= 5; $i++) {
            $this->upload($conversation, 'page-'.$i.'.pdf')->assertCreated();
        }

        $this->upload($conversation, 'page-6.pdf')
            ->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'A message can carry up to 5 files. Send or remove one first.');
    }

    public function test_attaching_needs_the_right_to_send(): void
    {
        $conversation = $this->channexConversation();
        $reader = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);

        $this->actingAsUser($reader, $this->organization)
            ->post('/api/v1/conversations/'.$conversation->getKey().'/attachments', [
                'file' => UploadedFile::fake()->createWithContent('a.pdf', $this->pdf()),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    public function test_a_waiting_file_can_be_removed_and_a_sent_one_cannot(): void
    {
        $conversation = $this->channexConversation();
        $waiting = $this->uploaded($conversation);

        $this->asStaff()->deleteJson('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$waiting->getKey())->assertNoContent();

        $this->assertNull(MessageAttachment::query()->find($waiting->getKey()));
        Storage::disk(AttachmentStorage::DISK)->assertMissing((string) $waiting->path);

        $sent = $this->uploaded($conversation);
        $note = $this->asStaff()->postJson('/api/v1/conversations/'.$conversation->getKey().'/notes', ['attachment_ids' => [$sent->getKey()]])->assertCreated();

        $this->asStaff()->deleteJson('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$sent->getKey())->assertUnprocessable();
        $this->assertSame($note->json('data.id'), $sent->fresh()->message_id);
    }

    public function test_a_note_can_carry_files_without_words(): void
    {
        $conversation = $this->channexConversation();
        $file = $this->uploaded($conversation, 'key-safe.png', $this->png());

        $this->asStaff()->postJson('/api/v1/conversations/'.$conversation->getKey().'/notes', ['attachment_ids' => [$file->getKey()]])
            ->assertCreated()
            ->assertJsonPath('data.is_internal_note', true)
            ->assertJsonPath('data.body', '')
            ->assertJsonPath('data.attachments.0.id', $file->getKey())
            ->assertJsonPath('data.attachments.0.kind', 'image');

        Http::assertNothingSent();
    }

    public function test_a_file_already_sent_or_from_another_conversation_cannot_be_sent_again(): void
    {
        $conversation = $this->channexConversation();
        $other = $this->conversations->open(['property_id' => $this->property->getKey(), 'participant_type' => 'guest', 'subject' => 'Other']);
        $file = $this->uploaded($other);

        $this->asStaff()->postJson('/api/v1/conversations/'.$conversation->getKey().'/notes', ['attachment_ids' => [$file->getKey()]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('attachment_ids');
    }

    // ------------------------------------------------------------------
    // Channels that carry no files
    // ------------------------------------------------------------------

    public function test_a_hostex_conversation_says_it_cannot_carry_files_and_sends_nothing(): void
    {
        $hostex = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'hostex',
            'name' => 'Hostex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'not-a-real-token'],
        ]);
        $conversation = $this->conversations->open([
            'property_id' => $this->property->getKey(),
            'participant_type' => 'guest',
            'channel' => 'hostex',
            'channel_account_id' => $hostex->getKey(),
            'external_thread_id' => 'hostex-thread-1',
        ]);
        $file = $this->uploaded($conversation);
        Http::fake();

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.attachments_support.reply.allowed', false)
            ->assertJsonPath('data.attachments_support.reply.reason', 'Hostex does not carry files in a reply, so a photo or document cannot reach this guest from here. Attach it to an internal note for your team, or send it on Hostex itself.')
            ->assertJsonPath('data.attachments_support.note.allowed', true);

        $this->asStaff()->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', [
            'body' => 'Here is the map.',
            'attachment_ids' => [$file->getKey()],
        ])->assertUnprocessable()
            ->assertJsonPath('errors.attachment_ids.0', 'Hostex does not carry files in a reply, so a photo or document cannot reach this guest from here. Attach it to an internal note for your team, or send it on Hostex itself.');

        $this->assertSame(0, Message::query()->count());
        $this->assertTrue($file->fresh()->isPending());
        Http::assertNothingSent();
    }

    public function test_an_email_reply_carries_its_files(): void
    {
        $conversation = $this->conversations->open([
            'property_id' => $this->property->getKey(),
            'participant_type' => 'guest',
            'subject' => 'Your stay',
        ]);
        $conversation->guest()->associate(Guest::query()->create([
            'organization_id' => $this->organization->getKey(),
            'first_name' => 'Marta',
            'last_name' => 'Example',
            'email' => 'marta@example.com',
        ]))->save();
        $file = $this->uploaded($conversation, 'house-rules.pdf', $this->pdf());

        $this->asStaff()->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', [
            'body' => 'The house rules, as promised.',
            'attachment_ids' => [$file->getKey()],
        ])->assertCreated()
            ->assertJsonPath('data.transport', 'email')
            ->assertJsonPath('data.attachments.0.name', 'house-rules.pdf');

        $sent = collect(app('mailer')->getSymfonyTransport()->messages())->last()?->getOriginalMessage();
        $this->assertNotNull($sent);
        $names = array_map(fn ($part): ?string => $part->getFilename(), $sent->getAttachments());
        $this->assertSame(['house-rules.pdf'], $names);
    }

    // ------------------------------------------------------------------
    // Storage
    // ------------------------------------------------------------------

    public function test_the_composer_is_told_when_files_do_not_outlast_a_deploy(): void
    {
        $conversation = $this->channexConversation();

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.attachments_support.reply.allowed', true)
            ->assertJsonPath('data.attachments_support.reply.types', ['image/jpeg', 'image/png', 'application/pdf'])
            ->assertJsonPath('data.attachments_support.max_files', 5)
            ->assertJsonPath('data.attachments_support.notice', 'Files sent to the guest stay available through Channex after a deploy. Files on notes and files not yet sent are kept on the server\'s own disk, which is replaced at every deploy: set ATTACHMENTS_DISK and a private bucket to keep those too.');
    }

    public function test_a_conversation_without_a_channel_copy_is_told_its_files_do_not_outlast_a_deploy(): void
    {
        $conversation = $this->conversations->open(['property_id' => $this->property->getKey(), 'participant_type' => 'guest', 'subject' => 'Direct']);

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.attachments_support.notice', 'Files are kept on the server\'s own disk, which is replaced at every deploy: a file attached here is lost at the next one. Set ATTACHMENTS_DISK and a private bucket to keep them.');
    }

    public function test_the_website_images_public_bucket_is_never_used_for_guests_files(): void
    {
        config([
            'filesystems.disks.media' => ['driver' => 's3', 'bucket' => 'website-images', 'url' => 'https://pub.example.test'],
            'filesystems.disks.attachments' => ['driver' => 's3', 'bucket' => 'website-images'],
        ]);
        $conversation = $this->channexConversation();

        $this->asStaff()->post('/api/v1/conversations/'.$conversation->getKey().'/attachments', [
            'file' => UploadedFile::fake()->createWithContent('passport.jpg', $this->jpeg()),
        ], ['Accept' => 'application/json'])
            ->assertStatus(503)
            ->assertJsonPath('message', 'Files cannot be kept: ATTACHMENTS_BUCKET names the website images\' public bucket, where anyone with a link could read a guest\'s passport. Use a separate private bucket.');

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertJsonPath('data.attachments_support.reply.allowed', false);
    }

    public function test_the_attachments_disk_has_no_public_link(): void
    {
        $this->assertArrayNotHasKey('url', (array) config('filesystems.disks.attachments'));
        $this->assertSame('private', config('filesystems.disks.attachments.visibility'));
    }

    public function test_a_large_photo_is_served_small_for_its_thumbnail(): void
    {
        $conversation = $this->channexConversation();
        $big = $this->noisyPng(420);
        $this->assertGreaterThan(200 * 1024, strlen($big));
        $file = $this->uploaded($conversation, 'garden.png', $big);

        $thumb = $this->asStaff()->get('/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$file->getKey().'?variant=thumb');

        $thumb->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertLessThan(strlen($big), strlen((string) $thumb->streamedContent()));
        $this->assertNotNull($file->fresh()->thumbnail_path);
    }

    public function test_unsent_uploads_are_removed_after_a_day_and_sent_ones_stay(): void
    {
        $conversation = $this->channexConversation();
        $old = $this->uploaded($conversation);
        $old->forceFill(['created_at' => now()->subDays(2)])->save();
        $fresh = $this->uploaded($conversation);
        $sent = $this->uploaded($conversation);
        $this->asStaff()->postJson('/api/v1/conversations/'.$conversation->getKey().'/notes', ['attachment_ids' => [$sent->getKey()]])->assertCreated();
        $sent->forceFill(['created_at' => now()->subDays(2)])->save();

        $this->artisan('messages:prune-attachment-uploads')->assertSuccessful();

        $this->assertNull(MessageAttachment::query()->find($old->getKey()));
        Storage::disk(AttachmentStorage::DISK)->assertMissing((string) $old->path);
        $this->assertNotNull(MessageAttachment::query()->find($fresh->getKey()));
        $this->assertNotNull(MessageAttachment::query()->find($sent->getKey()));
    }

    public function test_the_backfill_records_older_lines_without_fetching_or_changing_words(): void
    {
        $conversation = $this->channexConversation();
        $message = $this->guestWrites($conversation, "Hi\nAttachment: ".self::BASE.'/attachments/a.jpg');
        Http::fake();

        $this->artisan('messages:backfill-attachments', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, MessageAttachment::query()->count());

        $this->artisan('messages:backfill-attachments')->assertSuccessful();
        $this->artisan('messages:backfill-attachments')->assertSuccessful();

        $row = MessageAttachment::query()->sole();
        $this->assertSame(self::BASE.'/attachments/a.jpg', $row->external_reference);
        $this->assertSame('image', $row->kind);
        $this->assertSame("Hi\nAttachment: ".self::BASE.'/attachments/a.jpg', $message->fresh()->body);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------

    private function asStaff(): static
    {
        return $this->actingAsUser($this->staff, $this->organization);
    }

    private function channexConversation(): Conversation
    {
        return $this->conversations->open([
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'participant_type' => 'guest',
            'subject' => 'Marta Example',
            'channel' => 'channex',
            'channel_account_id' => $this->account->getKey(),
            'external_thread_id' => self::THREAD,
        ]);
    }

    private function guestWrites(Conversation $conversation, string $body): Message
    {
        return $this->conversations->recordInbound($conversation, [
            'body' => $body,
            'channel' => 'channex',
            'external_message_id' => 'm-'.md5($body),
        ], dispatchEvent: false, allowAutomaticReply: false);
    }

    private function upload(Conversation $conversation, string $name = 'menu.pdf', ?string $contents = null): TestResponse
    {
        return $this->asStaff()->post('/api/v1/conversations/'.$conversation->getKey().'/attachments', [
            'file' => UploadedFile::fake()->createWithContent($name, $contents ?? $this->pdf()),
        ], ['Accept' => 'application/json']);
    }

    private function uploaded(Conversation $conversation, string $name = 'menu.pdf', ?string $contents = null): MessageAttachment
    {
        $id = $this->upload($conversation, $name, $contents)->assertCreated()->json('data.id');

        return MessageAttachment::query()->findOrFail($id);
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

    /** A photo that does not compress: random pixels. */
    private function noisyPng(int $edge): string
    {
        mt_srand(7);
        $image = imagecreatetruecolor($edge, $edge);

        for ($y = 0; $y < $edge; $y++) {
            for ($x = 0; $x < $edge; $x++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }

        ob_start();
        imagepng($image, null, 0);

        return (string) ob_get_clean();
    }
}
