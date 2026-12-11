<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\Models\AutomaticNightRate;
use App\Domain\Pricing\Models\AutomaticPricingChange;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Support\PermissionRegistry;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Manage > Pricing over HTTP: who may read, who may change, and that
 * Automatic is reached only through the preview and its confirmation.
 */
class PricingApiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private Listing $listing;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'UTC']);

        $this->property = Property::factory()->active()->inTimezone('UTC', 'EUR')->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Harbour Flat',
            'base_rate' => 10000,
            'cleaning_fee' => 0,
            'max_occupancy' => 4,
        ]);

        $this->listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'currency' => 'EUR',
            'minimum_nights' => 1,
        ]);
    }

    public function test_the_manage_permission_exists_and_only_the_right_roles_hold_it(): void
    {
        $this->assertContains('revenue.manage', PermissionRegistry::all());

        $holds = fn (string $role): bool => in_array('revenue.manage', RoleRegistry::permissionsFor($role), true);

        $this->assertTrue($holds(RoleRegistry::PROPERTY_MANAGER));
        $this->assertFalse($holds(RoleRegistry::READ_ONLY));
        $this->assertFalse($holds(RoleRegistry::RESERVATIONS_AGENT));
        $this->assertFalse($holds(RoleRegistry::ACCOUNTANT));
    }

    public function test_a_viewer_can_read_the_page_but_change_nothing(): void
    {
        $viewer = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $this->actingAsUser($viewer, $this->organization);

        $this->getJson('/api/v1/pricing/properties')
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->property->getKey())
            ->assertJsonPath('data.0.mode', 'off');

        $this->getJson("/api/v1/pricing/properties/{$this->property->getKey()}")
            ->assertOk()
            ->assertJsonPath('data.settings.mode', 'off')
            ->assertJsonPath('data.can_manage', false)
            ->assertJsonCount(30, 'data.nights');

        $this->getJson("/api/v1/pricing/properties/{$this->property->getKey()}/preview")->assertOk();
        $this->getJson("/api/v1/pricing/properties/{$this->property->getKey()}/changes")->assertOk();

        $this->putJson("/api/v1/pricing/properties/{$this->property->getKey()}", ['mode' => 'suggest'])->assertForbidden();
        $this->postJson("/api/v1/pricing/properties/{$this->property->getKey()}/activate", [
            'confirm' => true, 'nights' => 0, 'total_change' => 0,
        ])->assertForbidden();

        $this->assertSame(0, PropertyPricing::query()->count());
    }

    public function test_someone_without_revenue_view_cannot_read_it(): void
    {
        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $this->actingAsUser($agent, $this->organization);

        $this->getJson('/api/v1/pricing/properties')->assertForbidden();
        $this->getJson("/api/v1/pricing/properties/{$this->property->getKey()}")->assertForbidden();
    }

    public function test_a_manager_saves_settings_but_saving_never_turns_automatic_on(): void
    {
        // A Tuesday: the first night is then a weeknight, so the weekend
        // premium below does not add to the decay on a Friday or Saturday run.
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'UTC'));

        $manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $this->actingAsUser($manager, $this->organization);

        $this->putJson("/api/v1/pricing/properties/{$this->property->getKey()}", ['mode' => 'automatic'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['mode']);
        $this->assertSame(0, PropertyPricing::query()->count());

        $this->putJson("/api/v1/pricing/properties/{$this->property->getKey()}", [
            'mode' => 'suggest',
            'minimum_nightly_rate' => 8000,
            'fixed_costs_per_night' => 6500,
            'strategies' => [
                'last_minute_decay' => ['window_days' => 10, 'steps_percent' => [4, 8, 12]],
                'weekday_premiums' => ['enabled' => true, 'weekend_percent' => 15],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.settings.mode', 'suggest')
            ->assertJsonPath('data.settings.floor.amount', 8000)
            ->assertJsonPath('data.settings.strategies.last_minute_decay.steps_percent', [4, 8, 12])
            ->assertJsonPath('data.settings.strategies.last_minute_decay.window_days', 10)
            ->assertJsonPath('data.settings.strategies.weekday_premiums.enabled', true)
            ->assertJsonPath('data.can_manage', true)
            ->assertJsonPath('data.nights.0.adjustment_basis_points', -400);

        $settings = PropertyPricing::for($this->property);
        $this->assertSame('suggest', $settings->mode);
        $this->assertSame($manager->getKey(), $settings->updated_by_id);
        $this->assertSame(0, AutomaticNightRate::query()->count(), 'Suggest only writes nothing.');

        $this->putJson("/api/v1/pricing/properties/{$this->property->getKey()}", [
            'strategies' => ['last_minute_decay' => ['steps_percent' => [120]]],
        ])->assertStatus(422)->assertJsonValidationErrors(['strategies.last_minute_decay.steps_percent.0']);
    }

    public function test_automatic_is_turned_on_through_the_preview_and_a_change_is_reverted_in_one_click(): void
    {
        $manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $this->actingAsUser($manager, $this->organization);
        $base = "/api/v1/pricing/properties/{$this->property->getKey()}";

        $preview = $this->getJson($base.'/preview')->assertOk()->json('data');
        $this->assertSame(14, $preview['nights']);
        $this->assertSame(14, $preview['lower']);
        $this->assertSame(0, AutomaticNightRate::query()->count(), 'The preview writes nothing.');

        $this->postJson($base.'/activate', ['nights' => $preview['nights'], 'total_change' => $preview['total_change']['amount']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confirm']);

        $this->postJson($base.'/activate', ['confirm' => true, 'nights' => 3, 'total_change' => -100])
            ->assertStatus(409);
        $this->assertSame(0, PropertyPricing::query()->where('mode', 'automatic')->count());

        $this->postJson($base.'/activate', [
            'confirm' => true,
            'nights' => $preview['nights'],
            'total_change' => $preview['total_change']['amount'],
        ])
            ->assertOk()
            ->assertJsonPath('data.settings.mode', 'automatic')
            ->assertJsonPath('data.settings.activated_by.id', $manager->getKey())
            ->assertJsonPath('run.nights', 14);

        $changes = $this->getJson($base.'/changes')->assertOk()->json('data');
        $this->assertCount(14, $changes);
        $this->assertTrue(collect($changes)->every(fn (array $row): bool => $row['revertible']));

        $target = collect($changes)->firstWhere('night', now('UTC')->addDays(4)->toDateString());
        $this->postJson("/api/v1/pricing/changes/{$target['id']}/revert")
            ->assertOk()
            ->assertJsonPath('data.new.amount', 10000)
            ->assertJsonPath('data.reverts_change_id', $target['id']);

        $this->postJson("/api/v1/pricing/changes/{$target['id']}/revert")->assertStatus(422);

        $row = collect($this->getJson($base.'/changes')->json('data'))->firstWhere('id', $target['id']);
        $this->assertFalse($row['revertible']);
        $this->assertNotNull($row['reverted_at']);

        // A viewer cannot revert.
        $viewer = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $other = AutomaticPricingChange::query()->where('kind', 'automatic')->whereNull('reverted_at')->first();
        $this->actingAsUser($viewer, $this->organization)
            ->postJson("/api/v1/pricing/changes/{$other->getKey()}/revert")
            ->assertForbidden();

        // Switching to Off puts every night back and leaves nothing stored.
        $this->actingAsUser($manager, $this->organization)
            ->putJson($base, ['mode' => 'off'])
            ->assertOk()
            ->assertJsonPath('data.settings.mode', 'off');
        $this->assertSame(0, AutomaticNightRate::query()->count());
        $this->assertSame(13, AutomaticPricingChange::query()->where('kind', AutomaticPricingChange::KIND_SWITCHED_OFF)->count());
        Http::assertNothingSent();
    }

    public function test_another_organizations_property_is_not_found(): void
    {
        $other = $this->createOrganization(['base_currency' => 'EUR']);
        $admin = $this->createUser($other, [RoleRegistry::ORGANIZATION_ADMIN]);

        $this->actingAsUser($admin, $other)
            ->getJson("/api/v1/pricing/properties/{$this->property->getKey()}")
            ->assertNotFound();
    }
}
