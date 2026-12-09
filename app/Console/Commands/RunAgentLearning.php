<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Agents\Models\AgentLearningRun;
use App\Domain\Agents\Models\AgentLearningSetting;
use App\Domain\Agents\Services\LearningProposals;
use App\Domain\Agents\Services\LearningReview;
use App\Domain\Agents\Services\LearningSchedule;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Enums\PropertyStatus;
use App\Domain\Properties\Models\Property;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Agents learning from finished threads, on each property's own schedule.
 *
 * Every fifteen minutes from the scheduler; each property is reviewed once per
 * slot (Monday and Thursday early morning in its own timezone unless somebody
 * chose otherwise). A property with learning off — every property, until a
 * person with `agents.manage` switches it on — gets a run row saying it was
 * skipped and nothing else: no conversation is read.
 *
 * What a review produces is proposals and a notification. It never writes the
 * knowledge base, never sends a message and never touches the agent brief or
 * the automatic-reply settings; see {@see LearningReview}.
 *
 * Proposals nobody decided on are closed here too, at the start of each pass.
 * Approval checks the expiry itself, so this is about the screen and the
 * badge being true, not about safety.
 */
class RunAgentLearning extends Command
{
    protected $signature = 'agents:learn';

    protected $description = 'Review finished guest threads for properties whose learning slot has come, and propose what their agents should learn';

    public function handle(TenantContext $tenancy, LearningSchedule $schedule, LearningReview $review, LearningProposals $proposals): int
    {
        $now = CarbonImmutable::now();
        $expired = $tenancy->withoutScope(fn (): int => $proposals->expireLapsed());

        $counts = ['reviewed' => 0, 'skipped' => 0, 'failed' => 0, 'proposals' => 0];

        foreach (Organization::query()->orderBy('id')->get() as $organization) {
            if (! $organization->isOperational()) {
                continue;
            }

            $tenancy->runAs($organization, function () use ($schedule, $review, $now, &$counts): void {
                $properties = Property::query()
                    ->where('status', '!=', PropertyStatus::Archived->value)
                    ->orderBy('id')
                    ->get();

                if ($properties->isEmpty()) {
                    return;
                }

                $settings = AgentLearningSetting::query()
                    ->whereIn('property_id', $properties->modelKeys())
                    ->get()
                    ->keyBy('property_id');

                foreach ($properties as $property) {
                    $setting = $settings->get($property->getKey()) ?? $schedule->defaults($property);
                    $window = $schedule->dueWindow($property, $setting, $now);

                    if ($window === null) {
                        continue;
                    }

                    $run = $review->run($property, $setting, $window, $now);

                    if ($run === null) {
                        continue;
                    }

                    match ($run->status) {
                        AgentLearningRun::STATUS_SKIPPED => $counts['skipped']++,
                        AgentLearningRun::STATUS_FAILED => $counts['failed']++,
                        default => $counts['reviewed']++,
                    };
                    $counts['proposals'] += $run->proposals_made;
                }
            });
        }

        $this->info(sprintf(
            'Agent learning: %d reviewed, %d skipped (learning off), %d failed, %d proposal(s) made, %d expired.',
            $counts['reviewed'],
            $counts['skipped'],
            $counts['failed'],
            $counts['proposals'],
            $expired,
        ));

        return self::SUCCESS;
    }
}
