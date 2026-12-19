<?php

declare(strict_types=1);

namespace Tests\Feature\WhatsApp;

use App\Domain\Agents\Support\HeldDraft;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Guests\Models\Guest;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\WhatsApp\Services\WhatsAppWindow;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\WhatsAppDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The screenshot demo: a connected number with made-up keys and four
 * conversations, written without a word to Meta.
 */
class WhatsAppDemoSeederTest extends TestCase
{
    use BuildsWhatsApp, RefreshDatabase;

    private Guest $guest;

    private Reservation $reservation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpWhatsApp();

        $this->guest = Guest::query()->create([
            'organization_id' => $this->organization->getKey(),
            'first_name' => 'Lucia',
            'last_name' => 'Fernandez',
            'phone' => '+34 600 111 222',
        ]);
        $from = CarbonImmutable::today()->addDays(4);
        $this->reservation = Reservation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'guest_id' => $this->guest->getKey(),
            'confirmation_code' => 'DEMO-WA-1',
            'source' => 'direct',
            'status' => 'confirmed',
            'check_in_date' => $from->toDateString(),
            'check_out_date' => $from->addDays(3)->toDateString(),
            'nights' => 3,
            'adults' => 2,
            'currency' => 'USD',
        ]);
    }

    public function test_the_demo_is_a_connected_number_with_four_conversations_and_no_call_to_meta(): void
    {
        app(WhatsAppDemoSeeder::class)->run($this->organization->slug);
        $this->actingForOrganization($this->organization);

        Http::assertNothingSent();

        $account = ChannelAccount::query()->forChannel('whatsapp')->sole();
        $this->assertSame(ChannelAccount::STATUS_CONNECTED, $account->status);
        $this->assertSame(WhatsAppDemoSeeder::ACCESS_TOKEN, $account->credential('access_token'));
        $this->assertStringStartsWith('demo-', (string) $account->credential('app_secret'));
        $this->assertSame($this->property->getKey(), $account->settings['default_property_id']);

        $conversations = Conversation::query()->where('channel', 'whatsapp')->get()->keyBy('external_thread_id');
        $this->assertCount(4, $conversations);
        $window = app(WhatsAppWindow::class);

        // Inside the window, with the agent's held reply still waiting and a note.
        $held = $conversations['447700900123'];
        $this->assertTrue($window->isOpen($held));
        $note = Message::query()->where('conversation_id', $held->getKey())->whereRaw("(metadata->'held_draft') is not null")->sole();
        $draft = HeldDraft::of($note);
        $this->assertNotNull($draft);
        $this->assertSame(HeldDraft::PENDING, $draft->state());
        $latest = Message::query()->where('conversation_id', $held->getKey())->where('direction', Message::INBOUND)->latest('sent_at')->first();
        $this->assertSame($latest->getKey(), $draft->forMessageId());
        $this->assertSame(2, Message::query()->where('conversation_id', $held->getKey())->where('is_internal_note', true)->count());
        $this->assertNotNull($held->needs_human_at);
        $this->assertSame(1, $held->unread_count);

        // The window has closed.
        $this->assertFalse($window->isOpen($conversations['447700900456']));

        // A photo kept here, and no media id to ask Meta for.
        $photo = MessageAttachment::query()->where('conversation_id', $conversations['447700900321']->getKey())->sole();
        $this->assertTrue($photo->isStored());
        $this->assertNull($photo->external_reference);
        Storage::disk(AttachmentStorage::DISK)->assertExists((string) $photo->path);

        // Linked to the booking, answered by the agent.
        $booked = $conversations['447700900654'];
        $this->assertSame($this->reservation->getKey(), $booked->reservation_id);
        $this->assertSame($this->guest->getKey(), $booked->guest_id);
        $this->assertSame($this->listing->getKey(), $booked->listing_id);
        $this->assertTrue($window->isOpen($booked));
        $this->assertTrue(Message::query()->where('conversation_id', $booked->getKey())->where('is_ai_generated', true)->exists());

        // What the screens read: the inbox, the window, the connection and the
        // templates, all without a request to Meta.
        $this->actingAsUser($this->admin, $this->organization);
        $list = collect($this->getJson('/api/v1/conversations?channel=whatsapp')->assertOk()->json('data'))->keyBy('id');
        $this->assertCount(4, $list);
        $this->assertFalse($list[$conversations['447700900456']->getKey()]['whatsapp']['window_open']);
        $this->assertTrue($list[$held->getKey()]['whatsapp']['window_open']);
        $this->assertSame([], $this->getJson('/api/v1/conversations')->assertOk()->json('data'));

        $thread = collect($this->getJson('/api/v1/conversations/'.$held->getKey())->assertOk()->json('data.messages'));
        $this->assertSame(['pending'], $thread->pluck('held_draft.state')->filter()->values()->all());

        $connection = $this->getJson('/api/v1/whatsapp/connection')->assertOk();
        $this->assertTrue($connection->json('data.connected'));
        $this->assertSame(['access_token' => true, 'app_secret' => true, 'verify_token' => true], $connection->json('data.secrets'));
        $this->assertStringNotContainsString(WhatsAppDemoSeeder::ACCESS_TOKEN, $connection->getContent());

        $templates = $this->getJson('/api/v1/whatsapp/templates')->assertOk();
        $this->assertSame(['booking_follow_up', 'check_in_details', 'item_left_behind'], array_column($templates->json('data'), 'name'));

        $this->getJson('/api/v1/conversations/'.$conversations['447700900321']->getKey().'/attachments/'.$photo->getKey())->assertOk();

        Http::assertNothingSent();
    }

    public function test_the_seed_command_adds_it_to_the_oldest_organization(): void
    {
        $newer = $this->createOrganization(['timezone' => 'UTC']);
        app(TenantContext::class)->clear();

        $this->artisan('db:seed', ['--class' => WhatsAppDemoSeeder::class, '--force' => true])->assertSuccessful();

        $this->actingForOrganization($this->organization);
        $this->assertSame(4, Conversation::query()->where('channel', 'whatsapp')->count());
        $this->actingForOrganization($newer);
        $this->assertSame(0, ChannelAccount::query()->forChannel('whatsapp')->count());
        Http::assertNothingSent();
    }

    public function test_running_it_again_starts_the_demo_over(): void
    {
        app(WhatsAppDemoSeeder::class)->run($this->organization->slug);
        $this->actingForOrganization($this->organization);
        $first = MessageAttachment::query()->sole();

        app(WhatsAppDemoSeeder::class)->run($this->organization->slug);
        $this->actingForOrganization($this->organization);

        $this->assertSame(1, ChannelAccount::query()->forChannel('whatsapp')->count());
        $this->assertSame(4, Conversation::query()->where('channel', 'whatsapp')->count());
        $this->assertNotSame($first->getKey(), MessageAttachment::query()->sole()->getKey());
        Storage::disk(AttachmentStorage::DISK)->assertMissing((string) $first->path);
        Http::assertNothingSent();
    }

    public function test_an_organization_with_a_number_of_its_own_is_left_alone(): void
    {
        $own = $this->connectWhatsApp();

        app(WhatsAppDemoSeeder::class)->run($this->organization->slug);
        $this->actingForOrganization($this->organization);

        $this->assertSame([$own->getKey()], ChannelAccount::query()->forChannel('whatsapp')->pluck('id')->all());
        $this->assertSame(self::ACCESS_TOKEN, $own->refresh()->credential('access_token'));
        $this->assertSame(0, Conversation::query()->where('channel', 'whatsapp')->count());
        Http::assertNothingSent();
    }
}
