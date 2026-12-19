<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Policies;

use App\Domain\Pricing\Models\PricingAssistantBatch;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;

/**
 * Who may see and undo a batch of the pricing bot's accepted suggestions.
 *
 * Seeing one needs the Pricing page's reading permission and every property
 * it changed among the person's own. Undoing it needs what changing those
 * nights by hand needs (the calendar, and each listing, checked again when
 * the undo runs) and, when it changed a setting, what saving settings needs.
 */
class PricingAssistantBatchPolicy
{
    public function __construct(private readonly AccessControl $access) {}

    public function view(User $user, PricingAssistantBatch $batch): bool
    {
        return $this->access->allows($user, 'revenue.view') && $this->covers($user, $batch);
    }

    public function undo(User $user, PricingAssistantBatch $batch): bool
    {
        return $this->access->allows($user, 'calendar.update')
            && $this->access->allows($user, 'listings.update')
            && $this->covers($user, $batch);
    }

    private function covers(User $user, PricingAssistantBatch $batch): bool
    {
        $restricted = $this->access->restrictedPropertyIds($user);

        return $restricted === null || array_diff((array) $batch->property_ids, $restricted) === [];
    }
}
