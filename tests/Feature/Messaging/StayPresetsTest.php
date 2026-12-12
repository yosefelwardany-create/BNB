<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Messaging\Models\MessageTemplate;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Messaging\Models\ScheduledTemplateActivation;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The three ready-made stay messages on the scheduled templates screen.
 *
 * Making one is writing a template: it is created for the property switched
 * off, timed with the same rule any template uses, and sends nothing until a
 * person applies it after the preview.
 */
class StayPresetsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'CAD']);
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Lake House',
            'currency' => 'CAD',
            'timezone' => 'America/Toronto',
        ]);
        $this->property->forceFill([
            'wifi_network' => 'LakeNet',
            'wifi_password' => 'pine-cones-7',
            'door_code' => '4821',
            'parking_instructions' => 'Bay 3.',
        ])->save();
    }

    public function test_the_screen_lists_the_three_presets_with_their_timing_and_words(): void
    {
        $presets = $this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/scheduled-templates')
            ->assertOk()
            ->assertJsonPath('meta.vocabulary.Unit.parking', 'Parking instructions')
            ->json('meta.presets');

        $this->assertSame(['before_arrival', 'morning_after_check_in', 'checkout_reminder'], array_column($presets, 'key'));
        $this->assertSame(['24 hours before arrival', 'Morning after check-in', 'Checkout reminder'], array_column($presets, 'name'));
        $this->assertSame('1 day before check-in', $presets[0]['timing_label']);
        $this->assertSame('1 day after check-in at 10:00', $presets[1]['timing_label']);
        $this->assertSame('1 day before check-out at 18:00', $presets[2]['timing_label']);
        $this->assertStringContainsString('{{ door_code }}', $presets[0]['body']);
        $this->assertStringContainsString('{{ checkout_time }}', $presets[2]['body']);
    }

    public function test_each_preset_makes_a_template_for_the_property_switched_off_with_its_timing(): void
    {
        $expected = [
            'before_arrival' => ['check_in', -1440, null],
            'morning_after_check_in' => ['check_in', 1440, '10:00'],
            'checkout_reminder' => ['check_out', -1440, '18:00'],
        ];

        foreach ($expected as $preset => [$anchor, $offset, $time]) {
            $id = $this->actingAsUser($this->admin, $this->organization)
                ->postJson('/api/v1/scheduled-templates/from-preset', ['preset' => $preset, 'property_id' => $this->property->getKey()])
                ->assertCreated()
                ->assertJsonPath('data.property.id', $this->property->getKey())
                ->assertJsonPath('data.activations', [])
                ->json('data.id');

            $template = MessageTemplate::query()->findOrFail($id);
            $this->assertSame($anchor, $template->schedule_anchor);
            $this->assertSame($offset, (int) $template->schedule_offset_minutes);
            $this->assertSame($time, $template->schedule_time === null ? null : substr((string) $template->schedule_time, 0, 5));
            $this->assertSame('scheduled', $template->category);
        }

        // Off everywhere: nothing switched on, nothing queued, even after a run.
        $this->artisan('messages:apply-scheduled-templates')->assertSuccessful();
        $this->assertSame(0, ScheduledTemplateActivation::query()->count());
        $this->assertSame(0, ScheduledMessage::query()->count());
    }

    public function test_the_words_use_the_unit_variables_and_leave_out_what_the_property_has_not_recorded(): void
    {
        $full = $this->make('before_arrival');
        $this->assertStringContainsString('{{ unit_name }}', $full->body);
        $this->assertStringContainsString('{{ checkin_time }}', $full->body);
        $this->assertStringContainsString('{{ door_code }}', $full->body);
        $this->assertStringContainsString('{{ wifi_name }}', $full->body);
        $this->assertStringContainsString('{{ parking }}', $full->body);

        $this->property->forceFill(['parking_instructions' => null, 'wifi_password' => null, 'door_code' => null])->save();
        $bare = $this->make('before_arrival');
        $this->assertStringNotContainsString('{{ parking }}', $bare->body);
        $this->assertStringNotContainsString('{{ wifi_name }}', $bare->body);
        $this->assertStringNotContainsString('{{ door_code }}', $bare->body);
        $this->assertStringContainsString('{{ checkin_time }}', $bare->body);

        // Every word it uses is one the template editor accepts.
        $this->actingAsUser($this->admin, $this->organization)
            ->patchJson("/api/v1/scheduled-templates/{$full->getKey()}", ['body' => $full->body])
            ->assertOk();
    }

    public function test_making_one_needs_template_management_and_one_of_your_properties(): void
    {
        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $this->actingAsUser($agent, $this->organization)
            ->postJson('/api/v1/scheduled-templates/from-preset', ['preset' => 'checkout_reminder', 'property_id' => $this->property->getKey()])
            ->assertForbidden();

        $elsewhere = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'currency' => 'CAD']);
        $member = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $member->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($elsewhere->getKey());

        $this->actingAsUser($member, $this->organization)
            ->postJson('/api/v1/scheduled-templates/from-preset', ['preset' => 'checkout_reminder', 'property_id' => $this->property->getKey()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('property_id');

        $this->actingAsUser($this->admin, $this->organization)
            ->postJson('/api/v1/scheduled-templates/from-preset', ['preset' => 'every_hour', 'property_id' => $this->property->getKey()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('preset');

        $this->assertSame(0, MessageTemplate::query()->count());
    }

    private function make(string $preset): MessageTemplate
    {
        $id = $this->actingAsUser($this->admin, $this->organization)
            ->postJson('/api/v1/scheduled-templates/from-preset', ['preset' => $preset, 'property_id' => $this->property->getKey()])
            ->assertCreated()
            ->json('data.id');

        return MessageTemplate::query()->findOrFail($id);
    }
}
