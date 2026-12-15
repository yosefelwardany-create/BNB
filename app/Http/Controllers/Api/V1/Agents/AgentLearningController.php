<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Agents;

use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Agents\Models\AgentLearningRun;
use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Agents\Services\LearningProposals;
use App\Domain\Agents\Services\LearningReview;
use App\Domain\Agents\Services\LearningRevisions;
use App\Domain\Agents\Services\LearningSchedule;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What a property's agent proposes to learn, and the switch that lets it.
 *
 * Reading is open to anybody who may see the property: the proposals, the run
 * log and whether learning is on. Everything that changes something — the
 * switch, the schedule, approving, rejecting, running a review now — needs
 * `agents.manage`, checked by the route and by the property's own scope here.
 *
 * Nothing in this controller sends a message or reads the agent brief.
 */
class AgentLearningController extends Controller
{
    public function __construct(
        private readonly LearningSchedule $schedule,
        private readonly LearningProposals $proposals,
        private readonly AccessControl $access,
        private readonly LearningRevisions $revisions,
    ) {}

    public function show(Request $request, Property $property, AIProviderRegistry $providers): JsonResponse
    {
        $this->authorize('view', $property);

        return response()->json(['data' => $this->presentSettings($request, $property, $providers)]);
    }

    public function update(Request $request, Property $property, AIProviderRegistry $providers): JsonResponse
    {
        $this->authorize('view', $property);

        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'days' => ['sometimes', 'array', 'min:1', 'max:7'],
            'days.*' => ['integer', 'between:1,7', 'distinct'],
            'hour' => ['sometimes', 'integer', 'between:0,23'],
        ]);

        $this->schedule->update($property, $this->user($request), $data);

        return response()->json(['data' => $this->presentSettings($request, $property, $providers)]);
    }

    /**
     * Proposals, newest first. `status=open` narrows to what is still worth a
     * decision, which is what the badge counts.
     */
    public function proposals(Request $request, Property $property): JsonResponse
    {
        $this->authorize('view', $property);

        $validated = $request->validate([
            'status' => ['sometimes', 'in:open,decided,all'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $status = $validated['status'] ?? 'all';

        $rows = AgentLearningProposal::query()
            ->where('property_id', $property->getKey())
            ->when($status === 'open', fn ($query) => $query->open())
            ->when($status === 'decided', fn ($query) => $query->where('status', '!=', AgentLearningProposal::STATUS_PROPOSED))
            ->with(['decidedBy', 'revision:id,revised_from_id'])
            ->orderByRaw("CASE WHEN status = 'proposed' THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($validated['limit'] ?? 50)
            ->get();

        $entries = $this->entriesByTopic($property);

        return response()->json([
            'data' => $rows->map(fn (AgentLearningProposal $row): array => $this->presentProposal($row, $entries))->values()->all(),
            'meta' => [
                'waiting' => AgentLearningProposal::query()->where('property_id', $property->getKey())->open()->count(),
            ],
        ]);
    }

    public function approve(Request $request, Property $property, string $proposal): JsonResponse
    {
        $this->authorize('view', $property);

        $data = $request->validate(['guest_safe' => ['sometimes', 'boolean']]);
        $row = $this->find($property, $proposal);

        $row = $this->proposals->approve($row, $this->user($request), (bool) ($data['guest_safe'] ?? false));

        return response()->json(['data' => $this->presentProposal($row->load('decidedBy'), $this->entriesByTopic($property))]);
    }

    public function reject(Request $request, Property $property, string $proposal): JsonResponse
    {
        $this->authorize('view', $property);

        $data = $request->validate(['because' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $row = $this->find($property, $proposal);

        $row = $this->proposals->reject($row, $this->user($request), $data['because'] ?? null);

        return response()->json(['data' => $this->presentProposal($row->load('decidedBy'), $this->entriesByTopic($property))]);
    }

    /**
     * What the agent would write instead of a turned-down proposal, from the
     * person's instruction ("say space 14, and the height limit"). Writes
     * nothing: the text comes back to be read, changed and saved.
     */
    public function rewrite(Request $request, Property $property, string $proposal): JsonResponse
    {
        $this->authorize('view', $property);

        $data = $request->validate(['instruction' => ['required', 'string', 'max:1000']]);
        $row = $this->find($property, $proposal);

        $rewritten = $this->revisions->rewrite($row, $data['instruction']);

        return response()->json(['data' => [
            'text' => $rewritten['text'],
            'provider' => $rewritten['provider'],
            // What saving it would replace, as the knowledge base stands now.
            'current_text' => PropertyKnowledgeEntry::query()
                ->where('property_id', $property->getKey())
                ->where('topic_key', $row->topic_key)
                ->value('content'),
        ]]);
    }

    /**
     * Save a turned-down proposal as the person revised it: exactly `text`,
     * approved by them, as a new proposal pointing back at the old one.
     */
    public function revise(Request $request, Property $property, string $proposal): JsonResponse
    {
        $this->authorize('view', $property);

        $data = $request->validate([
            'text' => ['required', 'string', 'max:2000'],
            'guest_safe' => ['sometimes', 'boolean'],
            // Set when the text came from a rewrite: the model that wrote it.
            'provider' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        $row = $this->find($property, $proposal);

        $revision = $this->revisions->save(
            $row,
            $this->user($request),
            $data['text'],
            (bool) ($data['guest_safe'] ?? false),
            $data['provider'] ?? null,
        );

        return response()->json([
            'data' => $this->presentProposal($revision->load('decidedBy'), $this->entriesByTopic($property)),
        ], 201);
    }

    /**
     * The run log: every review, including the ones skipped because learning
     * was off.
     */
    public function runs(Request $request, Property $property): JsonResponse
    {
        $this->authorize('view', $property);

        $validated = $request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:50']]);

        $runs = AgentLearningRun::query()
            ->where('property_id', $property->getKey())
            ->with('requestedBy')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($validated['limit'] ?? 10)
            ->get();

        return response()->json(['data' => $runs->map(fn (AgentLearningRun $run): array => $this->presentRun($run))->values()->all()]);
    }

    /**
     * Review now rather than at the next slot. Only while learning is on, and
     * still only proposals.
     */
    public function runNow(Request $request, Property $property, LearningReview $review): JsonResponse
    {
        $this->authorize('view', $property);

        $setting = $this->schedule->settingsFor($property);

        if (! $setting->enabled) {
            return response()->json(['message' => 'Learning is off for this property. Switch it on first.'], 422);
        }

        $run = $review->run(
            $property,
            $setting,
            'manual:'.Str::ulid(),
            CarbonImmutable::now(),
            AgentLearningRun::TRIGGER_MANUAL,
            $this->user($request),
        );

        return response()->json(['data' => $run === null ? null : $this->presentRun($run->load('requestedBy'))], 201);
    }

    private function find(Property $property, string $id): AgentLearningProposal
    {
        return AgentLearningProposal::query()
            ->where('property_id', $property->getKey())
            ->whereKey($id)
            ->firstOrFail();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /**
     * @return Collection<string, PropertyKnowledgeEntry>
     */
    private function entriesByTopic(Property $property): Collection
    {
        return PropertyKnowledgeEntry::query()
            ->where('property_id', $property->getKey())
            ->get()
            ->keyBy('topic_key');
    }

    /**
     * @return array<string, mixed>
     */
    private function presentSettings(Request $request, Property $property, AIProviderRegistry $providers): array
    {
        $setting = $this->schedule->settingsFor($property)->loadMissing(['enabledBy', 'disabledBy']);
        $provider = $providers->forProperty($property);
        $user = $request->user();

        return [
            'property_id' => $property->getKey(),
            'enabled' => (bool) $setting->enabled,
            'days' => $setting->runDays(),
            'hour' => $setting->runHour(),
            'timezone' => $this->schedule->timezoneOf($property),
            'enabled_by' => $this->name($setting->enabledBy),
            'enabled_at' => $setting->enabled_at?->toIso8601String(),
            'disabled_by' => $this->name($setting->disabledBy),
            'disabled_at' => $setting->disabled_at?->toIso8601String(),
            'next_run_at' => $this->schedule->nextRunAt($property, $setting, CarbonImmutable::now())?->toIso8601String(),
            'provider' => [
                'key' => $provider->key(),
                'name' => $provider->displayName(),
                'is_live' => $provider->isLive(),
                'simulation_reason' => $provider->simulationReason(),
            ],
            'may_manage' => $user instanceof User && $this->access->allows($user, 'agents.manage'),
        ];
    }

    /**
     * @param  Collection<string, PropertyKnowledgeEntry>  $entries
     * @return array<string, mixed>
     */
    private function presentProposal(AgentLearningProposal $row, Collection $entries): array
    {
        $stale = $this->proposals->staleReason($row, $entries);

        return [
            'id' => $row->getKey(),
            'property_id' => $row->property_id,
            'run_id' => $row->run_id,
            'kind' => $row->kind,
            'kind_label' => match ($row->kind) {
                AgentLearningProposal::KIND_NEW_ENTRY => 'New knowledge-base entry',
                AgentLearningProposal::KIND_CHANGE_ENTRY => 'Change to an entry',
                default => 'Pattern note',
            },
            'topic' => $row->topic,
            'summary' => $row->summary,
            // Exactly what approval writes, and exactly what it replaces.
            'proposed_text' => $row->proposed_content,
            'current_text' => $row->current_content,
            'replaces_text' => $row->replacesText(),
            // Links, never thread content: the source is the conversation,
            // read where its access rules apply.
            'sources' => array_map(static fn (string $id): array => [
                'conversation_id' => $id,
                'url' => '/inbox?conversation='.$id,
            ], array_values((array) $row->source_conversation_ids)),
            'confidence' => $row->confidence,
            'origin' => $row->origin,
            'provider' => $row->provider,
            'status' => $row->status,
            'is_open' => $row->isOpen(),
            'is_stale' => $stale !== null,
            'stale_reason' => $stale,
            'rejection_reason' => $row->rejection_reason,
            'decided_by' => $this->name($row->decidedBy),
            'decided_at' => $row->decided_at?->toIso8601String(),
            // The knowledge-base entry an approval wrote, so the screen can
            // offer to add that same entry to other agents.
            'applied_entry_id' => $row->applied_entry_id,
            // A revision points back at the turned-down one it replaced; a
            // turned-down one that was revised points at its revision, and
            // cannot be revised twice.
            'revised_from_id' => $row->revised_from_id,
            'revised_as_id' => $row->relationLoaded('revision') ? $row->revision?->getKey() : $row->revision()->value('id'),
            'is_revisable' => $row->isRevisable(),
            'expires_at' => $row->expires_at?->toIso8601String(),
            'created_at' => $row->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentRun(AgentLearningRun $run): array
    {
        return [
            'id' => $run->getKey(),
            'trigger' => $run->trigger,
            'status' => $run->status,
            'period_from' => $run->period_from?->toIso8601String(),
            'period_to' => $run->period_to?->toIso8601String(),
            'threads_read' => $run->threads_read,
            'threads_with_staff' => $run->threads_with_staff,
            'threads_handed_off' => $run->threads_handed_off,
            'proposals_made' => $run->proposals_made,
            'method' => $run->method,
            'provider' => $run->provider,
            'note' => $run->note,
            'skipped' => (object) ($run->skipped ?? []),
            'errors' => array_values($run->errors ?? []),
            'requested_by' => $this->name($run->requestedBy),
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
        ];
    }

    private function name(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: $user->email;
    }
}
