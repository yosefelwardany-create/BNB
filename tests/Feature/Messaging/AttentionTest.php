<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The dashboard's "Stopped by bots / needs immediate staff intervention":
 * what the bot handed over, and money claims and complaints nobody has
 * answered, longest waiting first, counted by the summary the inbox badge
 * already polls.
 */
class AttentionTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization();
        $this->actingAsUser($this->createUser($this->organization), $this->organization);
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'name' => 'Harbour House']);
        DB::table('platform_settings')->updateOrInsert(
            ['key' => 'channels.act_on_messages_from'],
            ['value' => json_encode(['value' => now()->subDays(2)->toIso8601String()]), 'updated_at' => now(), 'created_at' => now()],
        );
    }

    public function test_it_lists_what_the_bot_handed_over_and_unanswered_claims_longest_waiting_first(): void
    {
        $held = $this->thread('Held', ['needs_human_at' => now()->subHours(5), 'needs_human_reason' => 'Not sure about the deposit.']);
        Message::query()->create([
            'organization_id' => $this->organization->getKey(), 'conversation_id' => $held->getKey(),
            'direction' => Message::INBOUND, 'author_type' => 'guest', 'body' => 'x', 'channel' => 'channex', 'transport' => 'channel',
            'sent_at' => now()->subHours(5), 'metadata' => ['automatic_reply' => ['status' => 'held', 'detail' => 'Not sure about the deposit.']],
        ]);
        $complaint = $this->thread('Complaint', ['topics' => ['complaint'], 'topic_reasons' => ['complaint' => 'Mentions dirty'], 'last_inbound_at' => now()->subHours(9)]);
        $handed = $this->thread('Handed', ['needs_human_at' => now()->subHour(), 'needs_human_reason' => 'Asked for a person.']);

        // Not listed: a claim already answered, one from before go-live, a
        // claim filed away, and an ordinary unanswered question.
        $this->thread('Answered', ['topics' => ['money_claim'], 'last_inbound_at' => now()->subHours(3), 'last_outbound_at' => now()->subHours(2)]);
        $this->thread('History', ['topics' => ['money_claim'], 'last_inbound_at' => now()->subDays(5)]);
        $this->thread('Closed', ['topics' => ['money_claim'], 'last_inbound_at' => now()->subHours(3), 'status' => 'closed']);
        $this->thread('Question', ['last_inbound_at' => now()->subHours(3)]);

        $response = $this->getJson('/api/v1/conversations/attention')->assertOk();

        $this->assertSame([$complaint->getKey(), $held->getKey(), $handed->getKey()], array_column($response->json('data'), 'id'));
        $this->assertSame(['complaint', 'held', 'handed_over'], array_column($response->json('data'), 'kind'));
        $this->assertSame('Mentions dirty', $response->json('data.0.reason'));
        $this->assertSame('Harbour House', $response->json('data.0.property'));
        $this->assertSame(540, $response->json('data.0.minutes_waiting'));

        $this->getJson('/api/v1/conversations/summary')->assertOk()->assertJsonPath('data.attention', 3);
    }

    public function test_nothing_waiting_is_an_empty_list_and_a_zero(): void
    {
        $this->thread('Question', ['last_inbound_at' => now()->subHours(3)]);

        $this->getJson('/api/v1/conversations/attention')->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/v1/conversations/summary')->assertJsonPath('data.attention', 0);
    }

    public function test_a_login_limited_to_other_properties_does_not_see_them(): void
    {
        $this->thread('Handed', ['needs_human_at' => now()->subHour()]);
        $other = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        $limited = $this->createUser($this->organization);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($other->getKey());
        $this->actingAsUser($limited, $this->organization);

        $this->getJson('/api/v1/conversations/attention')->assertOk()->assertJsonPath('data', []);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function thread(string $subject, array $attributes): Conversation
    {
        $conversation = Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'participant_type' => 'guest',
            'channel' => 'channex',
            'status' => $attributes['status'] ?? 'open',
            'subject' => $subject,
        ]);
        unset($attributes['status']);
        $conversation->forceFill(array_map(
            fn (mixed $value): mixed => $value instanceof \DateTimeInterface ? CarbonImmutable::instance($value) : $value,
            $attributes,
        ))->save();

        return $conversation;
    }
}
