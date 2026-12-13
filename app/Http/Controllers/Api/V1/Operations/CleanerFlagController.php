<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Operations;

use App\Domain\Operations\CleanerPortal\CleanerPerspectiveResolver;
use App\Domain\Operations\CleanerPortal\CleanerTurnoverPresenter;
use App\Domain\Operations\CleanerPortal\CleanerTurnovers;
use App\Domain\Operations\CleanerPortal\CleanerWork;
use App\Domain\Operations\CleanerPortal\MediaRules;
use App\Domain\Operations\CleanerPortal\SupplyCatalogue;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TurnoverReport;
use App\Domain\Operations\Models\TurnoverSupplyFlag;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * Low supplies and reports (an issue, damage, something left behind), from
 * the cleaner's phone. The host is told in Habitat; nothing reaches a guest.
 */
class CleanerFlagController extends Controller
{
    public function __construct(
        private readonly CleanerPerspectiveResolver $perspectives,
        private readonly CleanerTurnovers $turnovers,
        private readonly CleanerWork $work,
        private readonly CleanerTurnoverPresenter $presenter,
    ) {}

    public function flagSupply(Request $request, string $turnover): JsonResponse
    {
        $task = $this->task($turnover);
        $this->authorize('update', $task);

        $data = $request->validate([
            'item' => ['required', 'string', Rule::in(SupplyCatalogue::keys())],
            'note' => ['nullable', 'string', 'max:500', 'required_if:item,'.SupplyCatalogue::OTHER],
            'photo' => ['sometimes', 'nullable', ...MediaRules::image()],
        ], [
            'item.in' => 'Choose one of the supplies on the list, or Other with a note.',
            'note.required_if' => 'Say what is running low.',
        ]);

        $photo = $request->file('photo');
        $result = $this->work->flagSupply($task, $this->currentUser(), $data['item'], $data['note'] ?? null, $photo instanceof UploadedFile ? $photo : null);
        $flag = $result['flag']->fresh(['media']) ?? $result['flag'];

        return response()->json([
            'data' => $this->presenter->supplyFlag($flag, (string) $this->currentUser()->getKey(), $task->status->isOpen()),
            'already' => $result['already'],
        ], $result['already'] ? 200 : 201);
    }

    public function withdrawSupply(string $turnover, string $flag): JsonResponse
    {
        $task = $this->task($turnover);
        $this->authorize('update', $task);

        $found = TurnoverSupplyFlag::query()->where('task_id', $task->getKey())->whereKey($flag)->first();
        abort_if($found === null, 404, 'That supply flag is not on this turnover.');

        $found = $this->work->withdrawSupply($task, $this->currentUser(), $found);

        return response()->json([
            'data' => $this->presenter->supplyFlag($found->load('media'), (string) $this->currentUser()->getKey(), $task->status->isOpen()),
        ]);
    }

    public function report(Request $request, string $turnover): JsonResponse
    {
        $task = $this->task($turnover);
        $this->authorize('update', $task);

        $data = $request->validate([
            'kind' => ['required', 'string', Rule::in(TurnoverReport::KINDS)],
            'severity' => ['sometimes', 'nullable', 'string', Rule::in(TurnoverReport::SEVERITIES)],
            'summary' => ['required', 'string', 'max:280'],
            'details' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'client_key' => ['sometimes', 'nullable', 'string', 'max:64'],
            'media' => ['sometimes', 'array', 'max:6'],
            'media.*' => ['required', ...MediaRules::file()],
            'durations' => ['sometimes', 'array'],
            'durations.*' => ['nullable', 'integer', 'min:0', 'max:'.MediaRules::VIDEO_MAX_SECONDS],
        ], [
            'kind.in' => 'Choose an issue, damage or something left behind.',
            'summary.required' => 'Say in a line what you found.',
            'durations.*.max' => 'A video can be at most 10 minutes long.',
            'media.max' => 'Add at most 6 photos or videos to one report.',
        ]);

        $files = array_values(array_filter((array) $request->file('media', []), static fn (mixed $file): bool => $file instanceof UploadedFile));
        $durations = array_map('intval', array_filter((array) ($data['durations'] ?? []), static fn (mixed $value): bool => $value !== null));

        $result = $this->work->report(
            $task,
            $this->currentUser(),
            $data['kind'],
            $data['severity'] ?? null,
            $data['summary'],
            $data['details'] ?? null,
            $data['client_key'] ?? null,
            $files,
            $durations,
        );

        $report = $result['report']->fresh(['media']) ?? $result['report'];
        $task = $task->fresh() ?? $task;

        return response()->json([
            'data' => $this->presenter->report($report, (string) $this->currentUser()->getKey(), $task->status->isOpen()),
            'already' => $result['already'],
        ], $result['already'] ? 200 : 201);
    }

    private function task(string $turnover): Task
    {
        return $this->turnovers->find(
            $this->perspectives->resolve($this->currentUser(), $this->organization(), null),
            $turnover,
        );
    }
}
