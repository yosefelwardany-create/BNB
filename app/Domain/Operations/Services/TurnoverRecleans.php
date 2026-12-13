<?php

declare(strict_types=1);

namespace App\Domain\Operations\Services;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskPriority;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Enums\TurnoverState;
use App\Domain\Operations\Models\ChecklistTemplate;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskComment;
use App\Domain\Operations\Support\NextArrivals;
use App\Domain\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A host sending finished work back, and a host dealing with what a cleaner
 * flagged.
 *
 * "Needs re-clean" never reopens the finished clean: its record stays as it
 * was, marked, and the re-clean is a new cleaning task that points at it
 * (`reclean_of_id`), at the same place for the same booking, from now until
 * the next guest arrives, with the property's checklist, given to the same
 * cleaner unless the host names another. Asking again returns the one that
 * exists: the finished clean's row is locked while it is checked, and the
 * re-clean's generation key is unique.
 *
 * Staff are told in Habitat; nothing reaches a guest or a channel.
 */
final class TurnoverRecleans
{
    public const NOTIFICATION = 'task.reclean';

    public function __construct(
        private readonly TaskService $tasks,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
    ) {}

    /**
     * @return array{task: Task, reclean: Task, created: bool}
     *
     * @throws ValidationException
     */
    public function reclean(Task $task, User $by, ?string $reason = null, ?string $assigneeId = null): array
    {
        $reason = $reason === null || trim($reason) === '' ? null : trim($reason);

        $result = DB::transaction(function () use ($task, $by, $reason, $assigneeId): array {
            $locked = Task::query()->whereKey($task->getKey())->lockForUpdate()->firstOrFail();

            $existing = Task::query()->where('reclean_of_id', $locked->getKey())->orderBy('created_at')->first();

            if ($existing !== null) {
                return ['task' => $locked, 'reclean' => $existing, 'created' => false];
            }

            $state = $locked->turnoverState();

            if ($state !== TurnoverState::Ready) {
                throw ValidationException::withMessages(['task' => sprintf(
                    'Only a turnover that is Ready can be sent back for a re-clean. This one is %s.',
                    $state->label(),
                )]);
            }

            $locked->loadMissing(['property', 'reservation.property']);
            $property = $locked->property;
            $next = $locked->reservation === null || $property === null
                ? null
                : (NextArrivals::for(collect([$locked->reservation]), collect([$property->getKey() => $property]))[$locked->reservation_id] ?? null);

            $arrival = $next?->arrivalMoment();
            $estimate = (int) ($locked->estimated_minutes ?: ($property?->cleaning_duration_minutes ?: 120));
            $start = now()->toImmutable();
            $due = $arrival !== null && $arrival->greaterThan($start) ? $arrival : $start->addMinutes($estimate);

            $template = ChecklistTemplate::resolveFor((string) $locked->organization_id, TaskKind::Cleaning->value, $locked->property_id);
            $who = $by->fullName();

            $reclean = $this->tasks->create([
                'kind' => TaskKind::Cleaning,
                'title' => sprintf('Re-clean — %s', $property?->displayName() ?? $locked->title),
                'description' => implode("\n", array_filter([
                    sprintf('%s sent %s back for a re-clean.', $who, $locked->reference),
                    $reason === null ? null : 'Why: '.$reason,
                    $arrival === null ? null : sprintf('Next arrival: %s.', $arrival->format('D j M Y, H:i')),
                ])),
                'property_id' => $locked->property_id,
                'unit_id' => $locked->unit_id,
                'reservation_id' => $locked->reservation_id,
                'reclean_of_id' => $locked->getKey(),
                'priority' => $arrival !== null && $arrival->lessThan($start->addDay()) ? TaskPriority::Urgent : TaskPriority::High,
                'scheduled_start' => $start,
                'scheduled_end' => $start->addMinutes($estimate)->min($due)->max($start),
                'due_at' => $due,
                'estimated_minutes' => $estimate,
                'assigned_to_id' => $assigneeId ?? $locked->assigned_to_id,
                'team_id' => $assigneeId === null ? $locked->team_id : null,
                'billable_to' => $locked->billable_to,
                'generated_by' => 'reclean',
                'generation_key' => 'reclean:'.$locked->getKey(),
            ], $template);

            TaskComment::query()->create([
                'organization_id' => $reclean->organization_id,
                'task_id' => $reclean->getKey(),
                'user_id' => $by->getKey(),
                'body' => $reason === null
                    ? sprintf('Re-clean of %s, asked by %s.', $locked->reference, $who)
                    : sprintf('Re-clean of %s, asked by %s: %s', $locked->reference, $who, $reason),
            ]);

            $locked->forceFill(['needs_reclean_at' => now()])->save();

            $this->audit->record(
                action: 'task.reclean_requested',
                subject: $locked,
                newValues: ['needs_reclean_at' => $locked->needs_reclean_at?->toIso8601String(), 'reclean_id' => $reclean->getKey(), 'assigned_to_id' => $reclean->assigned_to_id],
                description: $reason === null
                    ? sprintf('%s sent %s back for a re-clean (%s)', $who, $locked->reference, $reclean->reference)
                    : sprintf('%s sent %s back for a re-clean (%s): %s', $who, $locked->reference, $reclean->reference, $reason),
            );

            return ['task' => $locked, 'reclean' => $reclean, 'created' => true];
        });

        if ($result['created']) {
            $this->tellCleaner($result['reclean'], $by, $reason);
        }

        return $result;
    }

