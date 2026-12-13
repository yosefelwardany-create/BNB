<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Operations;

use App\Domain\Operations\Enums\TurnoverState;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Services\TurnoverRecleans;
use App\Domain\Operations\Services\TurnoverSchedule;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The host's turnover command view: the schedule, one turnover's detail, and
 * what a host does about one (send it back for a re-clean, clear an issue).
 *
 * Host-only. The routes ask for `tasks.view`, which a cleaner never holds,
 * and every turnover is checked against the properties this person may see.
 * Reassigning uses the existing `POST tasks/{task}/assign`.
 */
class TurnoverScheduleController extends Controller
{
    public function __construct(
        private readonly TurnoverSchedule $schedule,
        private readonly TurnoverRecleans $recleans,
        private readonly AccessControl $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->merge([
            'property_ids' => self::list($request->input('property_ids')),
            'cleaner_ids' => self::list($request->input('cleaner_ids')),
            'states' => self::list($request->input('states')),
        ]);

        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
            'property_ids' => ['array', 'max:200'],
            'property_ids.*' => ['string', 'max:64'],
            'cleaner_ids' => ['array', 'max:200'],
            'cleaner_ids.*' => ['string', 'max:64'],
            'states' => ['array'],
            'states.*' => [Rule::enum(TurnoverState::class)],
            'only' => ['nullable', Rule::in(TurnoverSchedule::QUICK)],
        ]);

        if (isset($data['from'], $data['to'])) {
            $from = CarbonImmutable::parse($data['from']);
            $to = CarbonImmutable::parse($data['to']);
        } else {
            // This week, Monday to Sunday, on the account's own calendar.
            $today = CarbonImmutable::now((string) ($this->organization()->timezone ?: 'UTC'));
            $from = CarbonImmutable::parse($today->startOfWeek(CarbonInterface::MONDAY)->toDateString());
            $to = $from->addDays(6);
        }

        if ($from->diffInDays($to) + 1 > TurnoverSchedule::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => sprintf('Choose up to %d days at a time.', TurnoverSchedule::MAX_DAYS)]);
        }

        return response()->json($this->schedule->list($this->currentUser(), $this->organization(), [
            'from' => $from,
            'to' => $to,
            'property_ids' => array_values($data['property_ids'] ?? []),
            'cleaner_ids' => array_values($data['cleaner_ids'] ?? []),
            'states' => array_map(fn (string $state): TurnoverState => TurnoverState::from($state), array_values(array_unique($data['states'] ?? []))),
            'only' => $data['only'] ?? null,
        ]));
    }

    public function show(Task $task): JsonResponse
    {
        $this->authorize('view', $task);
        $this->ensureInScope($task);

        return response()->json(['data' => $this->schedule->detail($task, $this->currentUser(), $this->organization())]);
    }

    /**
     * Send a Ready turnover back. Asking again returns the re-clean that
     * exists, with 200 instead of 201.
     */
    public function reclean(Request $request, Task $task): JsonResponse
    {
        $this->ensureInScope($task);

        $organizationId = $this->organization()->getKey();

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'assigned_to_id' => [
                'nullable',
                'string',
                Rule::exists('memberships', 'user_id')->where('organization_id', $organizationId)->where('status', 'active'),
            ],
        ], [
            'assigned_to_id.exists' => 'Choose somebody on your team.',
        ]);

        if (($data['assigned_to_id'] ?? null) !== null) {
            abort_unless($this->access->allows($this->currentUser(), 'tasks.assign'), 403, 'Choosing who does the re-clean needs permission to assign work.');
        }

        $result = $this->recleans->reclean($task, $this->currentUser(), $data['reason'] ?? null, $data['assigned_to_id'] ?? null);

        return response()->json([
            'data' => $this->schedule->rowFor($result['task']),
            'reclean' => $this->schedule->rowFor($result['reclean']),
            'created' => $result['created'],
        ], $result['created'] ? 201 : 200);
    }

    public function clearIssue(Request $request, Task $task): JsonResponse
    {
        $this->ensureInScope($task);

        $data = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);

        $cleared = $this->recleans->clearIssue($task, $this->currentUser(), $data['note'] ?? null);

        return response()->json(['data' => $this->schedule->rowFor($cleared)]);
    }

    /**
     * Somebody who runs the whole operation (`tasks.view`), over a property
     * they may see. A cleaner holds `tasks.update` but never `tasks.view`.
     */
    private function ensureInScope(Task $task): void
    {
        $user = $this->currentUser();

        abort_unless($this->access->allows($user, 'tasks.view'), 403);

        $allowed = $this->access->restrictedPropertyIds($user);
        abort_unless($allowed === null || in_array($task->property_id, $allowed, true), 403);
    }

    /**
     * `ids[]=a&ids[]=b`, or `ids=a,b`.
     *
     * @return list<string>|mixed
     */
    private static function list(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (is_string($value)) {
            return array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $id): bool => $id !== ''));
        }

        return $value;
    }
}
