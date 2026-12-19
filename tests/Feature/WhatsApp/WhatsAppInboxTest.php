<?php

declare(strict_types=1);

namespace Tests\Feature\WhatsApp;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppInboxTest extends TestCase
{
    use BuildsWhatsApp, RefreshDatabase;

    private ChannelAccount $account;

    private Conversation $whatsapp;

    private Conversation $airbnb;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpWhatsApp();
        $this->account = $this->connectWhatsApp();

        // Both unread and handed to a person, so both would count everywhere.
        $this->whatsapp = $this->whatsAppConversation($this->account);
        $this->airbnb = Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'participant_type' => 'guest',
            'status' => Conversation::STATUS_OPEN,
            'channel' => 'airbnb',
            'external_thread_id' => 'airbnb-thread-1',
            'subject' => 'Jordan Lee',
        ]);

        foreach ([$this->whatsapp, $this->airbnb] as $conversation) {
            $conversation->forceFill([
                'unread_count' => 1,
                'last_inbound_at' => now()->subMinutes(30),
                'last_message_at' => now()->subMinutes(30),
                'last_message_direction' => 'inbound',
                'needs_human_at' => now()->subMinutes(20),
                'needs_human_reason' => 'The guest asked for a person.',
            ])->save();
        }

        $this->actingAsUser($this->admin, $this->organization);
    }

    public function test_the_inbox_leaves_whatsapp_out_and_the_whatsapp_inbox_shows_only_it(): void
    {
        $inbox = $this->getJson('/api/v1/conversations')->assertOk();
        $this->assertSame([$this->airbnb->getKey()], array_column($inbox->json('data'), 'id'));

        $whatsapp = $this->getJson('/api/v1/conversations?channel=whatsapp')->assertOk();
        $this->assertSame([$this->whatsapp->getKey()], array_column($whatsapp->json('data'), 'id'));

        // Other filters still apply on top.
        $this->assertSame(
            [$this->whatsapp->getKey()],
            array_column($this->getJson('/api/v1/conversations?channel=whatsapp&filter=unread')->assertOk()->json('data'), 'id'),
        );
        $this->assertSame([], $this->getJson('/api/v1/conversations?channel=whatsapp&filter=archived')->assertOk()->json('data'));
        Http::assertNothingSent();
    }

    public function test_the_inbox_badges_and_attention_leave_whatsapp_out(): void
    {
        $summary = $this->getJson('/api/v1/conversations/summary')->assertOk();
        $this->assertSame(1, $summary->json('data.all'));
        $this->assertSame(1, $summary->json('data.unread'));
        $this->assertSame(1, $summary->json('data.needs_help'));

        $whatsapp = $this->getJson('/api/v1/conversations/summary?channel=whatsapp')->assertOk();
        $this->assertSame(1, $whatsapp->json('data.all'));
        $this->assertSame(1, $whatsapp->json('data.unread'));

        $this->assertSame([$this->airbnb->getKey()], array_column($this->getJson('/api/v1/conversations/attention')->assertOk()->json('data'), 'id'));
        $this->assertSame([$this->whatsapp->getKey()], array_column($this->getJson('/api/v1/conversations/attention?channel=whatsapp')->assertOk()->json('data'), 'id'));
    }

    public function test_a_whatsapp_conversation_carries_its_number_and_window(): void
    {
        $wrote = CarbonImmutable::now()->subHours(2)->startOfSecond();
        $this->whatsapp->forceFill(['metadata' => array_replace_recursive($this->whatsapp->metadata, ['whatsapp' => ['last_customer_message_at' => $wrote->toIso8601String()]])])->save();

        $shown = $this->getJson('/api/v1/conversations/'.$this->whatsapp->getKey())->assertOk();

        $this->assertSame('whatsapp', $shown->json('data.channel'));
        $this->assertSame([
            'phone' => '+905551234567',
            'profile_name' => 'Ayse Yilmaz',
            'window_open' => true,
            'window_closes_at' => $wrote->addHours(24)->toIso8601String(),
        ], $shown->json('data.whatsapp'));

        // The same block on the list.
        $row = collect($this->getJson('/api/v1/conversations?channel=whatsapp')->json('data'))->firstWhere('id', $this->whatsapp->getKey());
        $this->assertTrue($row['whatsapp']['window_open']);

        // Any other conversation has none.
        $this->assertNull($this->getJson('/api/v1/conversations/'.$this->airbnb->getKey())->assertOk()->json('data.whatsapp'));
    }

    public function test_the_window_reads_closed_a_day_after_the_customer_last_wrote(): void
    {
        $this->travel(25)->hours();

        $shown = $this->getJson('/api/v1/conversations/'.$this->whatsapp->getKey())->assertOk();

        $this->assertFalse($shown->json('data.whatsapp.window_open'));
        $this->assertNotNull($shown->json('data.whatsapp.window_closes_at'));
    }

    public function test_a_conversation_the_customer_never_wrote_on_has_no_window(): void
    {
        $metadata = $this->whatsapp->metadata;
        unset($metadata['whatsapp']['last_customer_message_at']);
        $this->whatsapp->forceFill(['metadata' => $metadata])->save();

        $shown = $this->getJson('/api/v1/conversations/'.$this->whatsapp->getKey())->assertOk();

        $this->assertFalse($shown->json('data.whatsapp.window_open'));
        $this->assertNull($shown->json('data.whatsapp.window_closes_at'));
    }

    public function test_the_unread_whatsapp_conversations_are_counted_for_the_navigation(): void
    {
        $this->assertSame(1, $this->getJson('/api/v1/whatsapp/connection')->assertOk()->json('data.unread'));

        // Opening it reads it.
        $this->getJson('/api/v1/conversations/'.$this->whatsapp->getKey())->assertOk();

        $this->assertSame(0, $this->getJson('/api/v1/whatsapp/connection')->assertOk()->json('data.unread'));
    }
}
