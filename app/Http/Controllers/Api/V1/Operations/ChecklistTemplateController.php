<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Operations;

use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Models\ChecklistTemplate;
use App\Domain\Operations\Services\ChecklistTemplates;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use App\Http\Resources\ChecklistTemplateResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Reusable checklists.
 *
 * A template can be general or specific to one property — a villa with a pool
 * needs items a city flat does not — and the most specific one wins when work
 * is created.
 */
class ChecklistTemplateController extends Controller
{
    public function __construct(
        private readonly ChecklistTemplates $templates,
        private readonly AccessControl $access,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', ChecklistTemplate::class);

        $query = ChecklistTemplate::query();

        if ($request->boolean('active_only', true)) {
            $query->active();
        }

        if ($request->filled('kind')) {
            $query->where('kind', $request->string('kind')->toString());
        }

        if ($request->filled('property_id')) {
            // Both the property's own templates and the general ones, since
            // either could be applied to work at that property.
            $query->where(function ($q) use ($request): void {
                $q->where('property_id', $request->string('property_id')->toString())
                    ->orWhereNull('property_id');
            });
        }

        return ChecklistTemplateResource::collection(
            $query->orderBy('kind')->orderBy('name')->paginate($this->perPage()),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', ChecklistTemplate::class);

        $template = new ChecklistTemplate;
        $template->fill($this->validated($request));
        $template->organization_id = $this->organization()->getKey();
        $template->save();

        return (new ChecklistTemplateResource($template))->response()->setStatusCode(201);
    }

    public function show(ChecklistTemplate $checklistTemplate): ChecklistTemplateResource
    {
        $this->authorize('view', $checklistTemplate);

        return new ChecklistTemplateResource($checklistTemplate);
    }

    public function update(Request $request, ChecklistTemplate $checklistTemplate): ChecklistTemplateResource
    {
        $this->authorize('update', $checklistTemplate);

        $checklistTemplate->fill($this->validated($request, $checklistTemplate))->save();

        return new ChecklistTemplateResource($checklistTemplate->fresh());
    }

    /**
     * Deactivate a template.
     *
     * Tasks copy their items at creation rather than referencing the template,
     * so retiring one never changes a checklist somebody already worked from.
     */
    public function destroy(ChecklistTemplate $checklistTemplate): JsonResponse
    {
        $this->authorize('delete', $checklistTemplate);

        $checklistTemplate->forceFill(['is_active' => false])->save();

        return response()->json([
            'message' => 'The template has been retired. Checklists already issued are unchanged.',
        ]);
    }

    /**
     * Ready-made rooms to start a checklist from: Kitchen, Bathroom, Bedroom,
     * Living area, Linens, Restock, Staging / Final check.
     */
    public function starters(): JsonResponse
    {
        $this->authorize('create', ChecklistTemplate::class);

        return response()->json(['data' => ChecklistTemplates::STARTERS]);
    }

    /**
     * Copy this checklist to other listings. Each listing's own checklist for
     * this kind of work is replaced in place, so a listing never ends up with
     * two. `dry_run` says what would happen without changing anything.
     */
    public function duplicate(Request $request, ChecklistTemplate $checklistTemplate): JsonResponse
    {
        $this->authorize('update', $checklistTemplate);

        $data = $request->validate([
            'property_ids' => ['required', 'array', 'min:1', 'max:200'],
            'property_ids.*' => ['required', 'string', 'distinct', Rule::exists('properties', 'id')->where('organization_id', $this->organization()->getKey())],
            'dry_run' => ['sometimes', 'boolean'],
        ]);

        $restricted = $this->access->restrictedPropertyIds($this->currentUser());
        abort_if(
            $restricted !== null && array_diff($data['property_ids'], $restricted) !== [],
            403,
            'You can only copy a checklist to listings you look after.',
        );

        $properties = Property::query()->whereKey($data['property_ids'])->orderBy('name')->get();

        return response()->json([
            'data' => $this->templates->duplicate($checklistTemplate, $properties, (bool) ($data['dry_run'] ?? false)),
        ]);
    }

    /** How many upcoming cleans "Apply to upcoming turnovers" would re-issue. */
    public function upcoming(ChecklistTemplate $checklistTemplate): JsonResponse
    {
        $this->authorize('update', $checklistTemplate);

        $restricted = $this->access->restrictedPropertyIds($this->currentUser());

        return response()->json(['data' => ['count' => $this->templates->upcoming($checklistTemplate, $restricted)->count()]]);
    }

    /**
     * Re-issue this checklist on upcoming cleans nobody has started: open,
     * nothing ticked and no media yet. Work in progress is never touched.
     */
    public function apply(ChecklistTemplate $checklistTemplate): JsonResponse
    {
        $this->authorize('update', $checklistTemplate);
        abort_unless($checklistTemplate->is_active, 422, 'Turn this checklist back on before applying it.');

        $restricted = $this->access->restrictedPropertyIds($this->currentUser());

        return response()->json(['data' => ['updated' => $this->templates->apply($checklistTemplate, $restricted)]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?ChecklistTemplate $template = null): array
    {
        $data = $request->validate($this->rules($template));

        if (isset($data['items'])) {
            $data['items'] = ChecklistTemplates::normalise($data['items']);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(?ChecklistTemplate $template = null): array
    {
        $creating = $template === null;

        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:160'],
            'kind' => [$creating ? 'required' : 'sometimes', Rule::enum(TaskKind::class)],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'property_id' => ['sometimes', 'nullable', 'string', 'exists:properties,id'],
            'items' => [$creating ? 'required' : 'sometimes', 'array', 'min:1'],
            'items.*.label' => ['required', 'string', 'max:255'],
            'items.*.section' => ['sometimes', 'nullable', 'string', 'max:120'],
            'items.*.requires_photo' => ['sometimes', 'boolean'],
            'items.*.proof' => ['sometimes', 'nullable', Rule::in(ChecklistTemplates::PROOFS)],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
