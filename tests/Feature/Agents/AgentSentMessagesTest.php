<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\Models\AgentAction;
use App\Domain\Guests\Models\Guest;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The agents' activity log: messages each agent sent, per day, and each one
 * with what it answered.
 *
 * What matters: only what an agent wrote is counted (not staff replies, not
 * notes, not guests); days are the account's own calendar days and quiet days
 * read as zero; every message says what it answered, in which thread and at
 * which property; and a member limited to some properties, or without the
 * inbox, sees nothing they could not see in the inbox.
 *
 * The guests are fictional and nothing here reaches anybody.
 */
class AgentSentMessagesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private Property $alfama;

    private Property $baixa;

    protected function setUp(): void
    {
        parent::setUp();

        // Midday on 15 December in New York, five hours behind UTC.
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'America/New_York'));

        $this->organization = $this->createOrganization(['timezone' => 'America/New_York']);
        $this->admin = $this->createUser($this->organization);
        $this->actingAsUser($this->admin, $this->organization);

        $this->alfama = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Alfama Terrace',
            'settings' => ['agent' => ['bot_name' => 'Juniper']],
        ]);
        $this->baixa = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Baixa Loft',
        ]);
    }

    public function test_it_counts_what_each_agent_sent_per_day_and_logs_each_with_what_it_answered(): void
    {
        $marta = $this->thread($this->alfama, 'Marta');
        $question = $this->message($marta, Message::INBOUND, 'Is there parking near the flat?', '2026-12-14 09:00');
        $this->message($marta, Message::OUTBOUND, 'Street parking is free after 6pm.', '2026-12-14 09:01', [
            'is_ai_generated' => true, 'author_type' => 'ai', 'metadata' => ['automatic_reply_to' => $question->getKey()],
        ]);
        // A person's own reply and a note: never the agent's.
        $this->message($marta, Message::OUTBOUND, 'Ana here, welcome!', '2026-12-14 10:00');
        $this->message($marta, Message::INTERNAL, 'Agent note', '2026-12-14 10:05', ['is_internal_note' => true, 'is_ai_generated' => true]);

        // A held draft a person sent: it answers the message the draft was for.
        $lucas = $this->thread($this->baixa, 'Lucas');
        $wifi = $this->message($lucas, Message::INBOUND, 'What is the wifi password?', '2026-12-13 20:00');
        $this->message($lucas, Message::INBOUND, 'Also, late check-out?', '2026-12-13 20:30');
        $note = $this->message($lucas, Message::INTERNAL, 'Automatic reply held for review', '2026-12-13 20:31', [
            'is_internal_note' => true,
            'metadata' => ['held_draft' => ['reply' => 'It is on the router.', 'reason' => 'Unsure.', 'for_message_id' => $wifi->getKey()]],
        ]);
        // 23:30 in New York on the 13th is already the 14th in UTC.
        $this->message($lucas, Message::OUTBOUND, 'It is on the router.', '2026-12-13 23:30', [
            'is_ai_generated' => true, 'approved_by_id' => $this->admin->getKey(),
            'metadata' => ['held_draft_id' => $note->getKey(), 'delivery' => ['simulated' => true]],
        ]);

        // Sent by an approved action: the action is what it answered.
        $this->message($lucas, Message::OUTBOUND, 'Your cleaner arrives at 11.', '2026-12-15 08:00', [
            'is_ai_generated' => true, 'ai_provider' => 'agent', 'external_message_id' => 'hx-77',
        ]);
        AgentAction::query()->create([
            'organization_id' => $this->organization->getKey(), 'property_id' => $this->baixa->getKey(),
            'conversation_id' => $lucas->getKey(), 'capability' => 'send_message', 'arguments' => ['body' => 'x'],
            'summary' => 'Tell the guest when the cleaner arrives', 'status' => 'executed', 'external_reference' => 'hx-77',
        ]);

        // Older than the period: left out.
        $this->message($marta, Message::OUTBOUND, 'Long ago.', '2026-11-01 09:00', ['is_ai_generated' => true]);

        $response = $this->getJson('/api/v1/agents/sent-messages')->assertOk()
            ->assertJsonPath('meta.from', '2026-12-02')
            ->assertJsonPath('meta.to', '2026-12-15')
            ->assertJsonPath('meta.timezone', 'America/New_York')
            ->assertJsonPath('meta.total', 3);

        $days = collect($response->json('meta.days'))->keyBy('date');
        $this->assertCount(14, $days);
        $this->assertSame(0, $days['2026-12-12']['total']);
        $this->assertSame([$this->baixa->getKey() => 1], $days['2026-12-13']['by_agent']);
        $this->assertSame([$this->alfama->getKey() => 1], $days['2026-12-14']['by_agent']);
        $this->assertSame(1, $days['2026-12-15']['total']);

        $agents = collect($response->json('meta.agents'))->keyBy('property_id');
        $this->assertSame(2, $agents[$this->baixa->getKey()]['total']);
        $this->assertSame('Juniper', $agents[$this->alfama->getKey()]['agent_name']);

        // Newest first: 23:30 in New York on the 13th was before 09:01 on the 14th.
        [$action, $automatic, $draft] = $response->json('data');

        $this->assertSame('Your cleaner arrives at 11.', $action['preview']);
        $this->assertSame('action', $action['how']);
        $this->assertSame(['kind' => 'event', 'text' => 'Tell the guest when the cleaner arrives'], array_intersect_key($action['answering'], ['kind' => 1, 'text' => 1]));

        $this->assertSame('approved', $draft['how']);
        $this->assertSame('simulated', $draft['delivery']);
        $this->assertSame('What is the wifi password?', $draft['answering']['text']);
        $this->assertSame('Baixa Loft', $draft['property']['name']);
        $this->assertSame($lucas->getKey(), $draft['conversation']['id']);
        $this->assertSame('/inbox?conversation='.$lucas->getKey(), $draft['conversation']['url']);
        $this->assertStringContainsString('Lucas', $draft['conversation']['title']);

        $this->assertSame('on_its_own', $automatic['how']);
        $this->assertSame('Juniper', $automatic['agent_name']);
        $this->assertSame('Is there parking near the flat?', $automatic['answering']['text']);
        $this->assertSame('message', $automatic['answering']['kind']);
    }

    public function test_it_narrows_to_one_agent_and_pages_the_log(): void
    {
        $thread = $this->thread($this->alfama, 'Marta');
        foreach (range(1, 3) as $hour) {
            $this->message($thread, Message::OUTBOUND, "Reply {$hour}", "2026-12-14 0{$hour}:00", ['is_ai_generated' => true]);
        }
        $this->message($this->thread($this->baixa, 'Lucas'), Message::OUTBOUND, 'Elsewhere', '2026-12-14 05:00', ['is_ai_generated' => true]);

        $this->getJson('/api/v1/agents/sent-messages?property_id='.$this->alfama->getKey().'&per_page=2&page=2')
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.preview', 'Reply 1')
            ->assertJsonCount(1, 'meta.agents');

        $this->getJson('/api/v1/agents/sent-messages?from=2026-12-14&to=2026-12-14')
            ->assertOk()
            ->assertJsonCount(1, 'meta.days')
            ->assertJsonPath('meta.days.0.total', 4);

        $this->getJson('/api/v1/agents/sent-messages?days=30')
            ->assertOk()
            ->assertJsonPath('meta.from', '2026-11-16')
            ->assertJsonCount(30, 'meta.days');

        $this->getJson('/api/v1/agents/sent-messages?from=2026-01-01&to=2026-12-14')->assertStatus(422);
        $this->getJson('/api/v1/agents/sent-messages?from=2026-12-14&to=2026-12-01')->assertStatus(422);
    }

    public function test_a_member_limited_to_some_properties_sees_only_their_agents(): void
    {
        $this->message($this->thread($this->alfama, 'Marta'), Message::OUTBOUND, 'Mine', '2026-12-14 09:00', ['is_ai_generated' => true]);
        $this->message($this->thread($this->baixa, 'Lucas'), Message::OUTBOUND, 'Not mine', '2026-12-14 09:00', ['is_ai_generated' => true]);

        $limited = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $membership = $this->membershipOf($limited, $this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($this->alfama->getKey());
        $this->actingAsUser($limited, $this->organization);

        $this->getJson('/api/v1/agents/sent-messages')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.preview', 'Mine')
            ->assertJsonCount(1, 'meta.agents');

        $this->getJson('/api/v1/agents/sent-messages?property_id='.$this->baixa->getKey())->assertNotFound();
    }

    public function test_it_needs_the_inbox_and_another_account_is_not_found(): void
    {
        $maintenance = $this->createUser($this->organization, [RoleRegistry::MAINTENANCE]);
        $this->actingAsUser($maintenance, $this->organization);
        $this->getJson('/api/v1/agents/sent-messages')->assertForbidden();

        $other = $this->createOrganization();
        $theirs = Property::factory()->active()->create(['organization_id' => $other->getKey()]);
        $this->actingAsUser($this->admin, $this->organization);
        $this->getJson('/api/v1/agents/sent-messages?property_id='.$theirs->getKey())->assertNotFound();
    }

    private function thread(Property $property, string $guestName): Conversation
    {
        $guest = Guest::query()->create([
            'organization_id' => $this->organization->getKey(),
            'first_name' => $guestName,
            'last_name' => 'Example',
        ]);

        return Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'guest_id' => $guest->getKey(),
            'participant_type' => 'guest',
            'status' => 'open',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function message(Conversation $thread, string $direction, string $body, string $at, array $attributes = []): Message
    {
        $when = CarbonImmutable::parse($at, 'America/New_York');
        $this->travelTo($when);

        $message = Message::query()->create([
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $thread->getKey(),
            'direction' => $direction,
            'transport' => $direction === Message::INTERNAL ? 'internal' : 'channel',
            'body' => $body,
            'author_type' => $direction === Message::INBOUND ? 'guest' : 'user',
            'status' => 'sent',
            'sent_at' => $when,
            ...$attributes,
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'America/New_York'));

        return $message;
    }
}
