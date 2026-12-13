<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Operations;

use App\Domain\Operations\CleanerPortal\CleanerPerspectiveResolver;
use App\Domain\Operations\CleanerPortal\CleanerTurnoverPresenter;
use App\Domain\Operations\CleanerPortal\CleanerTurnovers;
use App\Domain\Operations\CleanerPortal\CleanerWork;
use App\Domain\Operations\CleanerPortal\MediaRules;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskChecklistItem;
use App\Domain\Operations\Models\TaskPhoto;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * Photos and videos a cleaner takes during a turnover: on the turnover, or as
 * the proof for one checklist item. Kept on the task's media (`task_photos`)
 * through {@see TaskPhotoStorage}, and served by the task photo route.
 */
class CleanerMediaController extends Controller
{
    public function __construct(
        private readonly CleanerPerspectiveResolver $perspectives,
        private readonly CleanerTurnovers $turnovers,
        private readonly CleanerWork $work,
        private readonly CleanerTurnoverPresenter $presenter,
    ) {}

    public function store(Request $request, string $turnover): JsonResponse
    {
        $task = $this->task($turnover);
        $this->authorize('update', $task);

        $data = $request->validate([
            'file' => ['required', ...MediaRules::file()],
            'stage' => ['required', 'string', Rule::in(MediaRules::STAGES)],
            'checklist_item_id' => ['sometimes', 'nullable', 'string', 'max:64', Rule::exists('task_checklist_items', 'id')->where('task_id', $task->getKey())],
            'duration_seconds' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.MediaRules::VIDEO_MAX_SECONDS],
            'poster' => ['sometimes', 'nullable', ...MediaRules::image()],
            'caption' => ['sometimes', 'nullable', 'string', 'max:255'],
            'replaces' => ['sometimes', 'nullable', 'string', 'max:64'],
            'client_key' => ['sometimes', 'nullable', 'string', 'max:64'],
        ], [
            'duration_seconds.max' => 'A video can be at most 10 minutes long.',
            'checklist_item_id.exists' => 'That checklist item is not on this turnover.',
            'stage.in' => 'Choose where this belongs: before, after, damage, issue, supplies, left behind or ready.',
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');
        $poster = $request->file('poster');
        $item = isset($data['checklist_item_id']) ? TaskChecklistItem::query()->findOrFail($data['checklist_item_id']) : null;

        $result = $this->work->addMedia(
            $task,
            $this->currentUser(),
            $file,
            $data['stage'],
            $item,
            isset($data['duration_seconds']) ? (int) $data['duration_seconds'] : null,
            $poster instanceof UploadedFile ? $poster : null,
            $data['caption'] ?? null,
            $data['replaces'] ?? null,
            $data['client_key'] ?? null,
        );

        return response()->json([
            'data' => $this->presenter->media($result['media'], (string) $this->currentUser()->getKey(), true),
            'checklist' => $this->progress($task),
        ], $result['created'] ? 201 : 200);
    }

    public function destroy(string $turnover, string $media): JsonResponse
    {
        $task = $this->task($turnover);
        $this->authorize('update', $task);

        $photo = TaskPhoto::query()->where('task_id', $task->getKey())->whereKey($media)->first();
        abort_if($photo === null, 404, 'That photo or video is not on this turnover.');

        $this->work->removeMedia($task, $this->currentUser(), $photo);

        return response()->json(['deleted' => true, 'checklist' => $this->progress($task)]);
    }

    private function task(string $turnover): Task
    {
        return $this->turnovers->find(
            $this->perspectives->resolve($this->currentUser(), $this->organization(), null),
            $turnover,
        );
    }

    /** @return array{done: int, total: int} */
    private function progress(Task $task): array
    {
        $items = $task->checklistItems()->get(['id', 'status']);

        return [
            'done' => $items->filter(fn (TaskChecklistItem $item): bool => $item->isDone())->count(),
            'total' => $items->count(),
        ];
    }
}
