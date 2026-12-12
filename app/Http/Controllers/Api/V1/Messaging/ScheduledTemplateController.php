<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Messaging\Models\MessageTemplate;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Messaging\Models\ScheduledTemplateActivation;
use App\Domain\Messaging\Services\ScheduledTemplates;
use App\Domain\Messaging\Services\TemplateRenderer;
use App\Domain\Messaging\Support\ScheduleTiming;
use App\Domain\Messaging\Support\StayMessagePresets;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Messages written once for a property and sent at a point of every stay.
 *
 * Writing one changes nothing for guests. Switching it on for a property is
 * a separate, confirmed step, taken after a preview of who would get it, and
 * it needs the right to send messages as well as to manage templates: the
 * messages go out in the name of the person who switched it on.
 */
class ScheduledTemplateController extends Controller
{
    public function __construct(
        private readonly ScheduledTemplates $templates,
        private readonly TemplateRenderer $renderer,
        private readonly AccessControl $access,
    ) {}

    public function index(): JsonResponse
    {
        $templates = MessageTemplate::query()
            ->scheduled()
            ->where('is_active', true)
            ->with([
                'property:id,name,timezone',
                'activations' => fn ($query) => $query->active()->with(['property:id,name', 'activatedBy']),
            ])
            ->orderBy('name')
            ->limit(200)
            ->get();

        $waiting = ScheduledMessage::query()
            ->whereIn('message_template_id', $templates->modelKeys())
            ->where('status', ScheduledMessage::STATUS_PENDING)
            ->selectRaw('message_template_id, count(*) as aggregate')
            ->groupBy('message_template_id')
            ->pluck('aggregate', 'message_template_id');

        return response()->json([
            'data' => $templates->map(fn (MessageTemplate $template): array => $this->present($template, (int) ($waiting[$template->getKey()] ?? 0)))->all(),
            'meta' => [
                'vocabulary' => TemplateRenderer::vocabulary(),
                // Ready-made stay messages, made switched off ({@see fromPreset()}).
                'presets' => StayMessagePresets::listing(),
            ],
        ]);
    }

