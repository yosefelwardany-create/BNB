<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\PropertyHelper;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Operations\Concerns\BuildsTurnovers;
use Tests\TestCase;

/**
 * "Mark unit ready": the cleaner's proof that a turnover is done.
 *
 * At least one photograph, always. The clean is completed through the task
 * service like any other, so its checklist and its transitions still hold; the
 * people running the day are told in Habitat; and a second tap, a retried
 * upload or a double submit changes nothing. No guest hears about any of it.
 */
class MarkUnitReadyTest extends TestCase
{
    use BuildsTurnovers;
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private User $manager;

    private User $cleaner;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00:00', 'UTC'));
        Storage::fake('local');
        Storage::fake('attachments');
        Http::fake();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);
        $this->manager = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER], ['first_name' => 'Nora', 'last_name' => 'Vale']);
        $this->cleaner = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Rita', 'last_name' => 'Moss']);

        $this->property = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Alfama Loft', 'internal_name' => null]);
        $departure = $this->stay($this->property, '2026-12-09', $this->localDate($this->property));

        $this->task = $this->turnoverFor($departure);
        $this->app->make(TaskService::class)->assign($this->task, $this->cleaner->getKey());
    }

    public function test_it_requires_at_least_one_photo(): void
    {
        $this->actingAsUser($this->cleaner, $this->organization)
            ->post($this->url(), ['note' => 'All done'], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('photos');

        $this->assertSame(TaskStatus::Assigned, $this->task->fresh()->status);
    }

    public function test_it_completes_the_clean_and_keeps_the_photos(): void
    {
        $response = $this->markReady(['note' => 'Spare towels in the hall cupboard.'])
            ->assertOk()
            ->assertJsonPath('already_ready', false)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.ready.photos', 2)
            ->assertJsonPath('data.ready.by_name', 'Rita Moss');

        $task = $this->task->fresh();

        $this->assertSame(TaskStatus::Completed, $task->status);
        $this->assertNotNull($task->started_at);
        $this->assertNotNull($task->completed_at);
        $this->assertSame($this->cleaner->getKey(), $task->metadata['ready']['by_id']);
        $this->assertSame('Spare towels in the hall cupboard.', $task->metadata['ready']['note']);
        $this->assertNotNull($response->json('data.ready.at'));

        $photos = TaskPhoto::query()->where('task_id', $task->getKey())->get();
        $this->assertCount(2, $photos);

        foreach ($photos as $photo) {
            $this->assertSame('after', $photo->stage);
            $this->assertSame($this->cleaner->getKey(), $photo->uploaded_by_id);
            Storage::disk($photo->disk)->assertExists($photo->path);
        }

        $this->assertTrue(AuditLog::query()
            ->where('action', 'task.unit_ready')
            ->where('auditable_id', $task->getKey())
            ->exists());
        $this->assertTrue(AuditLog::query()
            ->where('action', 'task.completed')
            ->where('auditable_id', $task->getKey())
            ->exists());
    }

    public function test_it_tells_the_staff_running_the_day_and_nobody_else(): void
    {
        // Somebody limited to another property is not told about this one.
        $elsewhere = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER]);
        $membership = $elsewhere->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($this->propertyIn($this->organization, 'Europe/Lisbon')->getKey());

        // The property's own manager is, whatever their role.
        $propertyManager = $this->createUser($this->organization, [RoleRegistry::ACCOUNTANT]);
        PropertyHelper::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'role' => PropertyHelper::ROLE_MANAGER,
            'user_id' => $propertyManager->getKey(),
        ]);

        $this->markReady()->assertOk();

        $told = Notification::query()->where('type', 'task.unit_ready')->get();

        $this->assertEqualsCanonicalizing(
            [$this->manager->getKey(), $propertyManager->getKey()],
            $told->pluck('user_id')->all(),
        );

        $notification = $told->firstWhere('user_id', $this->manager->getKey());
        $this->assertSame('Unit ready: Alfama Loft · by Rita Moss · 2 photos', $notification->title);
        $this->assertStringContainsString('task='.$this->task->getKey(), (string) $notification->url);
        $this->assertStringStartsWith('/turnovers', (string) $notification->url);

        // No guest is messaged, and nothing leaves Habitat.
        $this->assertDatabaseCount('messages', 0);
        Http::assertNothingSent();
    }

    public function test_a_second_submit_changes_nothing(): void
    {
        $this->markReady()->assertOk()->assertJsonPath('already_ready', false);

        $this->markReady(photos: 3)
            ->assertOk()
            ->assertJsonPath('already_ready', true)
            ->assertJsonPath('data.ready.photos', 2);

        $this->assertSame(2, TaskPhoto::query()->where('task_id', $this->task->getKey())->count());
        $this->assertSame(1, Notification::query()->where('type', 'task.unit_ready')->where('user_id', $this->manager->getKey())->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'task.unit_ready')->count());
    }

    public function test_a_blocked_clean_is_refused_with_the_reason(): void
    {
        $tasks = $this->app->make(TaskService::class);
        $tasks->transitionTo($this->task->fresh(), TaskStatus::Blocked, 'No key at the lockbox');

        $this->markReady()
            ->assertUnprocessable()
            ->assertJsonPath('reason', 'blocked')
            ->assertJsonFragment(['message' => 'This clean is blocked: No key at the lockbox. A coordinator has to unblock it before the unit can be marked ready.']);

        $this->assertSame(TaskStatus::Blocked, $this->task->fresh()->status);
        $this->assertSame(0, TaskPhoto::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_cancelled_or_already_completed_clean_is_refused(): void
    {
        $tasks = $this->app->make(TaskService::class);
        $tasks->transitionTo($this->task->fresh(), TaskStatus::Cancelled, 'The reservation was cancelled.');

        $this->markReady()
            ->assertUnprocessable()
            ->assertJsonPath('reason', 'cancelled');

        $other = $this->turnoverFor($this->stay($this->property, '2026-12-01', '2026-12-05'));
        $tasks->assign($other, $this->cleaner->getKey());
        $tasks->complete($other->fresh());

        $this->markReady(task: $other)
            ->assertUnprocessable()
            ->assertJsonPath('reason', 'completed');
    }

    public function test_an_unfinished_checklist_is_refused_until_its_items_are_ticked(): void
    {
        $tasks = $this->app->make(TaskService::class);
        $tasks->attachChecklistItems($this->task, [['label' => 'Strip the beds'], ['label' => 'Empty the bins']]);
        $items = $this->task->checklistItems()->get();

        $this->markReady()
            ->assertUnprocessable()
            ->assertJsonPath('reason', 'checklist')
            ->assertJsonCount(2, 'blockers');

        // Refused as a whole: no photo kept, no item ticked, nothing to clean up.
        $this->assertSame(TaskStatus::Assigned, $this->task->fresh()->status);
        $this->assertSame(0, TaskPhoto::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->markReady(extra: ['checklist' => $items->pluck('id')->all()])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->assertSame(['passed', 'passed'], $this->task->checklistItems()->pluck('status')->all());
    }

    public function test_a_cleaner_cannot_mark_somebody_elses_clean_ready(): void
    {
        $this->app->make(TaskService::class)->assign($this->task->fresh(), $this->manager->getKey());

        $this->markReady()->assertForbidden();

        $this->assertSame(0, TaskPhoto::query()->count());
    }

    public function test_only_cleaning_work_marks_a_unit_ready(): void
    {
        $repair = $this->app->make(TaskService::class)->create([
            'kind' => 'maintenance',
            'title' => 'Fix the blind',
            'property_id' => $this->property->getKey(),
            'assigned_to_id' => $this->cleaner->getKey(),
        ]);

        $this->markReady(task: $repair)
            ->assertUnprocessable()
            ->assertJsonPath('reason', 'kind');
    }

    private function url(?Task $task = null): string
    {
        return '/api/v1/operations/turnovers/'.($task ?? $this->task)->getKey().'/ready';
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function markReady(array $extra = [], int $photos = 2, ?Task $task = null, ?User $as = null): TestResponse
    {
        $files = [];
        for ($i = 1; $i <= $photos; $i++) {
            $files[] = UploadedFile::fake()->image("after-{$i}.jpg", 800, 600);
        }

        return $this->actingAsUser($as ?? $this->cleaner, $this->organization)
            ->post($this->url($task), array_merge(['photos' => $files], $extra), ['Accept' => 'application/json']);
    }
}
