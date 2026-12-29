<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Operations;

use App\Domain\Operations\Models\PhotoAngle;
use App\Domain\Operations\Models\PhotoStandard;
use App\Domain\Operations\PhotoChecks\PhotoCheckPlaces;
use App\Domain\Operations\PhotoChecks\PhotoCheckPresenter;
use App\Domain\Operations\PhotoChecks\PhotoChecks;
use App\Domain\Operations\PhotoChecks\PhotoStandards;
use App\Domain\Operations\Support\TaskPhotoStorage;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * The apartments, and what each should look like.
 */
class PhotoStandardController extends Controller
{
    public function __construct(
        private readonly PhotoStandards $standards,
        private readonly PhotoCheckPresenter $present,
        private readonly AccessControl $access,
    ) {}

    public function places(PhotoCheckPlaces $places): JsonResponse
    {
        $user = $this->currentUser();

        return response()->json([
            'data' => $places->list($this->access->restrictedPropertyIds($user)),
            'meta' => [
                'may_manage' => $this->mayManage(),
                'photos_notice' => TaskPhotoStorage::notice(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'property_id' => ['required', 'string', 'max:26'],
            'unit_id' => ['nullable', 'string', 'max:26'],
        ]);

        $property = Property::query()->findOrFail($data['property_id']);
        $this->reach($property->getKey());

        return response()->json(['data' => $this->present->standard($this->standards->for($property, $data['unit_id'] ?? null))]);
    }

    public function show(PhotoStandard $standard): JsonResponse
    {
        $this->reach($standard->property_id);

        return $this->answer($standard);
    }

    public function update(Request $request, PhotoStandard $standard): JsonResponse
    {
        $this->reach($standard->property_id);

        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        $this->standards->setActive($standard, (bool) $data['is_active'], $this->currentUser());

        return $this->answer($standard);
    }

    public function addAngle(Request $request, PhotoStandard $standard): JsonResponse
    {
        $this->reach($standard->property_id);
        // An angle more on a standard in use is one more thing every clean must pass.
        abort_if($standard->is_active && ! $this->mayManage(), 403, 'A manager can add an angle to a standard that is in use.');

        $angle = $this->standards->addAngle($standard, $request->validate($this->angleRules()));

        return response()->json(['data' => $this->present->angle($angle)], 201);
    }

    public function updateAngle(Request $request, PhotoAngle $angle): JsonResponse
    {
        $this->reach($angle->standard->property_id);
        abort_if($angle->standard->is_active && ! $this->mayManage(), 403, 'A manager can change a standard that is in use.');

        $angle->update($request->validate($this->angleRules('sometimes')));

        return response()->json(['data' => $this->present->angle($angle)]);
    }

    public function removeAngle(PhotoAngle $angle, PhotoChecks $checks): JsonResponse
    {
        $standard = $angle->standard;
        $this->reach($standard->property_id);
        $this->standards->removeAngle($angle, $this->currentUser());
        $checks->reconsider($standard);

        return $this->answer($standard);
    }

    public function reference(Request $request, PhotoAngle $angle): JsonResponse
    {
        $this->reach($angle->standard->property_id);
        $data = $request->validate([
            ...PhotoCheckController::PHOTO,
            'pitch' => ['nullable', 'numeric', 'between:-90,90'],
            'roll' => ['nullable', 'numeric', 'between:-180,180'],
            'heading' => ['nullable', 'numeric', 'between:0,360'],
        ]);

        $this->standards->setReference(
            $angle, $request->file('photo'), $this->currentUser(), $this->mayManage(), Arr::only($data, ['pitch', 'roll', 'heading']),
        );

        return response()->json(['data' => $this->present->angle($angle->refresh())]);
    }

    private function answer(PhotoStandard $standard): JsonResponse
    {
        return response()->json(['data' => $this->present->standard($standard->unsetRelations()->refresh())]);
    }

    private function mayManage(): bool
    {
        return $this->access->allows($this->currentUser(), 'inspections.manage');
    }

    private function reach(string $propertyId): void
    {
        $allowed = $this->access->restrictedPropertyIds($this->currentUser());
        abort_unless($allowed === null || in_array($propertyId, $allowed, true), 403);
    }

    /** @return array<string, list<string>> */
    private function angleRules(string $presence = 'required'): array
    {
        return [
            'room' => [$presence, 'string', 'max:80'],
            'name' => [$presence, 'string', 'max:120'],
            'guidance' => ['sometimes', 'nullable', 'string', 'max:500'],
            'look_for' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
