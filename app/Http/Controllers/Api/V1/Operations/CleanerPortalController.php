<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Operations;

use App\Domain\Operations\CleanerPortal\CleanerPerspective;
use App\Domain\Operations\CleanerPortal\CleanerPerspectiveResolver;
use App\Domain\Operations\CleanerPortal\CleanerTurnoverPresenter;
use App\Domain\Operations\CleanerPortal\CleanerTurnovers;
use App\Domain\Operations\CleanerPortal\CleanerWork;
use App\Domain\Operations\CleanerPortal\MediaRules;
use App\Domain\Operations\Exceptions\UnitCannotBeMarkedReady;
use App\Domain\Operations\Models\TaskChecklistItem;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Services\UnitReadiness;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The cleaner portal: my turnovers, one turnover, and moving it along.
 *
 * Who is answered is decided once per request by
 * {@see CleanerPerspectiveResolver} (the caller, or the cleaner a host is
 * previewing); which turnovers they reach, by {@see CleanerTurnovers}. The
 * task policy still authorizes every change on top.
 */
class CleanerPortalController extends Controller
{
    public function __construct(
        private readonly CleanerPerspectiveResolver $perspectives,
        private readonly CleanerTurnovers $turnovers,
        private readonly CleanerWork $work,
        private readonly UnitReadiness $readiness,
        private readonly CleanerTurnoverPresenter $presenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'view_as' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);

        // Whichever end is missing is filled in first, so the order and the
        // cap hold however the window is asked for.
        [$from, $to] = $this->turnovers->window($this->organization(), $data['from'] ?? null, $data['to'] ?? null);

        if ($to < $from) {
            throw ValidationException::withMessages(['to' => 'The last day must be on or after the first day.']);
        }

        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > CleanerTurnovers::MAX_DAYS) {
            throw ValidationException::withMessages([
                'to' => sprintf('Ask for at most %d days at a time.', CleanerTurnovers::MAX_DAYS),
            ]);
        }

        return response()->json($this->turnovers->list($this->perspective($request), $this->organization(), $from, $to));
    }

    public function show(Request $request, string $turnover): JsonResponse
    {
        return response()->json($this->turnovers->detail($this->perspective($request), $this->organization(), $turnover));
    }

    /** Accept or Start. Safe to tap twice. */
    public function transition(Request $request, string $turnover, string $action): JsonResponse
    {
        $who = $this->perspective($request);
        $task = $this->turnovers->find($who, $turnover);
        $this->authorize('update', $task);

        $result = $action === 'accept'
            ? $this->work->accept($task, $this->currentUser())
            : $this->work->start($task, $this->currentUser());

        return response()->json([
            'data' => $this->turnovers->item($who, $result['task']),
            'already' => $result['already'],
        ]);
    }

    /**
     * Mark unit ready: the clean completed, with at least one photo or video
     * of the finished unit, sent now or uploaded during the clean.
     */
    public function ready(Request $request, string $turnover): JsonResponse
    {
        $who = $this->perspective($request);
        $task = $this->turnovers->find($who, $turnover);
        $this->authorize('complete', $task);

        $data = $request->validate([
            'photos' => ['sometimes', 'array', 'max:12'],
            'photos.*' => ['required', ...MediaRules::file()],
            'durations' => ['sometimes', 'array'],
            'durations.*' => ['nullable', 'integer', 'min:0', 'max:'.MediaRules::VIDEO_MAX_SECONDS],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'checklist' => ['sometimes', 'array', 'max:200'],
            'checklist.*' => ['required', 'string', 'max:64'],
            'checklist_photos' => ['sometimes', 'array', 'max:50'],
            'checklist_photos.*' => MediaRules::file(),
        ], [
            'durations.*.max' => 'A video can be at most 10 minutes long.',
        ]);

        $files = array_values(array_filter((array) $request->file('photos', []), static fn (mixed $file): bool => $file instanceof UploadedFile));

        $onFile = TaskPhoto::query()
            ->where('task_id', $task->getKey())
            ->whereIn('stage', ['ready', 'after'])
            ->whereNull('turnover_report_id')
            ->whereNull('supply_flag_id')
            ->selectRaw('media_type, count(*) as aggregate')
            ->groupBy('media_type')
            ->pluck('aggregate', 'media_type');

        $proof = ['image' => (int) ($onFile[TaskPhoto::IMAGE] ?? 0), 'video' => (int) ($onFile[TaskPhoto::VIDEO] ?? 0)];

        if (UnitReadiness::readyInfo($task) === null && $files === [] && array_sum($proof) === 0) {
            throw ValidationException::withMessages([
                'photos' => 'Add at least one photo or video of the finished unit before marking it ready.',
            ]);
        }

        /** @var array<string, UploadedFile> $itemFiles */
        $itemFiles = array_filter((array) $request->file('checklist_photos', []), static fn (mixed $file): bool => $file instanceof UploadedFile);

        try {
            $result = $this->readiness->markReady(
                $task,
                $this->currentUser(),
                $files,
                $data['note'] ?? null,
                array_values($data['checklist'] ?? []),
                $itemFiles,
                $proof,
                'ready',
                array_map('intval', array_filter((array) ($data['durations'] ?? []), static fn (mixed $value): bool => $value !== null)),
            );
        } catch (UnitCannotBeMarkedReady $refusal) {
            return response()->json([
                'message' => $refusal->getMessage(),
                'reason' => $refusal->reason,
                'blockers' => $refusal->blockers,
            ], 422);
        }

        return response()->json([
            'data' => $this->turnovers->item($who, $result['task']),
            'already_ready' => $result['already_ready'],
        ]);
    }

    /** One checklist item, saved as it is tapped. */
    public function checklist(Request $request, string $turnover, string $item): JsonResponse
    {
        $who = $this->perspective($request);
        $task = $this->turnovers->find($who, $turnover);
        $this->authorize('update', $task);

        $line = TaskChecklistItem::query()->where('task_id', $task->getKey())->whereKey($item)->first();
        abort_if($line === null, 404, 'That checklist item is not on this turnover.');

        $data = $request->validate([
            'status' => ['required', Rule::in([TaskChecklistItem::PENDING, TaskChecklistItem::PASSED, TaskChecklistItem::FAILED])],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'severity' => ['sometimes', 'nullable', Rule::in(['minor', 'moderate', 'major', 'critical'])],
        ]);

        $line = $this->work->checklist($task, $line, $data['status'], $data['note'] ?? null, $data['severity'] ?? null);
        $task = $task->fresh(['checklistItems']) ?? $task;
        $mine = $who->cleaner?->getKey();

        return response()->json([
            'data' => $this->presenter->item($line, $line->photos()->orderBy('created_at')->get()->all(), $mine, $task->status->isOpen()),
            'checklist' => [
                'done' => $task->checklistItems->filter(fn (TaskChecklistItem $each): bool => $each->isDone())->count(),
                'total' => $task->checklistItems->count(),
            ],
        ]);
    }

    private function perspective(Request $request): CleanerPerspective
    {
        $viewAs = $request->query('view_as');

        return $this->perspectives->resolve($this->currentUser(), $this->organization(), is_string($viewAs) ? $viewAs : null);
    }
}
