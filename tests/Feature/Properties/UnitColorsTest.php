<?php

declare(strict_types=1);

namespace Tests\Feature\Properties;

use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Colours for properties and rooms, so "the grey room" is found at a glance.
 */
class UnitColorsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private Property $property;

    private Listing $room;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization();
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        $this->room = Listing::factory()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey()]);
    }

    public function test_a_colour_is_saved_for_a_property_and_a_room_and_read_back_as_one_map(): void
    {
        $this->actingAsUser($this->admin, $this->organization)
            ->putJson('/api/v1/unit-colors', [
                'properties' => [$this->property->getKey() => '#6B7280'],
                'listings' => [$this->room->getKey() => '#14532d'],
            ])
            ->assertOk()
            ->assertJsonPath('data.properties.'.$this->property->getKey(), '#6b7280')
            ->assertJsonPath('data.listings.'.$this->room->getKey(), '#14532d');

        $this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/unit-colors')
            ->assertOk()
            ->assertJsonPath('data.listings.'.$this->room->getKey(), '#14532d');

        $this->assertSame('#14532d', $this->room->fresh()->color);
    }

    public function test_a_colour_is_cleared_with_null_and_a_bad_one_is_refused(): void
    {
        $this->room->forceFill(['color' => '#14532d'])->save();

        $this->actingAsUser($this->admin, $this->organization)
            ->putJson('/api/v1/unit-colors', ['listings' => [$this->room->getKey() => 'green']])
            ->assertUnprocessable();

        $this->actingAsUser($this->admin, $this->organization)
            ->putJson('/api/v1/unit-colors', ['listings' => [$this->room->getKey() => null]])
            ->assertOk()
            ->assertJsonPath('data.listings', []);

        $this->assertNull($this->room->fresh()->color);
    }

    public function test_another_organizations_room_cannot_be_coloured(): void
    {
        $other = $this->createOrganization();
        $theirs = Listing::factory()->create([
            'organization_id' => $other->getKey(),
            'property_id' => Property::factory()->active()->create(['organization_id' => $other->getKey()])->getKey(),
        ]);

        $this->actingAsUser($this->admin, $this->organization)
            ->putJson('/api/v1/unit-colors', ['listings' => [$theirs->getKey() => '#14532d']])
            ->assertUnprocessable();

        $this->assertNull($theirs->fresh()->color);
    }

    public function test_a_read_only_member_reads_the_colours_but_cannot_change_them(): void
    {
        $reader = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);

        $this->actingAsUser($reader, $this->organization)->getJson('/api/v1/unit-colors')->assertOk();
        $this->actingAsUser($reader, $this->organization)
            ->putJson('/api/v1/unit-colors', ['listings' => [$this->room->getKey() => '#14532d']])
            ->assertForbidden();
    }
}