    /**
     * Resolve what a cleaner flagged. The flag goes; what it said is kept on
     * the task, in a comment and in the audit trail. A blocked clean goes back
     * to where it was: under way if it had started, else to its cleaner.
     *
     * @throws ValidationException
     */
    public function clearIssue(Task $task, User $by, ?string $note = null): Task
    {
        $note = $note === null || trim($note) === '' ? null : trim($note);

        return DB::transaction(function () use ($task, $by, $note): Task {
            $locked = Task::query()->whereKey($task->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->turnoverState() !== TurnoverState::IssueFlagged) {
                throw ValidationException::withMessages(['task' => 'There is no issue flagged on this turnover.']);
            }

            $summary = $locked->issue_summary ?? ($locked->status === TaskStatus::Blocked ? $locked->blocked_reason : null);
            $resolved = array_values((array) ($locked->metadata['resolved_issues'] ?? []));
            $resolved[] = [
                'summary' => $summary,
                'flagged_at' => $locked->issue_flagged_at?->toIso8601String(),
                'resolved_at' => now()->toIso8601String(),
                'by_id' => $by->getKey(),
                'by_name' => $by->fullName(),
                'note' => $note,
            ];

            $locked->forceFill([
                'issue_flagged_at' => null,
                'issue_summary' => null,
                'metadata' => array_merge($locked->metadata ?? [], ['resolved_issues' => $resolved]),
            ])->save();

            if ($locked->status === TaskStatus::Blocked) {
                $this->tasks->transitionTo(
                    $locked,
                    $locked->started_at !== null ? TaskStatus::InProgress : TaskStatus::Assigned,
                    sprintf('Issue cleared by %s', $by->fullName()),
                );
            }

            TaskComment::query()->create([
                'organization_id' => $locked->organization_id,
                'task_id' => $locked->getKey(),
                'user_id' => $by->getKey(),
                'body' => trim(sprintf(
                    'Issue cleared by %s%s%s',
                    $by->fullName(),
                    $summary === null ? '.' : ': "'.$summary.'".',
                    $note === null ? '' : ' '.$note,
                )),
            ]);

            $this->audit->record(
                action: 'task.issue_cleared',
                subject: $locked,
                oldValues: ['issue_summary' => $summary],
                newValues: ['issue_flagged_at' => null, 'note' => $note],
                description: sprintf('%s cleared the issue on %s', $by->fullName(), $locked->reference),
            );

            return $locked;
        });
    }

    private function tellCleaner(Task $reclean, User $by, ?string $reason): void
    {
        if ($reclean->assigned_to_id === null || $reclean->assigned_to_id === $by->getKey()) {
            return;
        }

        $reclean->loadMissing(['property', 'unit']);
        $place = $reclean->property?->displayName() ?? 'a property';

        if ($reclean->unit?->name !== null && $reclean->unit->name !== '') {
            $place .= ', '.$reclean->unit->name;
        }

        $this->notifier->notify(
            recipient: (string) $reclean->assigned_to_id,
            type: self::NOTIFICATION,
            title: sprintf('Re-clean needed: %s', $place),
            body: $reason ?? sprintf('%s asked for %s to be cleaned again.', $by->fullName(), $place),
            subject: $reclean,
            url: sprintf('/turnovers?task=%s', $reclean->getKey()),
            priority: 'high',
            icon: 'sparkles',
            data: ['task_id' => $reclean->getKey(), 'reclean_of_id' => $reclean->reclean_of_id, 'property_id' => $reclean->property_id],
            organizationId: (string) $reclean->organization_id,
        );
    }
}
