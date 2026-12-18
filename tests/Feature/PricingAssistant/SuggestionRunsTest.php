<?php

declare(strict_types=1);

namespace Tests\Feature\PricingAssistant;

use App\Domain\Pricing\Models\PricingAssistantBatch;
use App\Domain\Pricing\Models\PricingAssistantRun;
use App\Domain\Pricing\Models\PricingRule;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\AutomaticPricing;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Insights and runs of suggestions: what the pricing bot reads, how a run is
 * stored so that Accept applies exactly what was shown, and who may see it.
 */
class SuggestionRunsTest extends TestCase
{
    use PricingAssistantFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPricingAssistant();
        $this->bookHistory();
    }

    public function test_insights_describe_the_property_from_its_own_data(): void
    {
        $data = $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/pricing/assistant/insights?property_id='.$this->property->getKey())
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $data);
        $this->assertSame($this->property->getKey(), $data[0]['property_id']);
        $this->assertSame('EUR', $data[0]['currency']);
        $this->assertSame(
            ['occupancy_next_30', 'occupancy_next_90', 'occupancy_last_90', 'adr_last_90', 'revpar_last_90', 'avg_lead_time_days', 'avg_length_of_stay', 'weekend_premium_observed', 'gap_nights_next_60'],
            array_keys($data[0]['metrics']),
        );
        $this->assertSame(100.0, (float) $data[0]['metrics']['adr_last_90']);
        $this->assertSame(1, $data[0]['metrics']['gap_nights_next_60']);
        $this->assertGreaterThan(0.5, $data[0]['metrics']['weekend_premium_observed']);
        $this->assertStringContainsString('no market or competitor data', $data[0]['data_notes'][0]);
    }

    public function test_a_run_is_stored_exactly_as_shown_and_expires_after_a_day(): void
    {
        $run = $this->suggest();

        $this->assertNotEmpty($run['suggestions']);
        $stored = PricingAssistantRun::query()->findOrFail($run['run_id']);

        $this->assertSame($this->manager->getKey(), $stored->user_id);
        $this->assertSame(array_column($run['suggestions'], 'id'), array_column($stored->suggestions, 'id'));
        $this->assertSame(range(1, count($run['suggestions'])), array_column($run['suggestions'], 'priority'));
        $this->assertSame(CarbonImmutable::parse($run['generated_at'])->addDay()->toIso8601String(), CarbonImmutable::parse($run['expires_at'])->toIso8601String());

        // The shown "from" of every price is what the Pricing page charges now.
        $plan = collect($this->app->make(AutomaticPricing::class)->plan(
            $this->property,
            PropertyPricing::for($this->property),
            $this->listing,
            CarbonImmutable::parse('2026-03-02'),
            90,
            withStrategies: false,
        )['nights'])->keyBy('date');

        foreach ($run['suggestions'] as $suggestion) {
            foreach ($suggestion['changes'] as $change) {
                $this->assertArrayNotHasKey('apply', $change);

                if ($change['type'] === 'nightly_price') {
                    $this->assertSame($plan[$change['date']]->current->minorUnits, (int) round($change['from'] * 100));
                }
            }
        }

        $this->travel(25)->hours();

        $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/pricing/assistant/batches', ['run_id' => $run['run_id'], 'suggestion_ids' => [$run['suggestions'][0]['id']]])
            ->assertStatus(422)
            ->assertJsonPath('errors.run_id.0', 'These suggestions are more than 24 hours old and prices may have moved. Ask the pricing bot for fresh ones.');

        $this->assertSame(0, PricingAssistantBatch::query()->count());
        Http::assertNothingSent();
    }

    public function test_the_horizon_is_checked(): void
    {
        $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/pricing/assistant/suggestions', ['horizon_days' => 900])
            ->assertStatus(422)
            ->assertJsonValidationErrors('horizon_days');
    }

    public function test_all_properties_are_read_with_the_same_method_each_on_its_own_data(): void
    {
        [$quiet] = $this->pricedProperty('Quiet Cottage', 1);

        $run = $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/pricing/assistant/suggestions', [])
            ->assertOk()
            ->json('data');

        $properties = array_values(array_unique(array_column($run['suggestions'], 'property_id')));
        $this->assertSame([$this->property->getKey()], $properties, 'The cottage has no history, so nothing is suggested for it.');

        $insights = collect($this->getJson('/api/v1/pricing/assistant/insights')->assertOk()->json('data'))->keyBy('property_id');
        $this->assertCount(2, $insights);
        $this->assertStringContainsString('No past bookings', implode(' ', $insights[$quiet->getKey()]['data_notes']));
        $this->assertNull($insights[$quiet->getKey()]['metrics']['avg_lead_time_days']);
    }

    public function test_a_last_minute_rule_the_engine_applies_is_not_doubled(): void
    {
        // A rule the engine cannot apply (an adjustment it does not know)
        // changes no price, so the bot still suggests its own discount.
        $inert = PricingRule::query()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Old last-minute',
            'kind' => PricingRule::KIND_LAST_MINUTE,
            'conditions' => ['lead_time_max' => 7],
            'adjustment_type' => 'percentage',
            'adjustment_value' => -15,
            'is_active' => true,
        ]);

        $run = $this->suggest();
        $this->assertNotNull($this->firstOfKind($run, 'last_minute_discount'));
        $this->assertStringNotContainsString('Old last-minute', implode("\n", $run['notes']));

        $inert->forceFill(['adjustment_type' => PricingRule::ADJUST_DECREASE_PERCENT, 'adjustment_value' => 1500])->save();

        $run = $this->suggest();
        $this->assertNull($this->firstOfKind($run, 'last_minute_discount'));
        $this->assertContains(
            'The pricing rule "Old last-minute" already lowers prices close to arrival (within 7 days), so the bot adds no last-minute discount of its own.',
            $run['notes'],
        );
    }

    public function test_another_organizations_property_reads_as_not_found(): void
    {
        $other = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'UTC']);
        [$theirs] = $this->pricedProperty('Elsewhere', 2, $other);

        $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/pricing/assistant/insights?property_id='.$theirs->getKey())
            ->assertNotFound();

        $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/pricing/assistant/suggestions', ['property_ids' => [$theirs->getKey()]])
            ->assertNotFound();

        $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/pricing/assistant/chat?property_id='.$theirs->getKey())
            ->assertNotFound();
    }

    public function test_a_person_restricted_to_other_properties_sees_only_theirs(): void
    {
        [$mine] = $this->pricedProperty('My Studio');
        $user = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $user->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($mine->getKey());

        $insights = $this->actingAsUser($user, $this->organization)
            ->getJson('/api/v1/pricing/assistant/insights')
            ->assertOk()
            ->json('data');

        $this->assertSame([$mine->getKey()], array_column($insights, 'property_id'));

        $this->actingAsUser($user, $this->organization)
            ->getJson('/api/v1/pricing/assistant/insights?property_id='.$this->property->getKey())
            ->assertNotFound();
    }

    public function test_reading_needs_the_pricing_pages_permission(): void
    {
        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);

        $this->actingAsUser($agent, $this->organization)->getJson('/api/v1/pricing/assistant/insights')->assertForbidden();
        $this->actingAsUser($agent, $this->organization)->postJson('/api/v1/pricing/assistant/suggestions', [])->assertForbidden();
        $this->actingAsUser($agent, $this->organization)->getJson('/api/v1/pricing/assistant/batches')->assertForbidden();
        $this->actingAsUser($agent, $this->organization)->postJson('/api/v1/pricing/assistant/chat', ['message' => 'Hi'])->assertForbidden();

        $reader = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $this->actingAsUser($reader, $this->organization)->getJson('/api/v1/pricing/assistant/insights')->assertOk();
    }
}
