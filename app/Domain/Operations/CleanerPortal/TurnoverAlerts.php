<?php

declare(strict_types=1);

namespace App\Domain\Operations\CleanerPortal;

use App\Domain\Notifications\Services\Notifier;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TurnoverReport;
use App\Domain\Operations\Models\TurnoverSupplyFlag;
use App\Domain\Operations\Services\UnitReadiness;
use App\Domain\Operations\Support\TurnoverStaff;
use App\Domain\Users\Models\User;

/**
 * What the host hears from a cleaner's phone, in Habitat's bell: a clean
 * accepted or started, supplies running low, an issue, damage or something
 * left behind. ("Unit ready" is {@see UnitReadiness}'s.)
 *
 * Each links to the turnover on the host's screen. Staff only, never a
 * guest; nothing here sends a message or calls a channel.
 */
final class TurnoverAlerts
{
    public const ACCEPTED = 'task.accepted';

    public const STARTED = 'task.started';

    public const SUPPLIES_LOW = 'task.supplies_low';

    public const ISSUE_REPORTED = 'task.issue_reported';

    public function __construct(
        private readonly Notifier $notifier,
        private readonly TurnoverStaff $staff,
    ) {}

    public function accepted(Task $task, User $by): void
    {
        $this->tell($task, $by, self::ACCEPTED, sprintf('Clean accepted: %s · by %s', $this->place($task), $by->fullName()),
            sprintf('%s accepted %s.', $by->fullName(), $task->reference), 'circle-check');
    }

    public function started(Task $task, User $by): void
    {
        $this->tell($task, $by, self::STARTED, sprintf('Clean started: %s · by %s', $this->place($task), $by->fullName()),
            sprintf('%s started %s; the timer is running.', $by->fullName(), $task->reference), 'timer');
    }

    public function suppliesLow(Task $task, User $by, TurnoverSupplyFlag $flag): void
    {
        $this->tell($task, $by, self::SUPPLIES_LOW, sprintf('Low supplies: %s · %s', $this->place($task), $flag->label()),
            $flag->note ?? sprintf('Flagged by %s during %s.', $by->fullName(), $task->reference), 'package', 'normal',
            ['supply_flag_id' => $flag->getKey(), 'item' => $flag->item]);
    }

    public function reported(Task $task, User $by, TurnoverReport $report, int $media): void
    {
        $what = match ($report->kind) {
            TurnoverReport::DAMAGE => 'Damage reported',
            TurnoverReport::LEFT_BEHIND => 'Left behind',
            default => 'Issue reported',
        };

        $urgent = $report->kind === TurnoverReport::DAMAGE || in_array($report->severity, ['major', 'critical'], true);

        $this->tell($task, $by, self::ISSUE_REPORTED, sprintf('%s: %s · by %s', $what, $this->place($task), $by->fullName()),
            $report->summary, 'triangle-alert', $urgent ? 'high' : 'normal',
            ['turnover_report_id' => $report->getKey(), 'kind' => $report->kind, 'media' => $media]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function tell(Task $task, User $by, string $type, string $title, string $body, string $icon, string $priority = 'normal', array $data = []): void
    {
        foreach ($this->staff->toTell($task, $by) as $user) {
            $this->notifier->notify(
                recipient: $user,
                type: $type,
                title: $title,
                body: $body,
                subject: $task,
                url: '/turnovers?task='.$task->getKey(),
                priority: $priority,
                icon: $icon,
                data: ['task_id' => $task->getKey(), 'property_id' => $task->property_id] + $data,
                organizationId: (string) $task->organization_id,
            );
        }
    }

    private function place(Task $task): string
    {
        $task->loadMissing(['property', 'unit']);
        $name = $task->property?->displayName() ?? 'A property';

        return $task->unit?->name !== null && $task->unit->name !== '' ? sprintf('%s, %s', $name, $task->unit->name) : $name;
    }
}
