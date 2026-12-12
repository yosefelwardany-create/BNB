<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\Models\AgentGroup;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Named groups of agents, kept per account.
 *
 * A group is a shortcut for choosing and grants nothing. Somebody limited to
 * some properties sees only those members, never a group with none of theirs,
 * cannot add a property they cannot see, keeps a colleague's members when
 * they edit, and cannot delete a group holding agents they cannot see.
 */
class AgentGroupsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization();
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN], ['first_name' => 'Ana', 'last_name' => 'Example']);
    }

    public function test_a_group_is_made_renamed_changed_and_deleted(): void
    {
        [$a, $b, $c] = [$this->property('A'), $this->property('B'), $this->property('C')];

        $id = $this->as($this->admin)->postJson('/api/v1/agents/groups', ['name' => '  Lisbon   flats ', 'property_ids' => [$a->id, $b->id]])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Lisbon flats')
            ->assertJsonPath('data.property_ids', [$a->id, $b->id])
            ->assertJsonPath('data.created_by', 'Ana Example')
            ->json('data.id');

        $this->getJson('/api/v1/agents/groups')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);

        $this->patchJson("/api/v1/agents/groups/{$id}", ['name' => 'Old town', 'property_ids' => [$c->id]])
            ->assertOk()
            ->assertJsonPath('data.name', 'Old town')
            ->assertJsonPath('data.property_ids', [$c->id]);

        // One name per account, whatever its case.
        $this->postJson('/api/v1/agents/groups', ['name' => 'OLD TOWN', 'property_ids' => [$a->id]])
            ->assertStatus(422)->assertJsonValidationErrors('name');

        $this->deleteJson("/api/v1/agents/groups/{$id}")->assertOk();
        $this->assertSame(0, AgentGroup::query()->count());
    }

    public function test_members_must_be_this_accounts_properties(): void
    {
        $mine = $this->property('Mine');
        ['organization' => $elsewhere] = $this->createTenantWithAdmin();
        $foreign = Property::factory()->active()->create(['organization_id' => $elsewhere->id]);
        $this->actingForOrganization($this->organization);

        $this->as($this->admin)->postJson('/api/v1/agents/groups', ['name' => 'Mixed', 'property_ids' => [$mine->id, $foreign->id]])
            ->assertStatus(422)->assertJsonValidationErrors('property_ids');
        $this->postJson('/api/v1/agents/groups', ['name' => 'Empty', 'property_ids' => []])->assertStatus(422);
        $this->postJson('/api/v1/agents/groups', ['name' => '   ', 'property_ids' => [$mine->id]])->assertStatus(422);

        // Another account's group is not found from here.
        $this->actingForOrganization($elsewhere);
        $theirs = AgentGroup::query()->create(['organization_id' => $elsewhere->id, 'name' => 'Theirs', 'property_ids' => [$foreign->id]]);
        $this->actingForOrganization($this->organization);
        $this->as($this->admin)->patchJson("/api/v1/agents/groups/{$theirs->id}", ['name' => 'Mine now'])->assertNotFound();
        $this->deleteJson("/api/v1/agents/groups/{$theirs->id}")->assertNotFound();
        $this->getJson('/api/v1/agents/groups')->assertJsonCount(0, 'data');
    }

    public function test_a_limited_member_sees_and_changes_only_their_own_members(): void
    {
        [$mine, $alsoMine, $theirs] = [$this->property('Mine'), $this->property('Also mine'), $this->property('Theirs')];
        $limited = $this->limitedTo($mine, $alsoMine);

        $shared = $this->group('Everything', [$mine->id, $theirs->id]);
        $this->group('Not mine', [$theirs->id]);

        $this->as($limited)->getJson('/api/v1/agents/groups')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.property_ids', [$mine->id]);

        // Cannot add a property they cannot see.
        $this->postJson('/api/v1/agents/groups', ['name' => 'Sneaky', 'property_ids' => [$mine->id, $theirs->id]])
            ->assertStatus(422);

        // Editing keeps the members they cannot see.
        $this->patchJson("/api/v1/agents/groups/{$shared->id}", ['property_ids' => [$alsoMine->id]])
            ->assertOk()
            ->assertJsonPath('data.property_ids', [$alsoMine->id]);
        $this->assertEqualsCanonicalizing([$theirs->id, $alsoMine->id], $shared->fresh()->members());

        // And it is not theirs to delete.
        $this->deleteJson("/api/v1/agents/groups/{$shared->id}")->assertForbidden();
        $this->assertNotNull($shared->fresh());

        // A group of only their own is.
        $own = $this->postJson('/api/v1/agents/groups', ['name' => 'Mine only', 'property_ids' => [$mine->id]])->assertCreated()->json('data.id');
        $this->deleteJson("/api/v1/agents/groups/{$own}")->assertOk();
    }

    public function test_somebody_who_may_only_look_can_read_groups_but_not_change_them(): void
    {
        $property = $this->property('Any');
        $group = $this->group('Everything', [$property->id]);
        $viewer = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);

        $this->as($viewer)->getJson('/api/v1/agents/groups')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/agents/groups', ['name' => 'Mine', 'property_ids' => [$property->id]])->assertForbidden();
        $this->patchJson("/api/v1/agents/groups/{$group->id}", ['name' => 'Renamed'])->assertForbidden();
        $this->deleteJson("/api/v1/agents/groups/{$group->id}")->assertForbidden();
        $this->assertSame('Everything', $group->fresh()->name);
    }

    private function as(User $user): static
    {
        return $this->actingAsUser($user, $this->organization);
    }

    private function property(string $name): Property
    {
        $this->actingForOrganization($this->organization);

        return Property::factory()->active()->create(['organization_id' => $this->organization->id, 'name' => $name]);
    }

    /** @param  list<string>  $members */
    private function group(string $name, array $members): AgentGroup
    {
        $this->actingForOrganization($this->organization);

        return AgentGroup::query()->create(['organization_id' => $this->organization->id, 'name' => $name, 'property_ids' => $members]);
    }

    private function limitedTo(Property ...$properties): User
    {
        $limited = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach(array_map(static fn (Property $property): string => $property->id, $properties));
        $this->app->make(AccessControl::class)->forget($membership);

        return $limited;
    }
}
