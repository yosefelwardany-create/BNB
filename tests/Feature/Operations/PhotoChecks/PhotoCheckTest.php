<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\PhotoChecks;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Integrations\DataObjects\AIPhotoComparison;
use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;
use App\Domain\Integrations\Providers\AI\EchoAIProvider;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Exceptions\InvalidTaskTransitionException;
use App\Domain\Operations\Jobs\ComparePhotoShot;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\PhotoFinding;
use App\Domain\Operations\Models\PhotoShot;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\PhotoChecks\PhotoCheckNotifications;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Operations\Services\UnitReadiness;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Operations\Concerns\BuildsPhotoChecks;
use Tests\Support\FakePhotoAI;
use Tests\TestCase;

/**
 * The photo check of a clean: what is asked for, what is refused, and when
 * the clean closes.
 */
class PhotoCheckTest extends TestCase
{
    use BuildsPhotoChecks, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPhotoChecks();
    }

    public function test_a_clean_cannot_be_finished_any_way_until_its_photo_check_passes(): void
    {
        $blockers = app(TaskService::class)->completionBlockers($this->task);
        $this->assertSame(['A supervisor has to pass the photo check first.'], $blockers);

        app(TaskService::class)->transitionTo($this->task, TaskStatus::InProgress);

        try {
            app(TaskService::class)->transitionTo($this->task, TaskStatus::Completed);
            $this->fail('The clean closed without its photo check.');
        } catch (InvalidTaskTransitionException) {
            $this->assertSame(TaskStatus::InProgress, $this->task->fresh()->status);
        }

        $this->actingAsUser($this->host, $this->organization)
            ->post("/api/v1/operations/turnovers/{$this->task->getKey()}/ready", ['photos' => [$this->photo()]], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('reason', UnitReadiness::PHOTO_CHECK);

        // The supervisor is told once, however often the button is pressed.
        $this->actingAsUser($this->host, $this->organization)
            ->post("/api/v1/operations/turnovers/{$this->task->getKey()}/ready", ['photos' => [$this->photo()]], ['Accept' => 'application/json'])
            ->assertUnprocessable();
        $this->assertSame(1, $this->told($this->sam, PhotoCheckNotifications::WANTED));
    }

    public function test_an_apartment_without_a_standard_in_use_is_not_affected(): void
    {
        $this->standard->update(['is_active' => false]);
        $this->assertSame([], app(TaskService::class)->completionBlockers($this->task));

        $this->actingAsUser($this->sam, $this->organization)
            ->postJson('/api/v1/photo-checks/checks', ['kind' => 'cleaning', 'task_id' => $this->task->getKey()])
            ->assertUnprocessable();
    }

    public function test_the_clean_closes_by_itself_when_every_angle_passes(): void
    {
        $check = $this->start();
        $this->shoot($check, $this->kitchen)->assertOk()->assertJsonPath('data.status', PhotoShot::PASS);
        $this->assertSame(PhotoCheck::IN_PROGRESS, $check->refresh()->status);
        $this->assertTrue($this->task->fresh()->status->isOpen());

        $this->shoot($check, $this->bedroom)->assertOk();

        $this->assertSame(PhotoCheck::PASSED, $check->refresh()->status);
        $task = $this->task->fresh();
        $this->assertSame(TaskStatus::Completed, $task->status);
        $this->assertSame(2, UnitReadiness::readyInfo($task)['photos']);
        $this->assertSame('Sam Reed', UnitReadiness::readyInfo($task)['by_name']);
        $this->assertSame(1, $this->told($this->host, UnitReadiness::NOTIFICATION));

        $this->assertCount(2, $this->ai->asked);
        $this->assertSame(AIPhotoComparison::CLEANING, $this->ai->asked[0]->purpose);
        $this->assertSame('Kitchen', $this->ai->asked[0]->room);
        $this->assertNotSame($this->ai->asked[0]->before, $this->ai->asked[0]->now);
    }

    public function test_something_to_fix_goes_to_the_cleaner_once_and_only_that_angle_is_taken_again(): void
    {
        $this->ai->willSay(FakePhotoAI::found(['cleanliness', 'Crumbs on the worktop', 'Wipe the worktop']), FakePhotoAI::clean());
        $check = $this->start();

        // The supervisor sees it straight away.
        $this->shoot($check, $this->kitchen)->assertOk()
            ->assertJsonPath('data.status', PhotoShot::FAIL)
            ->assertJsonPath('data.findings.0.fix', 'Wipe the worktop');
        $this->assertSame(0, $this->told($this->rita, PhotoCheckNotifications::FIX));

        $this->shoot($check, $this->bedroom);
        $this->assertSame(PhotoCheck::NEEDS_FIX, $check->refresh()->status);
        $this->assertSame(1, $check->rounds);
        $this->assertTrue($this->task->fresh()->status->isOpen());

        $note = Notification::query()->where('user_id', $this->rita->getKey())->where('type', PhotoCheckNotifications::FIX)->sole();
        $this->assertStringContainsString('Kitchen: Wipe the worktop', (string) $note->body);

        // Their own portal says it too.
        $this->actingAsUser($this->rita, $this->organization)->getJson($this->portal($this->rita, '/'.$this->task->getKey()))
            ->assertOk()
            ->assertJsonPath('data.photo_check.status', 'needs_fix')
            ->assertJsonPath('data.photo_check.notes.0.fixes.0', 'Wipe the worktop (by the window)');

        // The bedroom passed and is not asked for again.
        $this->actingAsUser($this->sam, $this->organization)
            ->postJson("/api/v1/photo-checks/checks/{$check->getKey()}/angles/{$this->bedroom->getKey()}/shots")->assertUnprocessable();

        // Still not clean: another round, another message.
        $this->ai->willSay(FakePhotoAI::found(['cleanliness', 'Streaks on the worktop', 'Dry the worktop']));
        $this->shoot($check, $this->kitchen);
        $this->assertSame(2, $check->refresh()->rounds);
        $this->assertSame(2, $this->told($this->rita, PhotoCheckNotifications::FIX));
        $this->assertSame(1, PhotoFinding::query()->where('status', PhotoFinding::OPEN)->count(), 'The first round\'s crumbs are gone.');

        $this->shoot($check, $this->kitchen);
        $this->assertSame(PhotoCheck::PASSED, $check->refresh()->status);
        $this->assertSame(TaskStatus::Completed, $this->task->fresh()->status);
    }

    public function test_a_blurry_or_dark_photo_is_asked_for_again_without_asking_the_ai(): void
    {
        $check = $this->start();

        $this->shoot($check, $this->kitchen, $this->photo('blurry'))->assertOk()
            ->assertJsonPath('data.status', PhotoShot::RETAKE)
            ->assertJsonPath('data.reason', 'This photo is blurry. Hold the phone still, let it focus and take it again.');
        $this->assertStringContainsString('too dark', $this->shoot($check, $this->kitchen, $this->photo('dark'))->json('data.reason'));

        $this->assertSame([], $this->ai->asked);
        $this->assertCount(2, Storage::disk('local')->allFiles('organizations/'.$this->organization->getKey().'/photo-standards/'.$this->standard->getKey()));
        $this->assertSame([], Storage::disk('local')->allFiles('organizations/'.$this->organization->getKey().'/photo-checks'));

        $this->shoot($check, $this->kitchen)->assertJsonPath('data.status', PhotoShot::PASS);
    }

    public function test_a_photo_from_another_angle_or_of_a_screen_is_asked_for_again(): void
    {
        $this->ai->willSay(FakePhotoAI::retake('different_angle'), FakePhotoAI::retake('not_live'));
        $check = $this->start();

        $this->assertStringContainsString('another angle', $this->shoot($check, $this->kitchen)->assertJsonPath('data.status', PhotoShot::RETAKE)->json('data.reason'));
        $this->assertStringContainsString('photo of a screen', $this->shoot($check, $this->kitchen)->json('data.reason'));
        $this->shoot($check, $this->bedroom);
        $this->assertSame(PhotoCheck::IN_PROGRESS, $check->refresh()->status);
    }

    public function test_only_a_new_photo_taken_when_asked_for_is_accepted(): void
    {
        Queue::fake();
        $check = $this->start();
        $first = $this->photo();
        $sent = $this->shoot($check, $this->kitchen, $first)->assertJsonPath('data.status', PhotoShot::CHECKING)->json('data.id');
        Queue::assertPushed(ComparePhotoShot::class, 1);

        // The same upload again is a retry: same answer, checked once.
        $this->send($sent, $first)->assertOk()->assertJsonPath('data.id', $sent);
        Queue::assertPushed(ComparePhotoShot::class, 1);
        // A different one is not.
        $this->send($sent, $this->photo())->assertUnprocessable();

        // An old photo for a new angle.
        $this->shoot($check, $this->bedroom, $first)->assertJsonPath('data.status', PhotoShot::RETAKE)
            ->assertJsonPath('data.reason', 'This photo was used before. Take a new one.');

        // Asked for, then left too long.
        $shot = $this->actingAsUser($this->sam, $this->organization)
            ->postJson("/api/v1/photo-checks/checks/{$check->getKey()}/angles/{$this->bedroom->getKey()}/shots")->json('data.id');
        $this->travel(11)->minutes();
        $this->send($shot, $this->photo())->assertUnprocessable();

        // Not a picture at all.
        $shot = $this->actingAsUser($this->sam, $this->organization)
            ->postJson("/api/v1/photo-checks/checks/{$check->getKey()}/angles/{$this->bedroom->getKey()}/shots")->json('data.id');
        $this->send($shot, $this->jpeg())->assertUnprocessable();
    }

    public function test_an_ai_that_cannot_look_never_passes_a_clean(): void
    {
        $this->ai->willSay(new AIProviderUnavailableException('Claude is at its request limit.'), FakePhotoAI::clean(0.3));
        $check = $this->start();

        $this->shoot($check, $this->kitchen)->assertJsonPath('data.status', PhotoShot::UNCHECKED)
            ->assertJsonPath('data.reason', 'Claude is at its request limit.')->assertJsonPath('data.can_recheck', true);
        $this->shoot($check, $this->bedroom)->assertJsonPath('data.status', PhotoShot::UNCHECKED);

        $this->assertSame(PhotoCheck::NEEDS_REVIEW, $check->refresh()->status);
        $this->assertTrue($this->task->fresh()->status->isOpen());
        $this->assertSame(1, $this->told($this->host, PhotoCheckNotifications::REVIEW));

        // Ask again, and it can.
        foreach ($check->shots()->get() as $shot) {
            $this->actingAsUser($this->sam, $this->organization)->postJson("/api/v1/photo-checks/shots/{$shot->getKey()}/recheck")
                ->assertOk()->assertJsonPath('data.status', PhotoShot::PASS);
        }

        $this->assertSame(TaskStatus::Completed, $this->task->fresh()->status);
    }

    public function test_without_a_vision_ai_the_check_waits_for_a_manager(): void
    {
        $this->app->forgetInstance(EchoAIProvider::class);
        $check = $this->start();
        $this->shoot($check, $this->kitchen)->assertJsonPath('data.status', PhotoShot::UNCHECKED);
        $this->shoot($check, $this->bedroom);
        $this->assertSame(PhotoCheck::NEEDS_REVIEW, $check->refresh()->status);

        // The supervisor may not wave it through; a manager may, with a reason.
        $this->actingAsUser($this->sam, $this->organization)
            ->postJson("/api/v1/photo-checks/checks/{$check->getKey()}/approve", ['reason' => 'Looks fine'])->assertForbidden();
        $this->actingAsUser($this->host, $this->organization)
            ->postJson("/api/v1/photo-checks/checks/{$check->getKey()}/approve", [])->assertUnprocessable();
        $this->actingAsUser($this->host, $this->organization)
            ->postJson("/api/v1/photo-checks/checks/{$check->getKey()}/approve", ['reason' => 'Looked at both photos, all fine'])
            ->assertOk()->assertJsonPath('data.status', PhotoCheck::APPROVED)->assertJsonPath('data.approved_by', 'Nora Vale');

        $this->assertSame(TaskStatus::Completed, $this->task->fresh()->status);
        $this->assertTrue(AuditLog::query()->where('action', 'photo_check.approved')->exists());
    }

    public function test_a_manager_can_wave_a_false_finding_through(): void
    {
        $this->ai->willSay(FakePhotoAI::found(['arrangement', 'One cushion missing', 'Put the cushion back']));
        $check = $this->start();
        $this->shoot($check, $this->kitchen);
        $this->shoot($check, $this->bedroom);
        $finding = PhotoFinding::query()->sole();

        $this->actingAsUser($this->sam, $this->organization)
            ->patchJson("/api/v1/photo-checks/findings/{$finding->getKey()}", ['status' => 'dismissed'])->assertForbidden();
        $this->actingAsUser($this->host, $this->organization)
            ->patchJson("/api/v1/photo-checks/findings/{$finding->getKey()}", ['status' => 'resolved'])->assertUnprocessable();
        $this->actingAsUser($this->host, $this->organization)
            ->patchJson("/api/v1/photo-checks/findings/{$finding->getKey()}", ['status' => 'dismissed'])->assertOk();

        $this->assertSame(PhotoCheck::PASSED, $check->refresh()->status);
        $this->assertSame(TaskStatus::Completed, $this->task->fresh()->status);
    }

    public function test_passed_photos_do_not_close_a_clean_with_its_checklist_open(): void
    {
        $this->checklist($this->task, [['label' => 'Empty the bins']]);
        $check = $this->start();
        $this->shoot($check, $this->kitchen);
        $this->shoot($check, $this->bedroom);

        $this->assertSame(PhotoCheck::PASSED, $check->refresh()->status);
        $this->assertTrue($this->task->fresh()->status->isOpen());
        $this->actingAsUser($this->sam, $this->organization)->getJson("/api/v1/photo-checks/checks/{$check->getKey()}")
            ->assertJsonPath('data.task.checklist_open.0', '"Empty the bins" has not been completed.');

        // The checklist done, nothing else stands in the way.
        app(TaskService::class)->completeChecklistItem($this->task->checklistItems()->sole(), 'passed');
        $this->assertSame([], app(TaskService::class)->completionBlockers($this->task));
    }

    public function test_an_apartment_with_no_clean_can_be_inspected_on_its_own(): void
    {
        $start = fn () => $this->actingAsUser($this->sam, $this->organization)
            ->postJson('/api/v1/photo-checks/checks', ['kind' => 'cleaning', 'property_id' => $this->property->getKey()])->assertOk();

        $response = $start()->assertJsonPath('data.task.kind', 'inspection');
        $this->assertSame($response->json('data.id'), $start()->json('data.id'), 'One under way is carried on.');

        $check = PhotoCheck::query()->findOrFail($response->json('data.id'));
        $this->shoot($check, $this->kitchen);
        $this->shoot($check, $this->bedroom);
        $this->assertSame(TaskStatus::Completed, Task::query()->findOrFail($check->task_id)->status);
        $this->assertTrue($this->task->fresh()->status->isOpen(), 'The clean itself still needs its own check.');
    }

    public function test_removing_the_last_angle_left_finishes_the_check(): void
    {
        $check = $this->start();
        $this->shoot($check, $this->kitchen);

        $this->actingAsUser($this->sam, $this->organization)->deleteJson("/api/v1/photo-checks/angles/{$this->bedroom->getKey()}")->assertForbidden();
        $this->actingAsUser($this->host, $this->organization)->deleteJson("/api/v1/photo-checks/angles/{$this->bedroom->getKey()}")->assertOk();

        $this->assertSame(PhotoCheck::PASSED, $check->refresh()->status);
        $this->assertSame(TaskStatus::Completed, $this->task->fresh()->status);
    }

    public function test_cleaners_other_organizations_and_people_without_the_property_are_kept_out(): void
    {
        $check = $this->start();
        $url = "/api/v1/photo-checks/checks/{$check->getKey()}";

        $this->actingAsUser($this->rita, $this->organization)->getJson($url)->assertForbidden();
        $this->actingAsUser($this->rita, $this->organization)->getJson('/api/v1/photo-checks/places')->assertForbidden();

        $other = $this->createOrganization();
        $stranger = $this->createUser($other, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->actingAsUser($stranger, $other)->getJson($url)->assertNotFound();
        $this->actingAsUser($stranger, $other)->getJson('/api/v1/photo-checks/places')->assertOk()->assertJsonCount(0, 'data');

        $this->actingForOrganization($this->organization);
        $elsewhere = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Elsewhere']);
        $limited = $this->createUser($this->organization, [RoleRegistry::SUPERVISOR]);
        $membership = $limited->memberships()->where('organization_id', $this->organization->getKey())->firstOrFail();
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($elsewhere->getKey());
        $this->actingAsUser($limited, $this->organization)->getJson($url)->assertForbidden();
        $this->actingAsUser($limited, $this->organization)->getJson('/api/v1/photo-checks/places')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Elsewhere');
        $this->actingAsUser($limited, $this->organization)
            ->postJson("{$url}/angles/{$this->kitchen->getKey()}/shots")->assertForbidden();
    }

    private function told(User $user, string $type): int
    {
        return Notification::query()->where('user_id', $user->getKey())->where('type', $type)->count();
    }
}
