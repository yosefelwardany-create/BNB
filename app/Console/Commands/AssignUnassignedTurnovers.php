<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Operations\Services\CleanerAssignments;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Gives every open, unassigned, upcoming turnover its property's cleaner:
 * the primary if they can take work, else the first backup who can.
 *
 * Safe to rerun: it only touches cleans nobody holds, never moves one that
 * has a cleaner, and leaves alone work started, finished or past.
 */
class AssignUnassignedTurnovers extends Command
{
    protected $signature = 'operations:assign-unassigned-turnovers
        {--organization= : Restrict to one organization}';

    protected $description = 'Assign upcoming turnovers nobody holds to their property\'s primary or backup cleaner';

    public function handle(CleanerAssignments $assignments, TenantContext $tenancy): int
    {
        $organizations = $tenancy->withoutScope(function (): Collection {
            $query = Organization::query();

            if ($this->option('organization') !== null) {
                $query->whereKey($this->option('organization'));
            }

            return $query->get();
        });

        $assigned = 0;
        $left = 0;

        foreach ($organizations as $organization) {
            $result = $tenancy->runAs($organization, fn (): array => $assignments->assignUnassigned());

            $assigned += $result['assigned'];
            $left += $result['unassigned'];
        }

        $this->components->info(sprintf('Turnovers: %d assigned, %d still without a cleaner.', $assigned, $left));

        return self::SUCCESS;
    }
}