    /**
     * Make one of the ready-made stay messages for a property.
     *
     * Exactly as writing one by hand: it is created switched off, and sends
     * nothing until a person applies it to a property after the preview. The
     * words leave out what the property has not recorded (no Wi-Fi, no
     * parking), and stay the person's to change.
     */
    public function fromPreset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'preset' => ['required', 'string', 'in:'.implode(',', array_keys(StayMessagePresets::all()))],
            'property_id' => ['required', 'string'],
        ]);

        $property = Property::query()->find($data['property_id']);
        $allowed = $this->access->restrictedPropertyIds($this->currentUser());

        if ($property === null || ($allowed !== null && ! in_array($property->getKey(), $allowed, true))) {
            throw ValidationException::withMessages(['property_id' => 'Choose one of your properties.']);
        }

        $preset = StayMessagePresets::all()[$data['preset']];
        $timing = ScheduleTiming::fromArray($preset['timing']);

        $template = new MessageTemplate;
        $template->fill([
            'name' => $preset['name'],
            'body' => StayMessagePresets::bodyFor($data['preset'], $property),
            'property_id' => $property->getKey(),
            'category' => 'scheduled',
        ] + $this->timingColumns($timing));
        $template->organization_id = $this->organization()->getKey();
        $template->created_by_id = $this->currentUser()->getKey();
        $template->save();

        return response()->json([
            'data' => $this->present($template->load('property:id,name,timezone'), 0),
            'message' => sprintf('"%s" is ready for %s. It is off until you apply it.', $preset['name'], $property->name),
        ], 201);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, required: true);

        $template = new MessageTemplate;
        $template->fill([
            'name' => $data['name'],
            'body' => $data['body'],
            'property_id' => $data['property_id'],
            'category' => 'scheduled',
        ] + $this->timingColumns($data['timing']));
        $template->organization_id = $this->organization()->getKey();
        $template->created_by_id = $this->currentUser()->getKey();
        $template->save();

        return response()->json(['data' => $this->present($template->load('property:id,name,timezone'), 0)], 201);
    }

    public function update(Request $request, MessageTemplate $messageTemplate): JsonResponse
    {
        $this->assertScheduled($messageTemplate);

        $data = $this->validated($request, required: false);

        $messageTemplate->fill(array_intersect_key($data, array_flip(['name', 'body', 'property_id'])));

        if (isset($data['timing'])) {
            $messageTemplate->fill($this->timingColumns($data['timing']));
        }

        $messageTemplate->save();

        return response()->json(['data' => $this->present($messageTemplate->load([
            'property:id,name,timezone',
            'activations' => fn ($query) => $query->active()->with(['property:id,name', 'activatedBy']),
        ]), 0)]);
    }

    /**
     * Who would get it on these properties, and who would not and why.
     * Changes nothing.
     */
    public function preview(Request $request, MessageTemplate $messageTemplate): JsonResponse
    {
        $this->assertScheduled($messageTemplate);

        $propertyIds = $this->propertyIds($request);

        return response()->json(['data' => $this->templates->preview($messageTemplate, $propertyIds)]);
    }

    public function activate(Request $request, MessageTemplate $messageTemplate): JsonResponse
    {
        $this->assertScheduled($messageTemplate);

        // The messages go out in this person's name, so they must be able to
        // send them as well as to manage templates.
        abort_unless($this->access->allows($this->currentUser(), 'messages.send'), 403, 'Switching this on sends messages in your name, which your login may not do.');

        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Confirm after checking the preview.']);

        $propertyIds = $this->propertyIds($request);

        $queued = $this->templates->activate($messageTemplate, $propertyIds, $this->currentUser());

        return response()->json([
            'data' => ['queued' => $queued],
            'message' => sprintf('Switched on for %d %s; %d %s queued.', count($propertyIds), count($propertyIds) === 1 ? 'property' : 'properties', $queued, $queued === 1 ? 'message' : 'messages'),
        ]);
    }

    public function deactivate(Request $request, MessageTemplate $messageTemplate): JsonResponse
    {
        $this->assertScheduled($messageTemplate);

        $data = $request->validate(['property_id' => ['required', 'string']]);

        $cancelled = $this->templates->deactivate($messageTemplate, $data['property_id'], $this->currentUser());

        return response()->json([
            'data' => ['cancelled' => $cancelled],
            'message' => sprintf('Switched off; %d waiting %s cancelled.', $cancelled, $cancelled === 1 ? 'message' : 'messages'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(MessageTemplate $template, int $waiting): array
    {
        $timing = $template->scheduleTiming();

        return [
            'id' => $template->getKey(),
            'name' => $template->name,
            'body' => $template->body,
            'property' => $template->property === null ? null : [
                'id' => $template->property->getKey(),
                'name' => $template->property->name,
                'timezone' => $template->property->timezone,
            ],
            'timing' => $timing?->toArray(),
            'timing_label' => $timing?->describe(),
            'activations' => $template->relationLoaded('activations')
                ? $template->activations->map(fn (ScheduledTemplateActivation $activation): array => [
                    'property' => ['id' => $activation->property_id, 'name' => $activation->property?->name],
                    'activated_by' => $activation->activatedBy === null ? null : [
                        'id' => $activation->activatedBy->getKey(),
                        'name' => $activation->activatedBy->name,
                    ],
                    'activated_at' => $activation->activated_at?->toIso8601String(),
                ])->values()->all()
                : [],
            'waiting' => $waiting,
            'updated_at' => $template->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';

        $data = $request->validate([
            'name' => [$presence, 'string', 'max:120'],
            'body' => [$presence, 'string', 'max:5000'],
            'property_id' => [$presence, 'string'],
            'timing' => [$presence, 'array'],
        ]);

        if (isset($data['property_id']) && ! Property::query()->whereKey($data['property_id'])->exists()) {
            throw ValidationException::withMessages(['property_id' => 'Choose one of your properties.']);
        }

        if (isset($data['body'])) {
            $check = $this->renderer->validate($data['body']);

            if (! $check['valid']) {
                throw ValidationException::withMessages([
                    'body' => 'Unknown placeholder: '.implode(', ', $check['unknown']).'. Pick one from the list.',
                ]);
            }
        }

        if (isset($data['timing'])) {
            try {
                $timing = ScheduleTiming::fromArray($data['timing']);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['timing' => $e->getMessage()]);
            }

            if ($timing->anchor === ScheduleTiming::ANCHOR_NOW) {
                throw ValidationException::withMessages(['timing' => 'A template is timed from check-in, check-out or a date.']);
            }

            $data['timing'] = $timing;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function timingColumns(ScheduleTiming $timing): array
    {
        return [
            'schedule_anchor' => $timing->anchor,
            'schedule_offset_minutes' => $timing->offsetMinutes,
            'schedule_time' => $timing->time,
            'schedule_at' => $timing->at,
        ];
    }

    /**
     * @return list<string>
     */
    private function propertyIds(Request $request): array
    {
        $data = $request->validate([
            'property_ids' => ['required', 'array', 'min:1', 'max:200'],
            'property_ids.*' => ['string'],
        ]);

        $ids = array_values(array_unique($data['property_ids']));

        if (Property::query()->whereKey($ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['property_ids' => 'Choose from your own properties.']);
        }

        return $ids;
    }

    private function assertScheduled(MessageTemplate $template): void
    {
        abort_if($template->schedule_anchor === null, 404);
    }
}
