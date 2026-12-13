<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\CleanerPortal;

use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\TaskChecklistItem;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Services\TaskService;
use App\Support\Storage\ByteRangeFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Operations\Concerns\BuildsCleanerPortal;
use Tests\TestCase;

/**
 * Photos and videos on a turnover: what a phone sends, checked by what the
 * file is rather than what it is called, kept within sizes a deploy can
 * take, and removable by whoever took them while the clean is open.
 */
class CleanerMediaTest extends TestCase
{
    use BuildsCleanerPortal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildPortal();
        $this->app->make(TaskService::class)->transitionTo($this->task, TaskStatus::InProgress);
    }

    public function test_a_photo_and_a_video_are_kept_with_their_type_stage_and_length(): void
    {
        $photo = $this->upload(['file' => $this->jpeg(), 'stage' => 'before'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'image')
            ->assertJsonPath('data.stage', 'before')
            ->assertJsonPath('data.mine', true)
            ->assertJsonPath('data.can_delete', true)
            ->json('data');

        $this->assertNotEmpty($photo['url']);

        $poster = UploadedFile::fake()->createWithContent('poster.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00".str_repeat("\x00", 64));

        $video = $this->upload(['file' => $this->mp4(), 'stage' => 'after', 'duration_seconds' => 95, 'poster' => $poster])
            ->assertCreated()
            ->assertJsonPath('data.type', 'video')
            ->assertJsonPath('data.duration_seconds', 95)
            ->assertJsonPath('data.mime_type', 'video/mp4')
            ->json('data');

        $this->assertNotNull($video['poster_url']);

        $stored = TaskPhoto::query()->findOrFail($video['id']);
        $this->assertSame(TaskPhoto::VIDEO, $stored->media_type);
        $this->assertNotNull($stored->poster_path);
        Storage::disk($stored->disk)->assertExists([$stored->path, $stored->poster_path]);
    }

    public function test_a_file_is_judged_by_its_contents_not_its_name(): void
    {
        $disguised = UploadedFile::fake()->createWithContent('kitchen.jpg', "<?php echo 'not a photo';");

        $this->upload(['file' => $disguised, 'stage' => 'after'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $pdf = UploadedFile::fake()->createWithContent('walkthrough.mp4', "%PDF-1.4\n".str_repeat('x', 200));

        $this->upload(['file' => $pdf, 'stage' => 'after'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $this->assertSame(0, TaskPhoto::query()->count());
    }

    public function test_sizes_and_lengths_are_capped(): void
    {
        $this->upload(['file' => $this->jpeg('huge.jpg', 12 * 1024 + 1), 'stage' => 'after'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file' => 'A photo can be at most 12 MB.']);

        $this->upload(['file' => $this->mp4('long.mp4'), 'stage' => 'after', 'duration_seconds' => 601])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['duration_seconds' => 'A video can be at most 10 minutes long.']);

        $this->assertSame(0, TaskPhoto::query()->count());
    }

    public function test_an_unknown_stage_or_another_tasks_item_is_refused(): void
    {
        $this->upload(['file' => $this->jpeg(), 'stage' => 'selfie'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stage');

        $other = $this->cleanFor($this->omar, $this->localDate($this->property, 1));
        $this->checklist($other, [['label' => 'Somebody else’s item', 'proof' => 'photo']]);
        $item = TaskChecklistItem::query()->where('task_id', $other->getKey())->sole();

        $this->upload(['file' => $this->jpeg(), 'stage' => 'after', 'checklist_item_id' => $item->getKey()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('checklist_item_id');
    }

    public function test_a_retried_upload_is_not_kept_twice(): void
    {
        $first = $this->upload(['file' => $this->jpeg(), 'stage' => 'after', 'client_key' => 'tap-1'])->assertCreated()->json('data.id');
        $again = $this->upload(['file' => $this->jpeg(), 'stage' => 'after', 'client_key' => 'tap-1'])->assertOk()->json('data.id');

        $this->assertSame($first, $again);
        $this->assertSame(1, TaskPhoto::query()->count());
    }

    public function test_own_media_can_be_removed_or_replaced_while_the_clean_is_open(): void
    {
        $id = $this->upload(['file' => $this->jpeg(), 'stage' => 'after'])->json('data.id');
        $path = TaskPhoto::query()->findOrFail($id)->path;

        $replacement = $this->upload(['file' => $this->jpeg('better.jpg'), 'stage' => 'after', 'replaces' => $id])
            ->assertCreated()
            ->json('data.id');

        $this->assertNull(TaskPhoto::query()->find($id));
        Storage::disk('local')->assertMissing($path);

        $this->actingAsUser($this->rita, $this->organization)
            ->deleteJson($this->portal($this->rita, '/'.$this->task->getKey().'/media/'.$replacement))
            ->assertOk();

        $this->assertSame(0, TaskPhoto::query()->count());
    }

    public function test_somebody_elses_media_or_a_finished_cleans_media_stays(): void
    {
        $theirs = TaskPhoto::query()->create([
            'organization_id' => $this->organization->getKey(),
            'task_id' => $this->task->getKey(),
            'disk' => 'local',
            'path' => 'organizations/x/tasks/y/coordinator.jpg',
            'mime_type' => 'image/jpeg',
            'stage' => 'before',
            'uploaded_by_id' => $this->host->getKey(),
        ]);

        $this->actingAsUser($this->rita, $this->organization)
            ->deleteJson($this->portal($this->rita, '/'.$this->task->getKey().'/media/'.$theirs->getKey()))
            ->assertForbidden();

        $mine = $this->upload(['file' => $this->jpeg(), 'stage' => 'after'])->json('data.id');
        $this->actingAsUser($this->rita, $this->organization)
            ->post($this->portal($this->rita, '/'.$this->task->getKey().'/ready'), [], ['Accept' => 'application/json'])
            ->assertOk();

        $this->actingAsUser($this->rita, $this->organization)
            ->deleteJson($this->portal($this->rita, '/'.$this->task->getKey().'/media/'.$mine))
            ->assertStatus(409);

        $this->upload(['file' => $this->jpeg(), 'stage' => 'after'])->assertStatus(409);

        $this->assertNotNull(TaskPhoto::query()->find($mine));
    }

    public function test_proof_on_a_ticked_item_is_replaced_not_removed(): void
    {
        $this->checklist($this->task, [['label' => 'Photo of the kitchen', 'proof' => 'photo']]);
        $item = TaskChecklistItem::query()->sole();

        $id = $this->upload(['file' => $this->jpeg(), 'stage' => 'after', 'checklist_item_id' => $item->getKey()])->json('data.id');
        $this->actingAsUser($this->rita, $this->organization)
            ->patchJson($this->portal($this->rita, '/'.$this->task->getKey().'/checklist/'.$item->getKey()), ['status' => 'passed'])
            ->assertOk();

        $this->actingAsUser($this->rita, $this->organization)
            ->deleteJson($this->portal($this->rita, '/'.$this->task->getKey().'/media/'.$id))
            ->assertStatus(409)
            ->assertJsonFragment(['message' => 'This is the proof for "Photo of the kitchen", which is ticked. Replace it, or untick the item first.']);

        $this->upload(['file' => $this->jpeg('again.jpg'), 'stage' => 'after', 'checklist_item_id' => $item->getKey(), 'replaces' => $id])
            ->assertCreated();

        $this->assertSame(1, TaskPhoto::query()->where('checklist_item_id', $item->getKey())->count());
    }

    public function test_the_task_photo_route_streams_a_video_with_its_type_and_answers_byte_ranges(): void
    {
        $id = $this->upload(['file' => $this->mp4('walk.mp4', 8), 'stage' => 'after'])->json('data.id');
        $media = TaskPhoto::query()->findOrFail($id);
        $size = Storage::disk($media->disk)->size($media->path);

        $whole = $this->actingAsUser($this->rita, $this->organization)
            ->get('/api/v1/task-photos/'.$id)
            ->assertOk();
        $this->assertSame('video/mp4', $whole->headers->get('Content-Type'));
        $this->assertSame('bytes', $whole->headers->get('Accept-Ranges'));

        $part = $this->actingAsUser($this->rita, $this->organization)
            ->get('/api/v1/task-photos/'.$id, ['Range' => 'bytes=0-15'])
            ->assertStatus(206);
        $this->assertSame('bytes 0-15/'.$size, $part->headers->get('Content-Range'));
        $this->assertSame('16', $part->headers->get('Content-Length'));
        $this->assertSame('video/mp4', $part->headers->get('Content-Type'));

        // Another cleaner may not read it.
        $this->actingAsUser($this->omar, $this->organization)
            ->get('/api/v1/task-photos/'.$id)
            ->assertForbidden();
    }

    public function test_a_signed_link_on_the_servers_own_disk_answers_byte_ranges_too(): void
    {
        // The real disk, set up the way the application boots it (the test
        // case fakes it).
        Storage::forgetDisk('local');
        ByteRangeFiles::serveLocalDisks();
        $disk = Storage::disk('local');
        $path = 'cleaner-portal-range-test/'.uniqid().'.mp4';
        $disk->put($path, "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom".str_repeat("\x00", 4000));

        try {
            $url = $disk->temporaryUrl($path, now()->addMinutes(5));

            $response = $this->get($url, ['Range' => 'bytes=4-11'])->assertStatus(206);

            $this->assertSame('ftypmp42', $response->streamedContent());
            $this->assertSame('video/mp4', $response->headers->get('Content-Type'));
        } finally {
            $disk->deleteDirectory('cleaner-portal-range-test');
        }
    }

    private function upload(array $fields): TestResponse
    {
        return $this->actingAsUser($this->rita, $this->organization)
            ->post($this->portal($this->rita, '/'.$this->task->getKey().'/media'), $fields, ['Accept' => 'application/json']);
    }
}
