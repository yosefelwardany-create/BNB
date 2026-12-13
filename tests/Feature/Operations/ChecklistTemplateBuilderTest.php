<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\ChecklistTemplate;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Operations\Concerns\BuildsTurnovers;
use Tests\TestCase;

/**
 * Room-by-room cleaning checklists a host builds per property: sections,
 * proof a step needs (a photo, a video, either), starter rooms, copying a
 * checklist to other listings, and bringing upcoming cleans up to date.
 */
class ChecklistTemplateBuilderTest extends TestCase
{
    use BuildsTurnovers;
    use RefreshDatabase;

    private Organization $organization;

    private User $manager;

    private User $rita;

    private Property $alfama;

    private Property $baixa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00:00', 'UTC'));

        $this->organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'Europe/Lisbon']);
        $this->manager = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER]);
        $this->rita = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Rita', 'last_name' => 'Moss']);
        $this->alfama = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Alfama Loft']);
        $this->baixa = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Baixa Flat']);
    }

    public function test_items_carry_a_room_and_the_proof_they_need_with_the_old_flag_kept_in_step(): void
    {
        $response = $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/checklist-templates', [
                'name' => 'Alfama turnover',
                'kind' => 'cleaning',
                'property_id' => $this->alfama->getKey(),
                'items' => [
                    ['section' => 'Kitchen', 'label' => 'Wipe the hob', 'proof' => 'none'],
                    ['section' => 'Kitchen', 'label' => 'Photo of the fridge', 'proof' => 'photo'],
                    ['section' => 'Staging / Final check', 'label' => 'Walkthrough', 'proof' => 'video'],
                    ['section' => 'Linens', 'label' => 'Beds made', 'proof' => 'any'],
                    // An older client that only knows the flag.
                    ['section' => 'Bathroom', 'label' => 'Shower', 'requires_photo' => true],
                ],
            ])
            ->assertCreated();

        $items = $response->json('data.items');

        $this->assertSame(['none', 'photo', 'video', 'any', 'photo'], array_column($items, 'proof'));
        $this->assertSame([false, true, true, true, true], array_column($items, 'requires_photo'));
        $this->assertSame(['Kitchen', 'Kitchen', 'Staging / Final check', 'Linens', 'Bathroom'], array_column($items, 'section'));

        $this->postJson('/api/v1/checklist-templates', [
            'name' => 'Bad',
            'kind' => 'cleaning',
            'items' => [['label' => 'Something', 'proof' => 'hologram']],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.proof');
    }

    public function test_a_turnover_copies_the_proof_onto_its_checklist(): void
    {
        $template = ChecklistTemplate::query()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Alfama turnover',
            'kind' => TaskKind::Cleaning->value,
            'property_id' => $this->alfama->getKey(),
            'items' => [
                ['section' => 'Kitchen', 'label' => 'Wipe the hob', 'proof' => 'none', 'requires_photo' => false],
                ['section' => 'Staging / Final check', 'label' => 'Walkthrough', 'proof' => 'video', 'requires_photo' => true],
                ['section' => 'Bathroom', 'label' => 'Shower', 'requires_photo' => true],
            ],
        ]);

        $task = $this->turnoverFor($this->stay($this->alfama, '2026-12-08', '2026-12-14'));
        $items = $task->checklistItems()->get();

        $this->assertSame([null, 'video', 'photo'], $items->pluck('proof')->all());
        $this->assertSame([false, true, true], $items->pluck('requires_photo')->all());
        $this->assertSame('Staging / Final check', $items[1]->section);
        $this->assertSame('video', $items[1]->proofRequired());
        $this->assertNotNull($template);
    }

    public function test_starter_rooms_come_with_sensible_steps(): void
    {
        $starters = $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/checklist-templates/starters')
            ->assertOk()
            ->json('data');

        $this->assertSame(
            ['Kitchen', 'Bathroom', 'Bedroom', 'Living area', 'Linens', 'Restock', 'Staging / Final check'],
            array_column($starters, 'section'),
        );

        foreach ($starters as $starter) {
            $this->assertNotEmpty($starter['items']);
            foreach ($starter['items'] as $item) {
                $this->assertContains($item['proof'], ['none', 'photo', 'video', 'any']);
            }
        }

        $this->actingAsUser($this->rita, $this->organization)
            ->getJson('/api/v1/checklist-templates/starters')
            ->assertForbidden();
    }

    public function test_duplicating_replaces_or_creates_each_listings_checklist_and_never_its_own(): void
    {
        $source = $this->template($this->alfama, 'Alfama turnover', [['section' => 'Kitchen', 'label' => 'Wipe the hob', 'proof' => 'photo']]);
        $existing = $this->template($this->baixa, 'Old Baixa list', [['section' => 'Bathroom', 'label' => 'Old step', 'proof' => 'none']]);
        $chiado = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Chiado Studio']);

        $this->actingAsUser($this->manager, $this->organization);
        $url = '/api/v1/checklist-templates/'.$source->getKey().'/duplicate';

        // A dry run says what would happen and changes nothing.
        $plan = $this->postJson($url, ['property_ids' => [$this->baixa->getKey(), $chiado->getKey(), $this->alfama->getKey()], 'dry_run' => true])
            ->assertOk()
            ->json('data');

        $this->assertSame(['Baixa Flat'], array_column($plan['replaced'], 'property_name'));
        $this->assertSame(['Chiado Studio'], array_column($plan['created'], 'property_name'));
        $this->assertSame(['Alfama Loft'], array_column($plan['skipped'], 'property_name'));
        $this->assertSame('Old step', $existing->fresh()->items[0]['label']);

        $this->postJson($url, ['property_ids' => [$this->baixa->getKey(), $chiado->getKey(), $this->alfama->getKey()]])
            ->assertOk();

        // Baixa's own checklist was replaced in place, not added to.
        $this->assertSame(1, ChecklistTemplate::query()->where('property_id', $this->baixa->getKey())->where('is_active', true)->count());
        $this->assertSame('Wipe the hob', $existing->fresh()->items[0]['label']);
        $this->assertSame('photo', $existing->fresh()->items[0]['proof']);

        $created = ChecklistTemplate::query()->where('property_id', $chiado->getKey())->firstOrFail();
        $this->assertSame('cleaning', $created->kind);
        $this->assertSame($source->fresh()->items, $created->items);

        // Never a second copy at the source's own property.
        $this->assertSame(1, ChecklistTemplate::query()->where('property_id', $this->alfama->getKey())->count());
    }

    public function test_a_restricted_member_cannot_duplicate_onto_a_property_they_cannot_see(): void
    {
        $source = $this->template($this->alfama, 'Alfama turnover', [['section' => 'Kitchen', 'label' => 'Wipe the hob', 'proof' => 'none']]);

        $limited = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER]);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($this->alfama->getKey());

        $this->actingAsUser($limited, $this->organization)
            ->postJson('/api/v1/checklist-templates/'.$source->getKey().'/duplicate', ['property_ids' => [$this->baixa->getKey()]])
            ->assertForbidden();

        $this->assertSame(0, ChecklistTemplate::query()->where('property_id', $this->baixa->getKey())->count());
    }

    public function test_applying_brings_only_upcoming_cleans_that_have_not_started_up_to_date(): void
    {
        $old = $this->template($this->alfama, 'Alfama turnover', [['section' => 'Kitchen', 'label' => 'Old step', 'proof' => 'none']]);
        $tasks = app(TaskService::class);

        $notStarted = $this->turnoverFor($this->stay($this->alfama, '2026-12-08', '2026-12-14'));
        $accepted = $this->turnoverFor($this->stay($this->alfama, '2026-12-14', '2026-12-16'));
        $tasks->assign($accepted, $this->rita->getKey());
        $tasks->transitionTo($accepted, TaskStatus::Accepted);
        $inProgress = $this->turnoverFor($this->stay($this->alfama, '2026-12-16', '2026-12-18'));
        $tasks->transitionTo($inProgress, TaskStatus::InProgress);
        $finished = $this->turnoverFor($this->stay($this->alfama, '2026-12-01', '2026-12-05'));
        $finished->forceFill(['status' => TaskStatus::Completed, 'completed_at' => now()->subDays(7)])->save();
        $worked = $this->turnoverFor($this->stay($this->alfama, '2026-12-18', '2026-12-20'));
        $worked->checklistItems()->first()->forceFill(['status' => 'passed'])->save();
        $elsewhere = $this->turnoverFor($this->stay($this->baixa, '2026-12-08', '2026-12-14'));

        $old->forceFill(['items' => [
            ['section' => 'Kitchen', 'label' => 'Wipe the hob', 'proof' => 'none', 'requires_photo' => false],
            ['section' => 'Staging / Final check', 'label' => 'Walkthrough', 'proof' => 'video', 'requires_photo' => true],
        ]])->save();

        $this->actingAsUser($this->manager, $this->organization);
        $url = '/api/v1/checklist-templates/'.$old->getKey();

        $this->getJson($url.'/upcoming')->assertOk()->assertJsonPath('data.count', 2);

        $this->postJson($url.'/apply')->assertOk()->assertJsonPath('data.updated', 2);

        foreach ([$notStarted, $accepted] as $task) {
            $this->assertSame(['Wipe the hob', 'Walkthrough'], $task->checklistItems()->pluck('label')->all());
            $this->assertSame('video', $task->checklistItems()->get()[1]->proof);
        }

        foreach ([$inProgress, $finished, $worked] as $task) {
            $this->assertSame(['Old step'], $task->checklistItems()->pluck('label')->all());
        }

        $this->assertSame([], $elsewhere->checklistItems()->pluck('label')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'checklist_template.applied', 'auditable_id' => $old->getKey()]);
    }

    public function test_a_clean_with_media_already_is_left_alone(): void
    {
        $template = $this->template($this->alfama, 'Alfama turnover', [['section' => 'Kitchen', 'label' => 'Old step', 'proof' => 'none']]);
        $task = $this->turnoverFor($this->stay($this->alfama, '2026-12-08', '2026-12-14'));
        TaskPhoto::query()->create([
            'organization_id' => $task->organization_id,
            'task_id' => $task->getKey(),
            'disk' => 'local',
            'path' => 'x/before.jpg',
            'stage' => 'before',
        ]);
        $template->forceFill(['items' => [['section' => 'Kitchen', 'label' => 'New step', 'proof' => 'none', 'requires_photo' => false]]])->save();

        $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/checklist-templates/'.$template->getKey().'/apply')
            ->assertOk()
            ->assertJsonPath('data.updated', 0);

        $this->assertSame(['Old step'], $task->checklistItems()->pluck('label')->all());
    }

    public function test_a_cleaner_cannot_duplicate_or_apply(): void
    {
        $template = $this->template($this->alfama, 'Alfama turnover', [['section' => 'Kitchen', 'label' => 'Wipe the hob', 'proof' => 'none']]);

        $this->actingAsUser($this->rita, $this->organization)
            ->postJson('/api/v1/checklist-templates/'.$template->getKey().'/duplicate', ['property_ids' => [$this->baixa->getKey()]])
            ->assertForbidden();
        $this->postJson('/api/v1/checklist-templates/'.$template->getKey().'/apply')->assertForbidden();
        $this->getJson('/api/v1/checklist-templates/'.$template->getKey().'/upcoming')->assertForbidden();

        $this->assertSame(0, ChecklistTemplate::query()->where('property_id', $this->baixa->getKey())->count());
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function template(Property $property, string $name, array $items): ChecklistTemplate
    {
        return ChecklistTemplate::query()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => $name,
            'kind' => TaskKind::Cleaning->value,
            'property_id' => $property->getKey(),
            'items' => array_map(fn (array $item): array => $item + ['requires_photo' => ($item['proof'] ?? 'none') !== 'none'], $items),
        ]);
    }
}
