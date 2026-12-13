<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Services\PropertyService;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * "Apply to listings" on the learning card: one save, several knowledge bases.
 *
 * A building's parking rule or quiet hours hold for every flat in it, so the
 * card can save the same entry to the listings a person picks (or all of
 * them). The conversation's own listing is saved as before; each other one is
 * checked on its own, gets the entry once, and never has its own entry under
 * that topic overwritten.
 */
class LearningToManyListingsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $manager;

    private Property $blue;

    private Property $green;

    private Property $grey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization();
        $this->manager = $this->createUser($this->organization, attributes: ['first_name' => 'Nora', 'last_name' => 'Vale']);
        $this->actingAsUser($this->manager, $this->organization);

        $this->blue = $this->makeProperty('Blue Room');
        $this->green = $this->makeProperty('Green Room');
        $this->grey = $this->makeProperty('Grey Room');
    }

    public function test_one_save_reaches_every_listing_picked(): void
    {
        $response = $this->save($this->blue, [
            'topic' => 'Parking',
            'content' => 'Visitor parking is level P2, spots 40 to 44.',
            'guest_safe' => true,
            'property_ids' => [$this->green->id, $this->grey->id],
        ])->assertCreated();

        $response->assertJsonPath('data.topic', 'Parking')
            ->assertJsonPath('meta.saved_count', 3)
            ->assertJsonPath('meta.listings.0.property_id', $this->blue->id)
            ->assertJsonPath('meta.listings.0.ok', true)
            ->assertJsonPath('meta.listings.1.property_name', 'Green Room')
            ->assertJsonPath('meta.listings.1.status', 'added')
            ->assertJsonPath('meta.listings.2.status', 'added');

        foreach ([$this->blue, $this->green, $this->grey] as $property) {
            $entry = PropertyKnowledgeEntry::query()->where('property_id', $property->id)->sole();
            $this->assertSame('Visitor parking is level P2, spots 40 to 44.', $entry->content);
            $this->assertTrue((bool) $entry->guest_safe);
        }
    }

    public function test_without_listings_it_saves_to_the_conversation_listing_as_before(): void
    {
        $this->save($this->blue, ['topic' => 'Spare key', 'content' => 'With the concierge'])
            ->assertCreated()
            ->assertJsonPath('meta.outcome', 'created')
            ->assertJsonPath('meta.saved_count', 1)
            ->assertJsonCount(1, 'meta.listings');

        $this->assertDatabaseCount('property_knowledge_entries', 1);
    }

    public function test_saving_again_never_writes_a_second_copy(): void
    {
        $payload = ['topic' => 'Quiet hours', 'content' => 'Quiet hours are 10pm to 8am.', 'property_ids' => [$this->green->id]];

        $this->save($this->blue, $payload)->assertCreated();
        $this->save($this->blue, $payload)
            ->assertOk()
            ->assertJsonPath('meta.listings.1.status', 'already_knows')
            ->assertJsonPath('meta.saved_count', 2);

        $this->assertDatabaseCount('property_knowledge_entries', 2);
        // The conversation's listing is in the list once, even when sent twice.
        $this->save($this->blue, [...$payload, 'property_ids' => [$this->blue->id, $this->green->id, $this->green->id]])
            ->assertOk()
            ->assertJsonCount(2, 'meta.listings');
    }

    public function test_a_listing_with_its_own_entry_under_that_topic_is_left_alone(): void
    {
        PropertyKnowledgeEntry::query()->create([
            'organization_id' => $this->organization->id,
            'property_id' => $this->green->id,
            'topic' => 'Parking',
            'topic_key' => 'parking',
            'content' => 'Street parking only.',
            'guest_safe' => true,
            'source' => PropertyKnowledgeEntry::SOURCE_MANUAL,
        ]);

        $this->save($this->blue, ['topic' => 'Parking', 'content' => 'Level P2.', 'property_ids' => [$this->green->id]])
            ->assertCreated()
            ->assertJsonPath('meta.listings.1.ok', false)
            ->assertJsonPath('meta.listings.1.status', 'refused')
            ->assertJsonPath('meta.saved_count', 1);

        $this->assertSame('Street parking only.', PropertyKnowledgeEntry::query()->where('property_id', $this->green->id)->value('content'));
    }

    public function test_each_listing_is_checked_against_the_person_and_the_account(): void
    {
        $elsewhere = $this->createOrganization();
        $this->actingAsUser($this->createUser($elsewhere), $elsewhere);
        $foreign = $this->makeProperty('Someone else’s flat');
        $this->actingAsUser($this->manager, $this->organization);

        // A member limited to Blue and Green cannot write to Grey.
        $limited = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach([$this->blue->id, $this->green->id]);
        $this->app->make(AccessControl::class)->forget($membership);

        $this->actingAsUser($limited, $this->organization);

        $response = $this->save($this->blue, [
            'topic' => 'Bins',
            'content' => 'Bins go out on Tuesday night.',
            'property_ids' => [$this->green->id, $this->grey->id, $foreign->id],
        ])->assertCreated();

        $response->assertJsonPath('meta.saved_count', 2)
            ->assertJsonPath('meta.listings.2.ok', false)
            ->assertJsonPath('meta.listings.3.ok', false)
            // Another account's listing is not even named.
            ->assertJsonPath('meta.listings.3.property_name', null);

        $this->assertDatabaseMissing('property_knowledge_entries', ['property_id' => $this->grey->id]);
        $this->assertSame(0, PropertyKnowledgeEntry::withoutGlobalScopes()->where('property_id', $foreign->id)->count());
    }

    public function test_all_listings_means_every_listing_the_person_may_change(): void
    {
        $this->grey->forceFill(['status' => 'archived'])->save();

        $this->save($this->blue, ['topic' => 'Recycling', 'content' => 'Blue bins are for recycling.', 'all_listings' => true])
            ->assertCreated()
            ->assertJsonPath('meta.saved_count', 2)
            ->assertJsonCount(2, 'meta.listings');

        $this->assertDatabaseHas('property_knowledge_entries', ['property_id' => $this->green->id, 'topic' => 'Recycling']);
        $this->assertDatabaseMissing('property_knowledge_entries', ['property_id' => $this->grey->id]);
    }

    public function test_the_list_of_listings_is_validated(): void
    {
        $this->save($this->blue, ['topic' => 'X', 'content' => 'Y', 'property_ids' => 'all'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('property_ids');

        $this->save($this->blue, ['topic' => 'X', 'content' => 'Y', 'property_ids' => array_fill(0, 201, $this->green->id)])
            ->assertUnprocessable();

        $this->assertDatabaseCount('property_knowledge_entries', 0);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function save(Property $property, array $payload): TestResponse
    {
        return $this->postJson("/api/v1/properties/{$property->id}/agent/knowledge", $payload);
    }

    private function makeProperty(string $name): Property
    {
        $property = $this->app->make(PropertyService::class)->create([
            'name' => $name,
            'property_type' => 'apartment',
            'address_line_1' => '12 King St',
            'postal_code' => 'M5H 1A1',
            'city' => 'Toronto',
            'country_code' => 'CA',
            'max_occupancy' => 2,
            'base_rate' => 9000,
        ]);
        $this->app->make(AgentBriefStore::class)->save($property, ['enabled' => true, 'bot_name' => 'Baily']);

        return $property->fresh();
    }
}
