<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Operations;

use App\Domain\Operations\Exceptions\UnitCannotBeMarkedReady;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Services\TodayTurnovers;
use App\Domain\Operations\Services\UnitReadiness;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * Today's turnovers, as a cleaner's phone shows them, and "Mark unit ready".
 *
 * The permission middleware is the coarse gate; which turnovers somebody sees
 * and which clean they may complete is the task policy's business, applied in
 * {@see TodayTurnovers} as a query and here with `authorize`.
 */
class TurnoverController extends Controller
{
    /** What a phone's camera produces, HEIC included. */
    private const PHOTO = ['file', 'mimes:jpg,jpeg,png,webp,gif,heic,heif', 'max:12288'];

    public function __construct(
        private readonly TodayTurnovers $turnovers,
        private readonly UnitReadiness $readiness,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Task::class);

        $data = $request->validate([
            // A calendar date, the same everywhere; without one, each
            // property's own today moved by `offset` days.
            'date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'offset' => ['sometimes', 'nullable', 'integer', 'between:-7,7'],
        ]);

        return response()->json($this->turnovers->list(
            $this->currentUser(),
            $this->organization(),
            $data['date'] ?? null,
            (int) ($data['offset'] ?? 0),
        ));
    }

    public function ready(Request $request, Task $task): JsonResponse
    {
        $this->authorize('complete', $task);

        $data = $request->validate([
            'photos' => ['required', 'array', 'min:1', 'max:12'],
            'photos.*' => ['required', ...self::PHOTO],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'checklist' => ['sometimes', 'array', 'max:200'],
            'checklist.*' => ['required', 'string', 'max:64'],
            'checklist_photos' => ['sometimes', 'array', 'max:50'],
            'checklist_photos.*' => self::PHOTO,
        ], [
            'photos.required' => 'Add at least one photo of the unit before marking it ready.',
            'photos.min' => 'Add at least one photo of the unit before marking it ready.',
        ]);

        /** @var array<string, UploadedFile> $itemPhotos */
        $itemPhotos = array_filter(
            (array) $request->file('checklist_photos', []),
            static fn (mixed $file): bool => $file instanceof UploadedFile,
        );

        try {
            $result = $this->readiness->markReady(
                $task,
                $this->currentUser(),
                array_values(array_filter((array) $request->file('photos', []), static fn (mixed $file): bool => $file instanceof UploadedFile)),
                $data['note'] ?? null,
                array_values($data['checklist'] ?? []),
                $itemPhotos,
            );
        } catch (UnitCannotBeMarkedReady $refusal) {
            return response()->json([
                'message' => $refusal->getMessage(),
                'reason' => $refusal->reason,
                'blockers' => $refusal->blockers,
            ], 422);
        }

        return response()->json([
            'data' => $this->readiness->describe($result['task']),
            'already_ready' => $result['already_ready'],
        ]);
    }
}
