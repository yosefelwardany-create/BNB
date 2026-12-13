<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\CleanerPortal;

use App\Domain\Notifications\Models\Notification;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\TaskChecklistItem;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Operations\Concerns\BuildsCleanerPortal;
use Tests\TestCase;

/**
 * Accept, start, tick the checklist, mark the unit ready: each through the
 * task service, each safe to tap twice, and the host told in Habitat. No
 * guest hears about any of it.
 */
class CleanerLifecycleTest extends TestCase
{
    use BuildsCleanerPortal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildPortal();
    }

    public function test_accepting_is_recorded_once_and_the_host_is_told(): void
    {
        $url = $this->portal($this->rita, '/'.$this->task->getKey().'/accept');

        $this->actingAsUser($this->rita, $this->organization)->postJson($url)
            ->assertOk()
            ->assertJsonPath('already', false)
            ->assertJsonPath('data.state', 'accepted')
            ->assertJsonPath('data.state_label', 'Accepted');

        $this->actingAsUser($this->rita, $this->organization)->postJson($url)
            ->assertOk()
            ->assertJsonPath('already', true)
            ->assertJsonPath('data.state', 'accepted');

        $this->assertSame(TaskStatus::Accepted, $this->task->fresh()->status);
        $this->assertNotNull($this->task->fresh()->accepted_at);

        $told = Notification::query()->where('type', 'task.accepted')->get();
        $this->assertSame([$this->host->getKey()], $told->pluck('user_id')->all());
        $this->assertSame('Clean accepted: Alfama Loft · by Rita Moss', $told->first()->title);
        $this->assertSame('/turnovers?task='.$this->task->getKey(), $told->first()->url);
    }

    public function test_starting_runs_the_timer_and_finishing_records_the_minutes(): void
    {
        $this->actingAsUser($this->rita, $this->organization)
            ->postJson($this->portal($this->rita, '/'.$this->task->getKey().'/start'))
            ->assertOk()
            ->assertJsonPath('data.state', 'in_progress')
            ->assertJsonPath('data.timer.started_at', now()->toIso8601String());

        $this->assertSame(1, Notification::query()->where('type', 'task.started')->where('user_id', $this->host->getKey())->count());

        // A second tap changes nothing and tells nobody again.
        $this->actingAsUser($this->rita, $this->organization)
            ->postJson($this->portal($this->rita, '/'.$this->task->getKey().'/start'))
            ->assertOk()
            ->assertJsonPath('already', true);
        $this->assertSame(1, Notification::query()->where('type', 'task.started')->count());

        $this->travel(95)->minutes();

        $this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita))
            ->assertJsonPath('data.0.timer.elapsed_minutes', 95);

        $this->actingAsUser($this->rita, $this->organization)
            ->post($this->portal($this->rita, '/'.$this->task->getKey().'/ready'), ['photos' => [$this->jpeg()]], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('already_ready', false)
            ->assertJsonPath('data.state', 'ready')
            ->assertJsonPath('data.timer.elapsed_minutes', 95);

        $this->assertSame(95, (int) $this->task->fresh()->actual_minutes);
    }

    public function test_a_video_alone_is_proof_enough_and_is_kept_as_a_video(): void
    {
        $this->start();

        $this->actingAsUser($this->rita, $this->organization)
            ->post($this->portal($this->rita, '/'.$this->task->getKey().'/ready'), [
                'photos' => [$this->mp4()],
                'durations' => [0 => 42],
                'note' => 'Spare towels in the hall cupboard.',
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.ready.videos', 1)
            ->assertJsonPath('data.ready.photos', 0);

        $media = TaskPhoto::query()->where('task_id', $this->task->getKey())->sole();
        $this->assertSame(TaskPhoto::VIDEO, $media->media_type);
        $this->assertSame('video/mp4', $media->mime_type);
        $this->assertSame(42, $media->duration_seconds);
        $this->assertSame('ready', $media->stage);

        $told = Notification::query()->where('type', 'task.unit_ready')->where('user_id', $this->host->getKey())->sole();
        $this->assertSame('Unit ready: Alfama Loft · by Rita Moss · 1 video', $told->title);
    }

    public function test_media_uploaded_during_the_clean_counts_as_proof(): void
    {
        $this->start();

        $this->actingAsUser($this->rita, $this->organization)
            ->post($this->portal($this->rita, '/'.$this->task->getKey().'/media'), ['file' => $this->jpeg(), 'stage' => 'after'], ['Accept' => 'application/json'])
            ->assertCreated();

        $this->actingAsUser($this->rita, $this->organization)
            ->post($this->portal($this->rita, '/'.$this->task->getKey().'/ready'), [], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.ready.photos', 1);
    }

    public function test_without_any_proof_the_unit_is_not_marked_ready(): void
    {
        $this->start();

        // A before photo is not proof the unit is ready.
        $this->actingAsUser($this->rita, $this->organization)
            ->post($this->portal($this->rita, '/'.$this->task->getKey().'/media'), ['file' => $this->jpeg(), 'stage' => 'before'], ['Accept' => 'application/json'])
            ->assertCreated();

        $this->actingAsUser($this->rita, $this->organization)
            ->post($this->portal($this->rita, '/'.$this->task->getKey().'/ready'), [], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('photos');

        $this->assertSame(TaskStatus::InProgress, $this->task->fresh()->status);
    }

    public function test_items_that_ask_for_proof_block_finishing_and_are_named(): void
    {
        $this->checklist($this->task, [
            ['label' => 'Strip the beds', 'section' => 'Bedroom'],
            ['label' => 'Walkthrough video', 'section' => 'Final check', 'proof' => 'video'],
        ]);
        $this->start();

        $this->tick('Strip the beds')->assertOk();

        $this->actingAsUser($this->rita, $this->organization)
            ->post($this->portal($this->rita, '/'.$this->task->getKey().'/ready'), ['photos' => [$this->jpeg()]], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('reason', 'checklist')
            ->assertJsonPath('blockers', ['"Walkthrough video" has not been completed.']);

        $this->assertSame(0, TaskPhoto::query()->count());
        $this->assertSame(TaskStatus::InProgress, $this->task->fresh()->status);
    }

    public function test_an_item_asking_for_proof_cannot_be_passed_without_it(): void
    {
        $this->checklist($this->task, [
            ['label' => 'Photo of the kitchen', 'section' => 'Kitchen', 'proof' => 'photo'],
            ['label' => 'Walkthrough video', 'section' => 'Final check', 'proof' => 'video'],
        ]);
        $this->start();

        $this->tick('Photo of the kitchen')
            ->assertUnprocessable()
            ->assertJsonPath('reason', 'proof')
            ->assertJsonFragment(['message' => 'Add a photo to "Photo of the kitchen" before ticking it.']);

        $item = TaskChecklistItem::query()->where('label', 'Walkthrough video')->sole();

        // A photo is not the video the item asks for.
        $this->actingAsUser($this->rita, $this->organization)
            ->post($this->portal($this->rita, '/'.$this->task->getKey().'/media'), ['file' => $this->jpeg(), 'stage' => 'after', 'checklist_item_id' => $item->getKey()], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->tick('Walkthrough video')->assertUnprocessable()->assertJsonPath('reason', 'proof');

        $this->actingAsUser($this->rita, $this->organization)
            ->post($this->portal($this->rita, '/'.$this->task->getKey().'/media'), ['file' => $this->mov(), 'stage' => 'after', 'checklist_item_id' => $item->getKey(), 'duration_seconds' => 70], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'video');

        $this->tick('Walkthrough video')
            ->assertOk()
            ->assertJsonPath('data.status', 'passed')
            ->assertJsonPath('data.proof_met', true)
            ->assertJsonPath('checklist', ['done' => 1, 'total' => 2]);
    }

    public function test_ticking_is_saved_as_tapped_and_can_be_undone_or_failed_with_a_note(): void
    {
        $this->checklist($this->task, [['label' => 'Strip the beds', 'section' => 'Bedroom']]);
        $this->start();

        $this->tick('Strip the beds')->assertOk()->assertJsonPath('data.status', 'passed')->assertJsonPath('checklist.done', 1);
        // A double tap is the same answer.
        $this->tick('Strip the beds')->assertOk()->assertJsonPath('checklist.done', 1);
        $this->tick('Strip the beds', 'pending')->assertOk()->assertJsonPath('checklist.done', 0);
        $this->tick('Strip the beds', 'failed', 'Duvet cover torn')->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.note', 'Duvet cover torn');

        $item = TaskChecklistItem::query()->sole();
        $this->assertSame('failed', $item->status);
        $this->assertSame($this->rita->getKey(), $item->completed_by_id);
    }

    public function test_the_checklist_waits_for_the_clean_to_start(): void
    {
        $this->checklist($this->task, [['label' => 'Strip the beds']]);

        $this->tick('Strip the beds')
            ->assertStatus(409)
            ->assertJsonFragment(['message' => 'Tap Start before ticking the checklist: it starts the timer.']);
    }

    public function test_a_finished_clean_is_answered_with_what_was_recorded(): void
    {
        $this->start();
        $ready = $this->portal($this->rita, '/'.$this->task->getKey().'/ready');

        $this->actingAsUser($this->rita, $this->organization)->post($ready, ['photos' => [$this->jpeg()]], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('already_ready', false);
        $this->actingAsUser($this->rita, $this->organization)->post($ready, ['photos' => [$this->jpeg(), $this->jpeg('b.jpg')]], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('already_ready', true)->assertJsonPath('data.ready.photos', 1);

        $this->assertSame(1, TaskPhoto::query()->count());
        $this->assertSame(1, Notification::query()->where('type', 'task.unit_ready')->count());

        // Accepting or starting a finished clean changes nothing either.
        $this->actingAsUser($this->rita, $this->organization)
            ->postJson($this->portal($this->rita, '/'.$this->task->getKey().'/accept'))
            ->assertOk()->assertJsonPath('already', true)->assertJsonPath('data.state', 'ready');
    }

    public function test_a_blocked_or_cancelled_clean_says_why_it_cannot_start(): void
    {
        $tasks = $this->app->make(TaskService::class);
        $tasks->transitionTo($this->task, TaskStatus::Blocked, 'No key at the lockbox');

        $this->actingAsUser($this->rita, $this->organization)
            ->postJson($this->portal($this->rita, '/'.$this->task->getKey().'/start'))
            ->assertStatus(409)
            ->assertJsonFragment(['message' => 'This clean is on hold: No key at the lockbox. Your coordinator has to release it first.']);

        $tasks->transitionTo($this->task->fresh(), TaskStatus::Cancelled, 'Booking cancelled');

        $this->actingAsUser($this->rita, $this->organization)
            ->postJson($this->portal($this->rita, '/'.$this->task->getKey().'/accept'))
            ->assertStatus(409)
            ->assertJsonFragment(['message' => 'This clean was cancelled. There is nothing to do.']);
    }

    public function test_another_cleaners_clean_cannot_be_touched(): void
    {
        $this->actingAsUser($this->omar, $this->organization)
            ->postJson($this->portal($this->omar, '/'.$this->task->getKey().'/start'))
            ->assertNotFound();

        $this->assertSame(TaskStatus::Assigned, $this->task->fresh()->status);
    }

    public function test_nothing_reaches_a_guest(): void
    {
        $this->start();
        $this->actingAsUser($this->rita, $this->organization)
            ->post($this->portal($this->rita, '/'.$this->task->getKey().'/ready'), ['photos' => [$this->jpeg()]], ['Accept' => 'application/json'])
            ->assertOk();

        $this->assertDatabaseCount('messages', 0);
        Http::assertNothingSent();
    }

    private function start(): void
    {
        $this->actingAsUser($this->rita, $this->organization)
            ->postJson($this->portal($this->rita, '/'.$this->task->getKey().'/start'))
            ->assertOk();
    }

    private function tick(string $label, string $status = 'passed', ?string $note = null): TestResponse
    {
        $item = TaskChecklistItem::query()->where('task_id', $this->task->getKey())->where('label', $label)->sole();

        return $this->actingAsUser($this->rita, $this->organization)
            ->patchJson($this->portal($this->rita, '/'.$this->task->getKey().'/checklist/'.$item->getKey()), array_filter([
                'status' => $status,
                'note' => $note,
            ]));
    }
}
