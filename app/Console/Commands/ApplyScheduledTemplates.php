<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Messaging\Models\MessageTemplate;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Messaging\Models\ScheduledTemplateActivation;
use App\Domain\Messaging\Services\ScheduledTemplates;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queues scheduled templates for new bookings, and keeps queued ones true to
 * their booking.
 *
 * Every few minutes, from the scheduler. Only templates a person switched on
 * for a property do anything; with none switched on, this reads two empty
 * lists and stops. Safe to run as often as wanted: each booking gets a
 * template's message once.
 */
class ApplyScheduledTemplates extends Command
{
    protected $signature = 'messages:apply-scheduled-templates';

    protected $description = 'Queue switched-on scheduled templates for upcoming bookings and follow changed bookings';

    public function handle(TenantContext $tenancy, ScheduledTemplates $templates): int
    {
        $organizations = $tenancy->withoutScope(fn () => ScheduledTemplateActivation::query()
            ->withoutGlobalScope('organization')
            ->active()
            ->distinct()
            ->pluck('organization_id')
            ->merge(ScheduledMessage::query()
                ->withoutGlobalScope('organization')
                ->where('status', ScheduledMessage::STATUS_PENDING)
                ->whereNotNull('reservation_id')
                ->distinct()
                ->pluck('organization_id'))
            ->unique()
            ->values()
            ->all());

        $queued = 0;
        $moved = 0;
        $cancelled = 0;

        foreach ($organizations as $organizationId) {
            $organization = Organization::query()->find($organizationId);

            if ($organization === null) {
                continue;
            }

            try {
                $tenancy->runAs($organization, function () use ($templates, &$queued, &$moved, &$cancelled): void {
                    $activations = ScheduledTemplateActivation::query()->active()->get()->groupBy('message_template_id');

                    foreach ($activations as $templateId => $rows) {
                        $template = MessageTemplate::query()->find($templateId);

                        if ($template === null) {
                            continue;
                        }

                        // Each property's messages go out in the name of the
                        // person who switched it on there.
                        foreach ($rows as $activation) {
                            $queued += $templates->materialise($template, [$activation->property_id], $activation->activated_by_id);
                        }
                    }

                    $result = $templates->reconcile();
                    $moved += $result['moved'];
                    $cancelled += $result['cancelled'] + $result['expired'];
                });
            } catch (Throwable $e) {
                Log::error('Scheduled templates could not be applied for an account.', [
                    'organization_id' => $organizationId,
                    'exception_type' => $e::class,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->info(sprintf('Queued %d; moved %d; withdrawn %d.', $queued, $moved, $cancelled));

        return self::SUCCESS;
    }
}
