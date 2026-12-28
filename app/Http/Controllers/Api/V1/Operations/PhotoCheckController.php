<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Operations;

use App\Domain\Operations\Models\PhotoAngle;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\PhotoFinding;
use App\Domain\Operations\Models\PhotoShot;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\PhotoChecks\PhotoCheckPresenter;
use App\Domain\Operations\PhotoChecks\PhotoChecks;
use App\Domain\Operations\PhotoChecks\PhotoDamage;
use App\Domain\Operations\PhotoChecks\PhotoStandards;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Photo checks: taken in the supervisor app, watched and decided in the web
 * admin.
 */
class PhotoCheckController extends Controller
{
    /** What the app's own camera produces. */
    public const PHOTO = ['photo' => ['required', 'file', 'mimes:jpg,jpeg', 'max:20480']];

    public function __construct(
        private readonly PhotoChecks $checks,
        private readonly PhotoCheckPresenter $present,
        private readonly AccessControl $access,
    ) {}

    /** The checks of one apartment, newest first. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'property_id' => ['nullable', 'string', 'max:26'],
            'unit_id' => ['nullable', 'string', 'max:26'],
            'task_id' => ['nullable', 'string', 'max:26'],
        ]);

        $allowed = $this->access->restrictedPropertyIds($this->currentUser());

        $page = PhotoCheck::query()
            ->when($allowed !== null, fn ($query) => $query->whereIn('property_id', $allowed))
            ->when($data['property_id'] ?? null, fn ($query, $id) => $query->where('property_id', $id))
            ->when($data['unit_id'] ?? null, fn ($query, $id) => $query->where('unit_id', $id))
            ->when($data['task_id'] ?? null, fn ($query, $id) => $query->where('task_id', $id))
            ->orderByDesc('id')
            ->paginate($this->perPage());

        return response()->json([
            'data' => $page->getCollection()->map(fn (PhotoCheck $check): array => $this->present->summary($check))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Check a clean, or an apartment that has none to check. */
    public function start(Request $request, PhotoStandards $standards): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(PhotoCheck::KINDS)],
            'task_id' => ['required_without:property_id', 'nullable', 'string', 'max:26'],
            'property_id' => ['required_without:task_id', 'nullable', 'string', 'max:26'],
            'unit_id' => ['nullable', 'string', 'max:26'],
        ]);

        if (isset($data['task_id'])) {
            $task = Task::query()->findOrFail($data['task_id']);
            $this->reach($task->property_id);
            $check = $this->checks->start($task, $data['kind'], $this->currentUser());
        } else {
            $property = Property::query()->findOrFail($data['property_id']);
            $this->reach($property->getKey());
            $check = $this->checks->startInspection($standards->for($property, $data['unit_id'] ?? null), $data['kind'], $this->currentUser());
        }

        return $this->answer($check);
    }

    public function show(PhotoCheck $check): JsonResponse
    {
        $this->reach($check->property_id);

        return $this->answer($check);
    }

    public function requestShot(PhotoCheck $check, PhotoAngle $angle): JsonResponse
    {
        $this->reach($check->property_id);

        return response()->json(['data' => $this->present->shot($this->checks->requestShot($check, $angle, $this->currentUser()))], 201);
    }

    public function photo(Request $request, PhotoShot $shot): JsonResponse
    {
        $this->reach($shot->check->property_id);
        $request->validate(self::PHOTO);

        return response()->json(['data' => $this->present->shot(
            $this->checks->receive($shot, $request->file('photo'), $this->currentUser())->refresh(),
        )]);
    }

    public function recheck(PhotoShot $shot): JsonResponse
    {
        $this->reach($shot->check->property_id);

        return response()->json(['data' => $this->present->shot($this->checks->recheck($shot)->refresh())]);
    }

    public function approve(Request $request, PhotoCheck $check): JsonResponse
    {
        $this->reach($check->property_id);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return $this->answer($this->checks->approve($check, $this->currentUser(), trim($data['reason'])));
    }

    // ------------------------------------------------------------------
    // Damage
    // ------------------------------------------------------------------

    public function damage(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in([PhotoFinding::OPEN, PhotoFinding::RESOLVED, PhotoFinding::DISMISSED])],
            'property_id' => ['nullable', 'string', 'max:26'],
        ]);

        $allowed = $this->access->restrictedPropertyIds($this->currentUser());

        $page = PhotoFinding::query()
            ->where('kind', PhotoFinding::DAMAGE)
            ->where('status', $data['status'] ?? PhotoFinding::OPEN)
            ->when($allowed !== null, fn ($query) => $query->whereIn('property_id', $allowed))
            ->when($data['property_id'] ?? null, fn ($query, $id) => $query->where('property_id', $id))
            ->with(['property', 'angle', 'ticket', 'check.unit', 'check.reservation', 'shot.takenBy', 'shot.reference', 'shot.comparedShot'])
            ->orderByDesc('id')
            ->paginate($this->perPage());

        return response()->json([
            'data' => $page->getCollection()->map(fn (PhotoFinding $finding): array => $this->present->damage($finding))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function decide(Request $request, PhotoFinding $finding): JsonResponse
    {
        $this->reach($finding->property_id);
        $data = $request->validate(['status' => ['required', Rule::in([PhotoFinding::RESOLVED, PhotoFinding::DISMISSED])]]);

        return response()->json(['data' => $this->present->finding($this->checks->decide($finding, $data['status'], $this->currentUser()))]);
    }

    public function ticket(PhotoFinding $finding, PhotoDamage $damage): JsonResponse
    {
        $this->reach($finding->property_id);
        $damage->ticket($finding, $this->currentUser());

        return response()->json(['data' => $this->present->finding($finding->refresh())]);
    }

    public function claim(PhotoFinding $finding, PhotoDamage $damage): JsonResponse
    {
        $this->reach($finding->property_id);

        if ($finding->check->reservation !== null) {
            $this->authorize('update', $finding->check->reservation);
        }

        $damage->claim($finding, $this->currentUser());

        return response()->json(['data' => $this->present->finding($finding->refresh())]);
    }

    private function answer(PhotoCheck $check): JsonResponse
    {
        return response()->json([
            'data' => $this->present->check($check->refresh()),
            'meta' => ['may_manage' => $this->access->allows($this->currentUser(), 'inspections.manage')],
        ]);
    }

    private function reach(string $propertyId): void
    {
        $allowed = $this->access->restrictedPropertyIds($this->currentUser());
        abort_unless($allowed === null || in_array($propertyId, $allowed, true), 403);
    }
}
