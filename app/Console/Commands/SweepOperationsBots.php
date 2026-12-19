<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Operations\Board\BotSettings;
use App\Domain\Operations\Bots\OperationsBot;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The property agents' round of the Operations board.
 *
 * Catches what the events missed (a booking moved by a channel import, a
 * message that arrived while the queue was down) and does what only the clock
 * can tell: a deadline passing, the day of an arrival or a departure. Safe to
 * run any number of times: every rule finds its own earlier work first.
 */
class SweepOperationsBots extends Command
{
    protected $signature = 'operations:bots-sweep
        {--organization= : Restrict to one organization}';

    protected $description = 'Let the property agents update the Operations board';

    public function handle(OperationsBot $bot, BotSettings $settings, TenantContext $tenancy): int
    {
        $organizations = $tenancy->withoutScope(function (): Collection {
            $query = Organization::query();

            if ($this->option('organization') !== null) {
                $query->whereKey($this->option('organization'));
            }

            return $query->get();
        });

        $totals = [];

        foreach ($organizations as $organization) {
            if (! $settings->enabled($organization)) {
                continue;
            }

            try {
                $counts = $tenancy->runAs($organization, fn (): array => $bot->sweep());
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            foreach ($counts as $key => $count) {
                $totals[$key] = ($totals[$key] ?? 0) + $count;
            }
        }

        $this->components->info(sprintf(
            'Operations bots: %d messages read, %d bookings checked, %d cards looked after, %d labels changed.',
            $totals['messages'] ?? 0,
            $totals['arrivals'] ?? 0,
            $totals['looked_after'] ?? 0,
            $totals['labels'] ?? 0,
        ));

        return self::SUCCESS;
    }
}
