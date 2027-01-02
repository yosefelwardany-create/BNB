<?php

declare(strict_types=1);

namespace Tests\Feature\Home\Concerns;

use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\Permission;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Operations\Concerns\BuildsTurnovers;

/**
 * A small workspace in Lisbon, a manager signed in to Home, and short ways to
 * say something and confirm what comes back.
 *
 * Every name, message and figure here is invented, and nothing leaves the
 * test: outside requests are faked.
 */
trait BuildsHome
{
    use BuildsTurnovers;

    protected Organization $organization;

    protected User $nora;

    protected Property $loft;

    protected Property $studio;

    protected Property $villa;

    protected function buildHome(string $now = '2026-12-12 09:00:00'): void
    {
        $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
        Http::fake();
        config()->set('pms.providers.ai', 'echo');

        $this->organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'Europe/Lisbon']);
        $this->nora = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN], ['first_name' => 'Nora', 'last_name' => 'Vale']);

        $this->loft = $this->agentAt('Alfama Loft', 'Ada');
        $this->studio = $this->agentAt('Baixa Studio', 'Bruno');
        $this->villa = $this->agentAt('Cascais Villa', 'Clara');

        $this->goLive(now()->subDays(30)->toIso8601String());
        $this->signIn($this->nora);
    }

    protected function goLive(string $at): void
    {
        DB::table('platform_settings')->updateOrInsert(
            ['key' => 'channels.act_on_messages_from'],
            ['value' => json_encode(['value' => $at]), 'updated_at' => now(), 'created_at' => now()],
        );
    }

    protected function signIn(User $user, ?Organization $organization = null): static
    {
        return $this->actingAsUser($user, $organization ?? $this->organization);
    }

    protected function agentAt(string $name, string $bot, ?Organization $organization = null): Property
    {
        $organization ??= $this->organization;
        $property = $this->propertyIn($organization, $organization->timezone, ['name' => $name]);
        $this->actingAs($this->nora ?? $this->createUser($organization));
        app(AgentBriefStore::class)->save($property, ['enabled' => true, 'bot_name' => $bot]);

        return $property->fresh();
    }

    /**
     * A guest's conversation, and the messages in it, oldest first.
     *
     * @param  list<array{0: 'guest'|'staff'|'agent'|'note', 1: string}>  $said
     * @param  array<string, mixed>  $with
     */
    protected function thread(Property $property, string $guest, array $said = [['guest', 'Hello']], array $with = []): Conversation
    {
        $conversation = Conversation::query()->create([
            'organization_id' => $property->organization_id,
            'property_id' => $property->getKey(),
            'participant_type' => 'guest',
            'channel' => 'channex',
            'status' => $with['status'] ?? 'open',
            'subject' => $guest,
        ]);
        unset($with['status']);

        foreach ($said as $i => [$from, $body]) {
            Message::query()->create([
                'organization_id' => $property->organization_id,
                'conversation_id' => $conversation->getKey(),
                'direction' => $from === 'guest' ? Message::INBOUND : Message::OUTBOUND,
                'author_type' => ['guest' => 'guest', 'agent' => 'ai'][$from] ?? 'staff',
                'author_name' => $from === 'guest' ? $guest : null,
                'is_internal_note' => $from === 'note',
                'body' => $body,
                'channel' => 'channex',
                'transport' => 'channel',
                'sent_at' => now()->subMinutes(60 - $i),
            ]);
        }

        $conversation->forceFill($with)->save();

        return $conversation->fresh();
    }

    /** A guest the agent handed to a person. */
    protected function waiting(Property $property, string $guest, string $reason = 'Asked for a person.', string $said = 'Can somebody call me?'): Conversation
    {
        return $this->thread($property, $guest, [['guest', $said]], [
            'needs_human_at' => now()->subMinutes(40),
            'needs_human_reason' => $reason,
            'last_inbound_at' => now()->subMinutes(40),
        ]);
    }

    /**
     * @param  list<Property>  $to  None for Habitat, one for its agent, more for a group.
     * @param  array{type: string, id: string}|null  $record
     */
    protected function say(string $text, array $to = [], ?array $record = null, ?string $key = null): TestResponse
    {
        return $this->postJson('/api/v1/home/messages', [
            'body' => $text,
            'mode' => match (count($to)) {
                0 => 'habitat',
                1 => 'agent',
                default => 'group',
            },
            'property_ids' => array_map(static fn (Property $one): string => $one->getKey(), $to),
            'record' => $record,
            'client_key' => $key ?? (string) Str::uuid(),
        ]);
    }

    /**
     * The answers to what was said, without the message itself.
     *
     * @return list<array<string, mixed>>
     */
    protected function answers(TestResponse $response): array
    {
        return array_slice($response->assertCreated()->json('data'), 1);
    }

    /** @param  array<string, mixed>  $with */
    protected function confirm(string $action, array $with = []): TestResponse
    {
        return $this->postJson("/api/v1/home/actions/{$action}/confirm", $with);
    }

    protected function action(string $id): HomeAction
    {
        return HomeAction::query()->with('targets')->findOrFail($id);
    }

    /** @return array<string, mixed>|null */
    protected function block(array $entry, string $type): ?array
    {
        return collect($entry['blocks'])->firstWhere('type', $type);
    }

    protected function limitedTo(Property ...$properties): User
    {
        $limited = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER], ['first_name' => 'Lena', 'last_name' => 'Ford']);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->sync(array_map(static fn (Property $one): string => $one->getKey(), $properties));
        $this->app->make(AccessControl::class)->forget($membership);

        return $limited;
    }

    protected function deny(User $user, string $permission): void
    {
        $membership = $user->membershipFor($this->organization);
        $membership->permissionOverrides()->attach(
            Permission::query()->where('name', $permission)->firstOrFail()->getKey(),
            ['effect' => 'deny'],
        );
        $membership->touch();
        $this->app->make(AccessControl::class)->forget($membership);
    }
}
